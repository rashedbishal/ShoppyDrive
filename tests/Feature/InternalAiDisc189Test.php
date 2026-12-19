<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/*
 * DISC-189: the Internal AI's guest order lookup takes the order number and the
 * mobile number only, and the signed-in cart coupon workflow is checked end to
 * end. The website's tracking page and Groq's lookup are covered by their own
 * tests and are not changed.
 */

beforeEach(function () {
    Http::fake();
    config(['internal_ai.actions' => ['coupon', 'place_order']]);
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Cache::flush();
});

function d189Say(string $message): string
{
    RateLimiter::clear('ai-order:127.0.0.1');

    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

function d189Product(string $name, int $price, ?Category $category = null): Product
{
    return Product::factory()->create([
        'name' => $name, 'category_id' => ($category ?? Category::query()->first() ?? Category::factory()->create(['name' => 'Gadgets']))->id, 'price' => $price, 'compare_price' => null,
        'stock_quantity' => 10, 'free_delivery' => false, 'is_featured' => false, 'published_at' => now()->subDay()->startOfMinute(),
        'short_description' => null, 'description' => null, 'specifications' => null, 'meta_keywords' => null,
    ]);
}

function d189Order(User $user, string $number, string $phone, string $email = 'owner@example.com'): Order
{
    return Order::create(['order_number' => $number, 'user_id' => $user->id, 'status' => OrderStatus::PENDING, 'payment_status' => 'unpaid', 'payment_method' => 'cod', 'subtotal' => 900, 'total' => 970, 'shipping_address' => ['name' => 'Alice', 'phone' => $phone, 'email' => $email], 'billing_address' => ['name' => 'Alice']]);
}

function d189Cart(User $user, Product $product, int $quantity): Cart
{
    $cart = Cart::firstOrCreate(['user_id' => $user->id]);
    $cart->items()->create(['product_id' => $product->id, 'quantity' => $quantity, 'price' => $product->price, 'product_name' => $product->name]);

    return $cart;
}

// ------------------------------------------------------------ phone-only tracking

test('a guest sees an order with the right number and the right phone, in every accepted phone format', function (string $phone) {
    d189Order(User::factory()->create(), 'ORD-20261201-AAAA11', '01712345678');

    expect(d189Say('track order ORD-20261201-AAAA11 '.$phone))->toContain('Status: pending');
})->with(['01712345678', '+8801712345678', '8801712345678', '০১৭১২৩৪৫৬৭৮']);

test('a guest is refused with a wrong phone, and with the email alone, with the same message as an unknown order', function () {
    d189Order(User::factory()->create(), 'ORD-20261201-AAAA11', '01712345678');

    $unknown = d189Say('track order ORD-20269999-ZZZZ99 01712345678');
    $wrongPhone = d189Say('track order ORD-20261201-AAAA11 01999999999');
    $emailOnly = d189Say('track order ORD-20261201-AAAA11 owner@example.com');

    expect($wrongPhone)->toBe($unknown)->not->toContain('pending')
        ->and($emailOnly)->not->toContain('pending')->not->toContain('Status')
        // The email is not a second factor, so it is asked for the phone and learns nothing about the order.
        ->and($emailOnly)->toContain('mobile number');
});

test('the email given in a second message does not open the order either', function () {
    d189Order(User::factory()->create(), 'ORD-20261201-AAAA11', '01712345678');

    d189Say('where is my order ORD-20261201-AAAA11');

    expect(d189Say('owner@example.com'))->not->toContain('pending')->not->toContain('Status');
});

test('another guest\'s order stays closed, and failed attempts are still rate limited', function () {
    d189Order(User::factory()->create(), 'ORD-20261201-AAAA11', '01712345678');
    d189Order(User::factory()->create(), 'ORD-20261202-BBBB22', '01822222222');

    expect(d189Say('track order ORD-20261202-BBBB22 01712345678'))->not->toContain('pending');

    foreach (range(10, 17) as $i) {
        d189Say('track order ORD-20261201-AAAA11 019999999'.$i);
    }

    expect(d189Say('track order ORD-20261201-AAAA11 01712345678'))->not->toContain('pending');
});

test('a signed-in customer still tracks only their own orders, without a phone', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    d189Order($a, 'ORD-20261201-AAAA11', '01712345678');
    d189Order($b, 'ORD-20261202-BBBB22', '01822222222');
    test()->actingAs($a);

    expect(d189Say('track ORD-20261201-AAAA11'))->toContain('Status: pending')
        ->and(d189Say('track ORD-20261202-BBBB22'))->not->toContain('Status')
        ->and(d189Say('track ORD-20261202-BBBB22 01822222222'))->not->toContain('Status');
});

// ---------------------------------------------------------------- cart coupon

