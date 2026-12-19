<?php

declare(strict_types=1);

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/*
 * DISC-188: the same "yes" arriving in two real processes at the same moment,
 * against real InnoDB, a database session store and a file cache lock (the
 * production arrangement). SQLite cannot show any of this. Runs only against a
 * disposable MySQL database named by CART_RACE_TEST_DATABASE (same gate as
 * CartConcurrencyRaceTest).
 */
const D188_CHILD = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (preg_match('/^shoppydrive_test_[a-z0-9_]+$/', Illuminate\Support\Facades\DB::connection()->getDatabaseName()) !== 1) {
    fwrite(STDERR, 'Refusing to run against this database.');
    exit(3);
}

[, $userId, $sessionId, $message, $start] = $argv;
usleep((int) max(0, ((float) $start - microtime(true)) * 1000000));

if ((int) $userId > 0) {
    Illuminate\Support\Facades\Auth::guard('web')->setUser(App\Models\User::findOrFail((int) $userId));
}

$name = config('session.cookie');
$encrypter = $app->make('encrypter');
$cookie = $encrypter->encrypt(Illuminate\Cookie\CookieValuePrefix::create($name, $encrypter->getKey()).$sessionId, false);
$request = Illuminate\Http\Request::create('/assistant/chat', 'POST', [], [$name => $cookie], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], json_encode(['message' => $message]));
$response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);

echo json_encode(['sid' => $app->make('session')->driver()->getId(), 'status' => $response->getStatusCode(), 'reply' => json_decode($response->getContent(), true)['reply'] ?? $response->getContent()]);
PHP;

function d188Gate(): bool
{
    $database = env('CART_RACE_TEST_DATABASE');

    if (! $database || preg_match('/^shoppydrive_test_[a-z0-9_]+$/', $database) !== 1) {
        test()->markTestSkipped('Set CART_RACE_TEST_DATABASE (matching ^shoppydrive_test_[a-z0-9_]+$) to a disposable MySQL database.');

        return false;
    }

    config(['database.connections.mysql.database' => $database, 'session.driver' => 'database']);
    DB::purge('mysql');
    app('session')->forgetDrivers();

    return true;
}

/** @return list<InvokedProcess> */
function d188Race(int $count, ?User $user, string $sessionId, string $message, string $prefix, float $delay = 5.0): array
{
    $start = microtime(true) + $delay;

    return array_map(fn () => Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => DB::connection()->getDatabaseName(), 'MAIL_MAILER' => 'array',
        'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'file', 'CACHE_PREFIX' => $prefix, 'SESSION_DRIVER' => 'database', 'INTERNAL_AI_ACTIONS' => 'place_order',
    ])->timeout(120)->start(['php', '-r', D188_CHILD, (string) ($user?->id ?? 0), $sessionId, $message, (string) $start]), range(1, $count));
}

/** @return list<string> */
function d188Replies(array $processes): array
{
    return array_map(function (InvokedProcess $process): string {
        $result = $process->wait();
        expect($result->exitCode())->toBe(0, $result->errorOutput().$result->output());
        $decoded = json_decode($result->output(), true);
        expect($decoded['status'] ?? null)->toBe(200, $result->output());

        return (string) $decoded['reply'];
    }, $processes);
}

function d188Product(string $name, int $price, int $stock): Product
{
    return Product::factory()->create([
        'name' => $name, 'category_id' => (Category::query()->first() ?? Category::factory()->create(['name' => 'Gadgets']))->id, 'price' => $price, 'compare_price' => null,
        'stock_quantity' => $stock, 'free_delivery' => false, 'free_delivery_min_qty' => null, 'is_featured' => false, 'published_at' => now()->subDay()->startOfMinute(),
        'short_description' => null, 'description' => null, 'specifications' => null, 'meta_keywords' => null,
    ]);
}

/** One message in its own process, as a real request is; the session id the framework settled on is carried forward. */
function d188Say(string &$sid, string $message, ?User $user = null): string
{
    $result = d188Race(1, $user, $sid, $message, 'd188_'.Str::random(8), 0.0)[0]->wait();
    expect($result->exitCode())->toBe(0, $result->errorOutput().$result->output());
    $decoded = json_decode($result->output(), true);
    $sid = (string) $decoded['sid'];

    return (string) $decoded['reply'];
}

function d188Setup(): void
{
    config(['internal_ai.actions' => ['place_order']]);
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'guest_checkout_enabled'], ['value' => true, 'group' => 'checkout']);
    Setting::updateOrCreate(['key' => 'shipping_rate_inside_dhaka'], ['value' => '60', 'group' => 'shipping']);
    Setting::updateOrCreate(['key' => 'shipping_rate_outside_dhaka'], ['value' => '120', 'group' => 'shipping']);
}

/** The session the chat actually runs in: the framework issues its own id on the first request. */
function d188Session(?User $user = null): string
{
    $sid = Str::random(40);
    d188Say($sid, 'hello', $user);

    return $sid;
}

function d188Cleanup(array $products, ?User $user = null): void
{
    // The rows were committed for the other processes, so they are removed by hand (the disposable database only).
    DB::statement('SET FOREIGN_KEY_CHECKS=0');

    foreach (['order_items', 'order_status_histories', 'inventory_logs', 'coupon_uses', 'orders', 'cart_items', 'carts', 'sessions', 'coupons'] as $table) {
        DB::table($table)->delete();
    }

    foreach ($products as $product) {
        DB::table('product_variants')->where('product_id', $product->id)->delete();
        DB::table('products')->where('id', $product->id)->delete();
    }

    $user?->forceDelete();
    DB::statement('SET FOREIGN_KEY_CHECKS=1');
}

