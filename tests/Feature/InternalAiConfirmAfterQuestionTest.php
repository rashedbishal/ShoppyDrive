<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/*
 * A question asked while a summary waits for "yes" is answered and the summary is
 * shown again, but the "yes" right after that answer is not a confirmation: it
 * gets the summary once more, and only the "yes" after that one counts.
 */

beforeEach(function () {
    Http::fake();
    config(['internal_ai.actions' => ['place_order', 'phone_update']]);
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'guest_checkout_enabled'], ['value' => true, 'group' => 'checkout']);
    Cache::flush();
});

function caqSay(string $message): string
{
    RateLimiter::clear('ai-order:127.0.0.1');

    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

function caqProduct(): Product
{
    return Product::factory()->create([
        'name' => 'Premium Speaker', 'category_id' => (Category::query()->first() ?? Category::factory()->create(['name' => 'Gadgets']))->id, 'price' => 500,
        'compare_price' => null, 'stock_quantity' => 10, 'free_delivery' => false, 'is_featured' => false, 'published_at' => now()->subDay()->startOfMinute(),
        'short_description' => null, 'description' => null, 'specifications' => null, 'meta_keywords' => null,
    ]);
}

function caqGuestSummary(): void
{
    foreach (['I want to buy a speaker', '1', 'no', 'Bulbul', '01712345678', 'Road 1, Mirpur', 'Dhaka', 'Mirpur'] as $message) {
        caqSay($message);
    }
}

it('does not place an order on the "yes" right after a question is answered, only on the next one', function () {
    caqProduct();
    caqGuestSummary();

    expect(caqSay('what is your return policy?'))->toContain('Still waiting')->toContain('Reply "yes"');

    expect(caqSay('yes'))->toContain('Reply "yes"')->not->toContain('has been placed');
    expect(Order::count())->toBe(0);

    expect(caqSay('yes'))->toContain('has been placed');
    expect(Order::count())->toBe(1);
});

it('still places the order on a "yes" straight after the summary with no question in between', function () {
    caqProduct();
    caqGuestSummary();

    expect(caqSay('yes'))->toContain('has been placed');
    expect(Order::count())->toBe(1);
});

it('applies the same rule to a phone number change', function () {
    $user = User::factory()->create(['phone' => '01711111111']);
    $this->actingAs($user);

    caqSay('change my phone number to 01744444444');
    caqSay('what is your return policy?');

    caqSay('yes');
    expect($user->fresh()->phone)->toBe('01711111111');

    caqSay('yes');
    expect($user->fresh()->phone)->toBe('01744444444');
});