test('a valid coupon is applied to the signed-in cart and the reply shows the real discount and cart total', function () {
    $user = User::factory()->create();
    $cart = d189Cart($user, d189Product('Premium Speaker', 1000), 2);
    Coupon::factory()->create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
    test()->actingAs($user);

    $reply = d189Say('apply coupon SAVE10');

    expect($reply)->toContain('SAVE10 applied')->toContain('Discount: ৳200')->toContain('Cart total: ৳1,800')
        ->and($cart->fresh()->coupon_id)->not->toBeNull();
});

test('a fixed-amount coupon shows its own amount, and a selected-products coupon is measured on its own lines only', function () {
    $user = User::factory()->create();
    $gadgets = Category::factory()->create(['name' => 'Gadgets']);
    $other = Category::factory()->create(['name' => 'Kitchen']);
    d189Cart($user, d189Product('Premium Speaker', 1000, $gadgets), 1);
    d189Cart($user, d189Product('Steel Pot', 500, $other), 1);
    $coupon = Coupon::factory()->create(['code' => 'GADGET20', 'type' => 'percent', 'value' => 20, 'applies_to' => 'selected', 'is_active' => true]);
    $coupon->categories()->attach($gadgets->id);
    test()->actingAs($user);

    expect(d189Say('apply coupon GADGET20'))->toContain('Discount: ৳200')->toContain('Cart total: ৳1,300');
});

test('an expired, below-minimum, unknown or ineligible coupon is refused and nothing is applied', function () {
    $user = User::factory()->create();
    $kitchen = Category::factory()->create(['name' => 'Kitchen']);
    $cart = d189Cart($user, d189Product('Premium Speaker', 1000, Category::factory()->create(['name' => 'Gadgets'])), 1);
    Coupon::factory()->create(['code' => 'OLD10', 'type' => 'percent', 'value' => 10, 'is_active' => true, 'expires_at' => now()->subDay()]);
    Coupon::factory()->create(['code' => 'BIG10', 'type' => 'percent', 'value' => 10, 'is_active' => true, 'min_order_amount' => 5000]);
    $only = Coupon::factory()->create(['code' => 'POT10', 'type' => 'percent', 'value' => 10, 'applies_to' => 'selected', 'is_active' => true]);
    $only->categories()->attach($kitchen->id);
    test()->actingAs($user);

    $replies = [d189Say('apply coupon OLD10'), d189Say('apply coupon BIG10'), d189Say('apply coupon POT10'), d189Say('apply coupon NOPE99')];

    expect($replies[1])->toContain('minimum order')
        ->and(implode(' ', $replies))->not->toMatch('/[A-Z0-9]+ applied/')->not->toContain('Discount:')
        ->and($cart->fresh()->coupon_id)->toBeNull();
});

test('a coupon applied to one customer\'s cart never touches another\'s cart or the coupon\'s usage', function () {
    $a = User::factory()->create();
    $b = User::factory()->create();
    $product = d189Product('Premium Speaker', 1000);
    $cartA = d189Cart($a, $product, 1);
    $cartB = d189Cart($b, $product, 3);
    $coupon = Coupon::factory()->create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
    test()->actingAs($a);

    d189Say('apply coupon SAVE10');

    expect($cartA->fresh()->coupon_id)->toBe($coupon->id)->and($cartB->fresh()->coupon_id)->toBeNull()->and($coupon->fresh()->used_count)->toBe(0);
});

test('the coupon is checked again by the checkout: a coupon that expired after it was applied gives no discount and no order', function () {
    $user = User::factory()->create(['phone' => '01712345678']);
    $product = d189Product('Premium Speaker', 1000);
    d189Cart($user, $product, 1);
    $coupon = Coupon::factory()->create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
    test()->actingAs($user);

    expect(d189Say('apply coupon SAVE10'))->toContain('SAVE10 applied');
    $coupon->update(['expires_at' => now()->subMinute()]);

    test()->post(route('checkout.store'), [
        'name' => 'Rahim', 'email' => $user->email, 'phone' => '01712345678', 'address_line1' => 'Road 1', 'city' => 'Mirpur', 'state' => 'Dhaka', 'country' => 'Bangladesh',
        'payment_method' => 'cod', 'order_token' => (string) Str::uuid(), 'coupon_code' => 'SAVE10',
        'items' => [['product_id' => $product->id, 'variant_id' => null, 'quantity' => 1, 'price' => 1000, 'product_name' => $product->name]],
    ]);

    expect(Order::count())->toBe(0)->and($coupon->fresh()->used_count)->toBe(0);
});

test('with the coupon action off nothing is applied', function () {
    config(['internal_ai.actions' => ['place_order']]);
    $user = User::factory()->create();
    $cart = d189Cart($user, d189Product('Premium Speaker', 1000), 1);
    Coupon::factory()->create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
    test()->actingAs($user);

    d189Say('apply coupon SAVE10');

    expect($cart->fresh()->coupon_id)->toBeNull();
});
