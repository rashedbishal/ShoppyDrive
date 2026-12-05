<?php

declare(strict_types=1);

use App\Models\Product;
use App\Models\Setting;
use App\Services\LiveViewerCounter;
use App\Support\LayoutCache;
use App\Support\LiveViewerSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Lottery;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/*
 * DISC-161: product pages check in every 30 seconds and show the real number
 * of browsers on the page ("N people watching · LIVE"). One browser counts
 * once however many tabs it has; it stops counting 75 seconds after its last
 * check-in; bots, hidden products and a switched-off badge are never counted.
 */

beforeEach(function () {
    createMotherAdmin();
    $this->product = Product::factory()->create(['is_active' => true, 'published_at' => now()->subDay()]);
});

const BROWSER_A = 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa';
const BROWSER_B = 'bbbbbbbb-2222-4222-8222-bbbbbbbbbbbb';
const BROWSER_C = 'cccccccc-3333-4333-8333-cccccccccccc';

function checkIn(Product $product, string $visitorId, string $userAgent = 'Mozilla/5.0 (Linux; Android 14) Chrome/131'): TestResponse
{
    return test()->withHeader('User-Agent', $userAgent)
        ->postJson(route('products.viewers', $product), ['visitor_id' => $visitorId]);
}

function turnLiveViewers(bool $on): void
{
    Setting::updateOrCreate(['key' => LiveViewerSettings::ENABLED_KEY], ['value' => $on, 'group' => 'general']);
    LayoutCache::forget(LayoutCache::SETTINGS);
}

test('it counts each browser on the page once, itself included, separately per product', function () {
    checkIn($this->product, BROWSER_A)->assertOk()->assertExactJson(['count' => 1]);
    checkIn($this->product, BROWSER_B)->assertOk()->assertExactJson(['count' => 2]);

    // A second tab of browser A, and A's next check-in: still two browsers.
    checkIn($this->product, BROWSER_A)->assertExactJson(['count' => 2]);

    $other = Product::factory()->create(['is_active' => true, 'published_at' => now()->subDay()]);
    checkIn($other, BROWSER_C)->assertExactJson(['count' => 1]);

    expect(DB::table('product_viewers')->where('product_id', $this->product->id)->count())->toBe(2)
        // Only a hash of the browser's id is stored.
        ->and(DB::table('product_viewers')->where('visitor_hash', hash('sha256', BROWSER_A))->exists())->toBeTrue()
        ->and(DB::table('product_viewers')->where('visitor_hash', BROWSER_A)->exists())->toBeFalse();
});

test('a browser stops counting 75 seconds after its last check-in, and its row is removed', function () {
    checkIn($this->product, BROWSER_A);
    checkIn($this->product, BROWSER_B);

    $this->travel(LiveViewerCounter::WINDOW_SECONDS)->seconds();
    // B checks in again exactly at the edge: A (75s ago) still counts.
    checkIn($this->product, BROWSER_B)->assertExactJson(['count' => 2]);

    $this->travel(1)->seconds();
    checkIn($this->product, BROWSER_B)->assertExactJson(['count' => 1]);

    expect(DB::table('product_viewers')->where('product_id', $this->product->id)->count())->toBe(1);
});

test('now and then a check-in clears stopped browsers of every product', function () {
    $other = Product::factory()->create(['is_active' => true, 'published_at' => now()->subDay()]);
    checkIn($other, BROWSER_C);
    $this->travel(LiveViewerCounter::WINDOW_SECONDS + 1)->seconds();

    Lottery::alwaysWin();
    checkIn($this->product, BROWSER_A)->assertExactJson(['count' => 1]);
    Lottery::determineResultNormally();

    expect(DB::table('product_viewers')->where('product_id', $other->id)->exists())->toBeFalse();
});

test('a product shoppers cannot see is never counted', function (array $attributes) {
    $hidden = Product::factory()->create($attributes);

    checkIn($hidden, BROWSER_A)->assertNotFound();

    expect(DB::table('product_viewers')->count())->toBe(0);
})->with([
    'inactive' => [['is_active' => false, 'published_at' => now()->subDay()]],
    'not published yet' => [['is_active' => true, 'published_at' => now()->addDay()]],
]);

test('bots are never counted', function (string $userAgent) {
    checkIn($this->product, BROWSER_A, $userAgent)->assertForbidden();

    expect(DB::table('product_viewers')->count())->toBe(0);
})->with([
    'Googlebot' => ['Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'],
    'Facebook preview' => ['facebookexternalhit/1.1'],
    'no user agent' => [''],
]);

test('a check-in needs a well-formed browser id', function (mixed $visitorId) {
    checkIn($this->product, $visitorId)->assertUnprocessable()->assertJsonValidationErrors('visitor_id');

    expect(DB::table('product_viewers')->count())->toBe(0);
})->with([
    'missing' => [''],
    'too short' => ['abc123'],
    'odd characters' => ['aaaaaaaa-1111-4111-8111-<script>aaa'],
    'too long' => [str_repeat('a', 65)],
]);

test('with the badge switched off nothing is counted and pages are told to hide it', function () {
    $this->get(route('product.show', $this->product->slug))->assertInertia(fn ($page) => $page->where('settings.live_viewers_enabled', true));

    turnLiveViewers(false);

    checkIn($this->product, BROWSER_A)->assertNotFound();
    $this->get(route('product.show', $this->product->slug))->assertInertia(fn ($page) => $page->where('settings.live_viewers_enabled', false));

    expect(DB::table('product_viewers')->count())->toBe(0);
});

test('check-ins from one IP are limited to 240 a minute', function () {
    foreach (range(1, 240) as $i) {
        checkIn($this->product, BROWSER_A)->assertOk();
    }

    checkIn($this->product, BROWSER_A)->assertTooManyRequests();
});

test('an admin can switch the badge off and on, saved as a real boolean', function () {
    expect(LiveViewerSettings::enabled())->toBeTrue();

    actingAs(createAdmin(['email' => 'live-viewers-admin@example.com']), 'admin')
        ->put(route('admin.settings.update'), ['live_viewers_enabled' => '0'])
        ->assertSessionHasNoErrors();

    expect(LiveViewerSettings::enabled())->toBeFalse()
        ->and(Setting::find(LiveViewerSettings::ENABLED_KEY)->value)->toBeFalse();

    auth('admin')->logout(); // a signed-in admin is sent to the dashboard
    $this->get(route('product.show', $this->product->slug))->assertInertia(fn ($page) => $page->where('settings.live_viewers_enabled', false));

    actingAs(createAdmin(['email' => 'live-viewers-admin2@example.com']), 'admin')
        ->put(route('admin.settings.update'), ['live_viewers_enabled' => '1'])
        ->assertSessionHasNoErrors();

    expect(LiveViewerSettings::enabled())->toBeTrue();
});
