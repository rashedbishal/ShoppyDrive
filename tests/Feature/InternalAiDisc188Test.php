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
use App\Services\InternalAi\InternalAiCheckoutBridge;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/*
 * DISC-188: cart preservation around an AI order, failures after the cart was
 * written, retries, and what the website's guest tracking shares with the AI.
 */

beforeEach(function () {
    Http::fake();
    config(['internal_ai.actions' => ['place_order', 'address', 'phone_update', 'wishlist', 'cancel_order']]);
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'guest_checkout_enabled'], ['value' => true, 'group' => 'checkout']);
    Setting::updateOrCreate(['key' => 'shipping_rate_inside_dhaka'], ['value' => '60', 'group' => 'shipping']);
    Setting::updateOrCreate(['key' => 'shipping_rate_outside_dhaka'], ['value' => '120', 'group' => 'shipping']);
    Cache::flush();
});

function d188aSay(string $message): string
{
    RateLimiter::clear('ai-order:127.0.0.1');

    // One browser: the same session cookie on every message, so the visitor's cart is the same cart.
    return (string) test()->withCookie(config('session.cookie'), d188aSessionId())->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

function d188aSessionId(): string
{
    static $ids = [];

    return $ids[test()::class.spl_object_id(test())] ??= Str::random(40);
}

function d188aProduct(string $name, int $price, int $stock = 10): Product
{
    return Product::factory()->create([
        'name' => $name, 'category_id' => (Category::query()->first() ?? Category::factory()->create(['name' => 'Gadgets']))->id, 'price' => $price, 'compare_price' => null,
        'stock_quantity' => $stock, 'free_delivery' => false, 'free_delivery_min_qty' => null, 'is_featured' => false, 'published_at' => now()->subDay()->startOfMinute(),
        'short_description' => null, 'description' => null, 'specifications' => null, 'meta_keywords' => null,
    ]);
}

/** @return array<string, int> product name => quantity, for the cart owned by this session or user */
function d188aCart(?User $user = null): array
{
    $cart = $user !== null ? Cart::where('user_id', $user->id)->first() : Cart::where('session_id', d188aSessionId())->first();

    return $cart === null ? [] : $cart->items()->get()->mapWithKeys(fn (CartItem $item): array => [Product::find($item->product_id)->name => $item->quantity])->sortKeys()->all();
}

/** The HTTP test client issues a new session id per request, so a guest's cart cannot be pinned here; guests are covered by the multi-process race tests (pinned session cookie). */
function d188aUserCart(User $user, array $lines): void
{
    $cart = Cart::create(['user_id' => $user->id]);

    foreach ($lines as $product => $quantity) {
        $cart->items()->create(['product_id' => $product, 'quantity' => $quantity, 'price' => 100, 'product_name' => 'x']);
    }
}

function d188aSignedIn(): User
{
    $user = User::factory()->create(['phone' => '01712345678', 'name' => 'Rahim']);
    test()->actingAs($user);

    return $user;
}

function d188aMultiToConfirm(): void
{
    foreach (['I want to buy a speaker', '2', 'yes', 'leather belt', '1', 'no', 'Road 1, Mirpur', 'Dhaka', 'Mirpur'] as $message) {
        d188aSay($message);
    }
}

test('a signed-in cart holding another product is untouched by a multi-product chat order', function () {
    $speaker = d188aProduct('Premium Speaker', 1000);
    d188aProduct('Leather Belt', 400);
    $lamp = d188aProduct('Desk Lamp', 300);
    $user = d188aSignedIn();
    d188aUserCart($user, [$lamp->id => 4]);

    d188aMultiToConfirm();
    d188aSay('yes');

    expect(Order::count())->toBe(1)->and(d188aCart($user))->toBe(['Desk Lamp' => 4]);
});

test('ordering the product that is already in the cart keeps the cart quantity and the order quantity separate', function () {
    $speaker = d188aProduct('Premium Speaker', 1000);
    d188aProduct('Leather Belt', 400);
    $user = d188aSignedIn();
    d188aUserCart($user, [$speaker->id => 4]);

    d188aMultiToConfirm();
    d188aSay('yes');

    expect(Order::first()->items->firstWhere('product_id', $speaker->id)->quantity)->toBe(2)->and(d188aCart($user))->toBe(['Premium Speaker' => 4]);
});

test('a checkout that fails after the cart was written leaves the cart as it was, and a retry then works', function () {
    $speaker = d188aProduct('Premium Speaker', 1000);
    d188aProduct('Leather Belt', 400);
    $lamp = d188aProduct('Desk Lamp', 300);
    $coupon = Coupon::factory()->create(['code' => 'OPEN10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
    $user = d188aSignedIn();
    d188aUserCart($user, [$lamp->id => 4, $speaker->id => 4]);

    d188aMultiToConfirm();
    d188aSay('coupon OPEN10');

    // The checkout refuses the coupon only after it has synced the lines into the cart.
    $coupon->update(['expires_at' => now()->subMinute()]);
    $failed = d188aSay('yes');

    expect(Order::count())->toBe(0)->and($failed)->not->toMatch('/ORD-\d/')->and(d188aCart($user))->toBe(['Desk Lamp' => 4, 'Premium Speaker' => 4]);
    expect($speaker->fresh()->stock_quantity)->toBe(10);

    d188aSay('coupon NOPE99');
    d188aSay('yes');
    d188aSay('yes');

    expect(Order::count())->toBe(1)->and(d188aCart($user))->toBe(['Desk Lamp' => 4, 'Premium Speaker' => 4])->and($coupon->fresh()->used_count)->toBe(0);
});

test('a signed-in customer\'s cart is preserved the same way', function () {
    $user = User::factory()->create(['phone' => '01712345678', 'name' => 'Rahim']);
    $speaker = d188aProduct('Premium Speaker', 1000);
    d188aProduct('Leather Belt', 400);
    $cart = Cart::create(['user_id' => $user->id]);
    $cart->items()->create(['product_id' => $speaker->id, 'quantity' => 4, 'price' => 1000, 'product_name' => 'x']);
    $this->actingAs($user);

    foreach (['I want to buy a speaker', '2', 'yes', 'leather belt', '1', 'no', 'Road 1, Mirpur', 'Dhaka', 'Mirpur', 'yes'] as $message) {
        d188aSay($message);
    }

    expect(Order::count())->toBe(1)->and(Order::first()->user_id)->toBe($user->id)->and(d188aCart($user))->toBe(['Premium Speaker' => 4]);
});

test('the cart restore leaves alone a row the customer changed in the meantime', function () {
    $user = User::factory()->create();
    $speaker = d188aProduct('Premium Speaker', 1000);
    $belt = d188aProduct('Leather Belt', 400);
    $cart = Cart::create(['user_id' => $user->id]);
    $mine = $cart->items()->create(['product_id' => $speaker->id, 'quantity' => 7, 'price' => 1000, 'product_name' => 'x']);
    $written = $cart->items()->create(['product_id' => $belt->id, 'quantity' => 1, 'price' => 400, 'product_name' => 'x']);

    $payload = ['items' => [['product_id' => $speaker->id, 'variant_id' => null, 'quantity' => 2], ['product_id' => $belt->id, 'variant_id' => null, 'quantity' => 1]]];
    $before = [['cart_id' => $cart->id, 'product_id' => $speaker->id, 'variant_id' => null, 'quantity' => 4, 'price' => 1000, 'product_name' => 'x']];

    $restore = new ReflectionMethod(InternalAiCheckoutBridge::class, 'restoreCart');
    $restore->invoke(new InternalAiCheckoutBridge, $user, app('session.store'), $payload, $before);

    // The speaker row was changed by the customer to 7 (not what this checkout wrote, 2): kept. The belt row is the
    // checkout's own write (1) and had no earlier row: removed.
    expect(CartItem::find($mine->id)?->quantity)->toBe(7)->and(CartItem::find($written->id))->toBeNull();
});

test('a repeated token returns the existing order even from another bridge call', function () {
    $user = User::factory()->create();
    $order = Order::create(['order_number' => 'ORD-20261201-AAAA11', 'order_token' => '11111111-1111-4111-8111-111111111111', 'user_id' => $user->id, 'status' => 'pending', 'payment_status' => 'unpaid', 'payment_method' => 'cod', 'subtotal' => 1, 'total' => 1, 'shipping_address' => [], 'billing_address' => []]);

    $result = app(InternalAiCheckoutBridge::class)->place(['order_token' => '11111111-1111-4111-8111-111111111111', 'items' => [['product_id' => 1], ['product_id' => 2]]], null, app('session.store'));

    expect($result['order']?->is($order))->toBeTrue()->and($result['error'])->toBeNull();
});