function d188Numbers(array $replies): array
{
    return array_values(array_unique(array_map(fn (string $reply): string => preg_match('/ORD-[A-Z0-9-]+/', $reply, $m) === 1 ? $m[0] : '', $replies)));
}

it('places one order when a guest confirmation arrives twice at once, with the cart and stock intact', function () {
    if (! d188Gate()) {
        return;
    }

    d188Setup();
    $speaker = d188Product('Premium Speaker', 1000, 10);
    $belt = d188Product('Leather Belt', 400, 10);
    $other = d188Product('Desk Lamp', 300, 10);
    $coupon = Coupon::factory()->create(['code' => 'OPEN10', 'type' => 'percent', 'value' => 10, 'is_active' => true, 'max_uses' => 5]);
    $sid = d188Session();

    $cart = Cart::create(['session_id' => $sid]);
    $cart->items()->create(['product_id' => $other->id, 'quantity' => 4, 'price' => 300, 'product_name' => $other->name]);
    $cart->items()->create(['product_id' => $speaker->id, 'quantity' => 4, 'price' => 1000, 'product_name' => $speaker->name]);

    try {
        foreach (['I want to buy a speaker', '2', 'yes', 'leather belt', '1', 'no', 'Bulbul', '01712345678', 'Road 1, Mirpur', 'Dhaka', 'Mirpur', 'coupon OPEN10'] as $message) {
            $summary = d188Say($sid, $message, $user ?? null);
        }
        expect($summary)->toContain('Total');

        $replies = d188Replies(d188Race(2, null, $sid, 'yes', 'd188_'.Str::random(6)));
        $numbers = d188Numbers($replies);

        expect(Order::count())->toBe(1)->and($numbers)->toBe([Order::first()->order_number]);
        expect($speaker->fresh()->stock_quantity)->toBe(8)->and($belt->fresh()->stock_quantity)->toBe(9);
        expect($coupon->fresh()->used_count)->toBe(1);
        expect(CartItem::query()->where('product_id', $other->id)->value('quantity'))->toBe(4)
            ->and(CartItem::query()->where('product_id', $speaker->id)->value('quantity'))->toBe(4)
            ->and(CartItem::query()->where('product_id', $belt->id)->exists())->toBeFalse();

        // A retry after success names the same order and changes nothing.
        $retry = d188Replies(d188Race(1, null, $sid, 'yes', 'd188_'.Str::random(6)))[0];
        expect($retry)->toContain(Order::first()->order_number)->and(Order::count())->toBe(1)->and($speaker->fresh()->stock_quantity)->toBe(8);
    } finally {
        d188Cleanup([$speaker, $belt, $other]);
    }
})->skip(fn () => DB::connection()->getDriverName() !== 'mysql', 'requires real MySQL');

it('places one order when a signed-in confirmation arrives three times at once', function () {
    if (! d188Gate()) {
        return;
    }

    d188Setup();
    $user = User::factory()->create(['phone' => '01712345678', 'name' => 'Rahim']);
    $speaker = d188Product('Premium Speaker', 1000, 10);
    $belt = d188Product('Leather Belt', 400, 10);
    $sid = d188Session($user);
    $cart = Cart::create(['user_id' => $user->id]);
    $cart->items()->create(['product_id' => $speaker->id, 'quantity' => 4, 'price' => 1000, 'product_name' => $speaker->name]);

    try {
        foreach (['I want to buy a speaker', '1', 'yes', 'leather belt', '1', 'no', 'Road 1, Mirpur', 'Dhaka', 'Mirpur'] as $message) {
            d188Say($sid, $message, $user ?? null);
        }

        $numbers = d188Numbers(d188Replies(d188Race(3, $user, $sid, 'yes', 'd188_'.Str::random(6))));

        expect(Order::count())->toBe(1)->and($numbers)->toBe([Order::first()->order_number])->and(Order::first()->user_id)->toBe($user->id);
        expect($speaker->fresh()->stock_quantity)->toBe(9)->and($belt->fresh()->stock_quantity)->toBe(9);
        expect(CartItem::query()->whereIn('cart_id', Cart::where('user_id', $user->id)->pluck('id'))->where('product_id', $speaker->id)->value('quantity'))->toBe(4);
    } finally {
        d188Cleanup([$speaker, $belt], $user);
    }
})->skip(fn () => DB::connection()->getDriverName() !== 'mysql', 'requires real MySQL');

it('does not poison the token after a failure, and a retry then places exactly one order', function () {
    if (! d188Gate()) {
        return;
    }

    d188Setup();
    $speaker = d188Product('Premium Speaker', 1000, 3);
    $sid = d188Session();

    try {
        foreach (['I want to buy a speaker', '2', 'no', 'Bulbul', '01712345678', 'Road 1, Mirpur', 'Dhaka', 'Mirpur'] as $message) {
            d188Say($sid, $message, $user ?? null);
        }

        $speaker->forceFill(['stock_quantity' => 1])->save();
        $failed = d188Replies(d188Race(2, null, $sid, 'yes', 'd188_'.Str::random(6)));

        expect(Order::count())->toBe(0)->and(d188Numbers($failed))->toBe([''])->and($speaker->fresh()->stock_quantity)->toBe(1);

        $speaker->forceFill(['stock_quantity' => 5])->save();
        d188Say($sid, 'yes');
        $summary = d188Say($sid, 'yes');

        expect(Order::count())->toBe(1)->and($speaker->fresh()->stock_quantity)->toBe(4)->and($summary)->toContain(Order::first()->order_number);
    } finally {
        d188Cleanup([$speaker]);
    }
})->skip(fn () => DB::connection()->getDriverName() !== 'mysql', 'requires real MySQL');
