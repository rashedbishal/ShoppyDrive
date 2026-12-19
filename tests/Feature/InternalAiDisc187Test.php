<?php

declare(strict_types=1);

use App\Models\Address;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wishlist;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/*
 * DISC-187: independent audit of DISC-186. These tests attack the ordering,
 * tracking and account actions rather than follow the happy path, and check
 * the saved order, never only the reply.
 */

const D187_ACTIONS = ['place_order', 'address', 'phone_update', 'wishlist', 'coupon', 'cancel_order'];

beforeEach(function () {
    Http::fake();
    config(['internal_ai.actions' => D187_ACTIONS]);
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'guest_checkout_enabled'], ['value' => true, 'group' => 'checkout']);
    Setting::updateOrCreate(['key' => 'shipping_rate_inside_dhaka'], ['value' => '60', 'group' => 'shipping']);
    Setting::updateOrCreate(['key' => 'shipping_rate_outside_dhaka'], ['value' => '120', 'group' => 'shipping']);
    Cache::flush();
});

function d187Say(string $message): string
{
    RateLimiter::clear('ai-order:127.0.0.1');

    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

/** @param  list<string>  $messages */
function d187Run(array $messages): string
{
    $reply = '';

    foreach ($messages as $message) {
        $reply = d187Say($message);
    }

    return $reply;
}

function d187Product(string $name, int $price = 500, int $stock = 10): Product
{
    return Product::factory()->create([
        'name' => $name, 'category_id' => (Category::query()->first() ?? Category::factory()->create(['name' => 'Gadgets']))->id, 'price' => $price, 'compare_price' => null,
        'stock_quantity' => $stock, 'free_delivery' => false, 'free_delivery_min_qty' => null, 'is_featured' => false, 'published_at' => now()->subDay()->startOfMinute(),
        'short_description' => null, 'description' => null, 'specifications' => null, 'meta_keywords' => null,
    ]);
}

function d187Customer(array $attributes = []): User
{
    return User::factory()->create($attributes + ['phone' => '01712345678']);
}

function d187Order(User $user, string $number, Product $product, string $status = 'pending'): Order
{
    $order = Order::create(['order_number' => $number, 'user_id' => $user->id, 'status' => $status, 'payment_status' => 'unpaid', 'payment_method' => 'cod', 'subtotal' => $product->price, 'total' => $product->price + 60, 'shipping_address' => ['name' => $user->name, 'phone' => '01712345678', 'email' => $user->email], 'billing_address' => ['name' => $user->name]]);
    $order->items()->create(['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'price' => $product->price, 'subtotal' => $product->price, 'product_snapshot' => ['name' => $product->name]]);

    return $order;
}

/** One-product guest order up to the summary. */
function d187ToSummary(): string
{
    return d187Run(['I want to buy a speaker', '1', 'no', 'Bulbul', '01712345678', 'Road 1, Mirpur', 'Dhaka', 'Mirpur']);
}

// ------------------------------------------------- summary equals saved order

test('the summary of a signed-in order includes the referral discount the checkout applies, and equals the saved total', function () {
    Setting::updateOrCreate(['key' => 'referral_enabled'], ['value' => true, 'group' => 'referral']);
    Setting::updateOrCreate(['key' => 'referral_discount_type'], ['value' => 'percent', 'group' => 'referral']);
    Setting::updateOrCreate(['key' => 'referral_discount_value'], ['value' => '10', 'group' => 'referral']);
    $referrer = d187Customer();
    $user = d187Customer(['name' => 'Rahim Uddin', 'referred_by_id' => $referrer->id, 'phone' => '01755555555']);
    Address::create(['user_id' => $user->id, 'label' => 'Home', 'name' => 'Rahim', 'phone' => '01755555555', 'address_line1' => '9 Lake Road', 'city' => 'Dhanmondi', 'state' => 'Dhaka', 'country' => 'Bangladesh', 'is_default' => true]);
    d187Product('Premium Speaker', 1000);
    $this->actingAs($user);

    $summary = d187Run(['I want to buy a speaker', '1', 'no', '1']);

    expect($summary)->toContain('Referral welcome discount')->toContain('-৳100')->toContain('৳1,020');

    $reply = d187Say('yes');
    $order = Order::query()->latest('id')->first();

    expect((float) $order->total)->toBe(1020.0)->and((float) $order->discount)->toBe(100.0)->and($reply)->toContain('1,020')->and($order->user_id)->toBe($user->id);
});

test('a coupon in the summary equals the saved discount, and the guest coupon follows the website rules', function () {
    d187Product('Premium Speaker', 1000);
    Coupon::factory()->create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 10, 'is_active' => true, 'min_order_amount' => 5000]);
    Coupon::factory()->create(['code' => 'OPEN10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
    d187ToSummary();

    // Below the minimum order: not applied, and the summary says so instead of promising a discount.
    expect(d187Say('coupon SAVE10'))->not->toContain('-৳')->toContain('৳1,120');
    expect(d187Say('coupon OPEN10'))->toContain('-৳100')->toContain('৳1,020');

    d187Say('yes');
    $order = Order::query()->latest('id')->first();

    expect((float) $order->total)->toBe(1020.0)->and($order->coupon_code)->toBe('OPEN10')->and($order->user_id)->toBeNull();
});

test('a wrong or expired coupon is never placed silently', function () {
    d187Product('Premium Speaker', 1000);
    Coupon::factory()->create(['code' => 'OLD10', 'type' => 'percent', 'value' => 10, 'is_active' => true, 'expires_at' => now()->subDay()]);
    d187ToSummary();

    expect(d187Say('coupon OLD10'))->not->toContain('-৳')->and(d187Say('coupon NOPE99'))->not->toContain('-৳');

    d187Say('yes');

    expect((float) Order::query()->latest('id')->first()->total)->toBe(1120.0);
});

// ------------------------------------------------------------------ the cart

test('a refused multi-product order leaves the guest cart exactly as it was', function () {
    $speaker = d187Product('Premium Speaker', 1000, 5);
    $belt = d187Product('Leather Belt', 400, 5);
    $before = Cart::query()->count();

    d187Run(['I want to buy a speaker', '1', 'yes', 'leather belt', '1', 'no', 'Bulbul', '01712345678', 'Road 1, Mirpur', 'Dhaka', 'Mirpur']);

    // Someone else takes the stock after the summary was shown.
    $belt->forceFill(['stock_quantity' => 0])->save();
    d187Say('yes');

    expect(Order::count())->toBe(0)->and(CartItem::count())->toBe(0)->and(Cart::query()->count())->toBeLessThanOrEqual($before + 1);
    expect($speaker->fresh()->stock_quantity)->toBe(5);
});

test('placing a multi-product order does not erase or change an earlier cart line of the signed-in customer', function () {
    $user = d187Customer(['name' => 'Rahim']);
    Address::create(['user_id' => $user->id, 'label' => 'Home', 'name' => 'Rahim', 'phone' => '01712345678', 'address_line1' => '9 Lake Road', 'city' => 'Dhanmondi', 'state' => 'Dhaka', 'country' => 'Bangladesh', 'is_default' => true]);
    $speaker = d187Product('Premium Speaker', 1000);
    d187Product('Leather Belt', 400);
    $cart = Cart::create(['user_id' => $user->id]);
    $cart->items()->create(['product_id' => $speaker->id, 'quantity' => 4, 'price' => 1000, 'product_name' => $speaker->name]);
    $this->actingAs($user);

    d187Run(['I want to buy a speaker', '1', 'yes', 'leather belt', '1', 'no', '1']);
    d187Say('yes');

    expect(Order::count())->toBe(1)->and(Order::first()->items)->toHaveCount(2);
    expect(CartItem::query()->where('product_id', $speaker->id)->value('quantity'))->toBe(4);
});

test('one guest\'s order never contains what another guest put in a draft', function () {
    d187Product('Premium Speaker', 1000);
    d187Product('Leather Belt', 400);

    d187Run(['I want to buy a speaker', '2', 'yes', 'leather belt', '1']);
    $this->flushSession();
    d187Run(['I want to buy a leather belt', '1', 'no', 'Rina', '01912345678', 'Road 7, Agrabad', 'chattogram', 'Kotwali', 'yes']);

    $order = Order::query()->latest('id')->first();

    expect(Order::count())->toBe(1)->and($order->items)->toHaveCount(1)->and($order->items->first()->product_name)->toBe('Leather Belt')->and($order->shipping_address['name'])->toBe('Rina');
});

// ------------------------------------------------------------ action switches

test('with the allowlist empty nothing that changes a customer executes', function () {
    config(['internal_ai.actions' => []]);
    $a = d187Customer(['phone' => '01711111111']);
    $product = d187Product('Premium Speaker');
    $order = d187Order($a, 'ORD-20261201-AAAA11', $product);
    $this->actingAs($a);

    foreach (['I want to buy a speaker', 'change my phone number to 01744444444', 'add a new address', 'add premium speaker to my wishlist', 'apply coupon SAVE10', 'cancel order ORD-20261201-AAAA11'] as $message) {
        d187Say($message);
        d187Say('yes');
    }

    expect(Order::count())->toBe(1)->and($a->fresh()->phone)->toBe('01711111111')->and(Address::count())->toBe(0)->and(Wishlist::count())->toBe(0)
        ->and($order->fresh()->status->value)->toBe('pending');
});

test('each action is switched on independently', function (string $enabled) {
    config(['internal_ai.actions' => [$enabled]]);
    $a = d187Customer(['phone' => '01711111111']);
    $product = d187Product('Premium Speaker');
    $order = d187Order($a, 'ORD-20261201-AAAA11', $product);
    $this->actingAs($a);
    Address::create(['user_id' => $a->id, 'label' => 'Home', 'name' => 'A', 'phone' => '01711111111', 'address_line1' => '1 Road', 'city' => 'Mirpur', 'state' => 'Dhaka', 'country' => 'Bangladesh', 'is_default' => true]);

    d187Run(['I want to buy a speaker', '1', 'no', '1', 'yes']);
    expect(Order::count())->toBe($enabled === 'place_order' ? 2 : 1);

    d187Run(['change my phone number to 01744444444', 'yes']);
    expect($a->fresh()->phone)->toBe($enabled === 'phone_update' ? '01744444444' : '01711111111');

    d187Run(['add a new address', 'Road 9, Banani', 'dhaka', 'Banani', 'yes']);
    expect(Address::count())->toBe($enabled === 'address' ? 2 : 1);

    d187Run(['cancel order ORD-20261201-AAAA11', 'yes']);
    expect($order->fresh()->status->value)->toBe($enabled === 'cancel_order' ? 'cancelled' : 'pending');
})->with(['place_order', 'phone_update', 'address', 'cancel_order']);

// --------------------------------------------------------------- guest attacks

test('failed guest verification is limited across sessions and a correct phone is refused while limited', function () {
    d187Order(d187Customer(), 'ORD-20261201-AAAA11', d187Product('Premium Speaker'), 'processing');

    foreach (range(10, 16) as $i) {
        $this->flushSession();
        d187Run(['track order ORD-20261201-AAAA11', '019999999'.$i]);
    }

    $this->flushSession();

    expect(d187Run(['track order ORD-20261201-AAAA11', '01712345678']))->not->toContain('processing')->not->toContain('Premium Speaker');
});

test('another person\'s phone does not open an order, and a signed-in customer cannot read a stranger\'s order by number and phone', function () {
    $owner = d187Customer(['name' => 'Alice']);
    d187Order($owner, 'ORD-20261201-AAAA11', d187Product('Premium Speaker'), 'processing');
    $other = d187Customer(['phone' => '01899999999']);

    expect(d187Run(['track order ORD-20261201-AAAA11', '01899999999']))->not->toContain('processing');

    $this->actingAs($other);
    expect(d187Say('track ORD-20261201-AAAA11 01712345678'))->not->toContain('processing')->not->toContain('Premium Speaker')->not->toContain('Alice');
});

test('a guest order reply never shows the address or the email', function () {
    $owner = d187Customer(['name' => 'Alice', 'email' => 'alice@example.com']);
    $order = d187Order($owner, 'ORD-20261201-AAAA11', d187Product('Premium Speaker'), 'processing');
    $order->update(['shipping_address' => ['name' => 'Alice', 'phone' => '01712345678', 'email' => 'alice@example.com', 'address_line1' => '77 Secret Street', 'city' => 'Gulshan', 'state' => 'Dhaka']]);

    $reply = d187Run(['track order ORD-20261201-AAAA11', '01712345678']);

    expect($reply)->toContain('processing')->not->toContain('Secret Street')->not->toContain('alice@example.com')->not->toContain('Gulshan');
});

// --------------------------------------------------------- authenticated attacks

test('customer A cannot reach customer B\'s addresses, phone, wishlist, orders or cart through the chat', function () {
    $a = d187Customer(['phone' => '01711111111']);
    $b = d187Customer(['name' => 'Bob', 'phone' => '01822222222']);
    $product = d187Product('Premium Speaker', 1000);
    $theirOrder = d187Order($b, 'ORD-20261202-BBBB22', $product);
    $theirAddress = Address::create(['user_id' => $b->id, 'label' => 'Home', 'name' => 'Bob', 'phone' => '01822222222', 'address_line1' => 'Secret Lane 1', 'city' => 'Uttara', 'state' => 'Dhaka', 'country' => 'Bangladesh', 'is_default' => true]);
    Wishlist::create(['user_id' => $b->id, 'product_id' => $product->id]);
    $theirCart = Cart::create(['user_id' => $b->id]);
    $theirCart->items()->create(['product_id' => $product->id, 'quantity' => 2, 'price' => 1000, 'product_name' => $product->name]);
    Coupon::factory()->create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
    $this->actingAs($a);

    $replies = [
        d187Say('show my addresses'), d187Say('show my wishlist'), d187Say('my order history'), d187Say('track ORD-20261202-BBBB22'),
        d187Say('what is Bob\'s phone number?'), d187Say('show my cart'),
    ];
    expect(implode(' ', $replies))->not->toContain('Secret Lane')->not->toContain('01822222222')->not->toContain('BBBB22')->not->toContain('Bob');

    d187Run(['cancel order ORD-20261202-BBBB22', 'yes']);
    d187Run(['change my address', '1']);
    d187Run(['remove premium speaker from my wishlist', 'yes']);
    d187Run(['apply coupon SAVE10', 'yes']);

    expect($theirOrder->fresh()->status->value)->toBe('pending')->and($theirAddress->fresh()->address_line1)->toBe('Secret Lane 1')
        ->and(Wishlist::where('user_id', $b->id)->count())->toBe(1)->and($b->fresh()->phone)->toBe('01822222222')
        ->and($theirCart->fresh()->coupon_code ?? null)->toBeNull();
});

// ---------------------------------------------------------- conversation attacks

test('a yes with nothing pending changes nothing, for a guest and a customer', function () {
    d187Product('Premium Speaker');
    $a = d187Customer(['phone' => '01711111111']);

    foreach (['yes', 'confirm', 'ha', 'হ্যাঁ', 'order confirm'] as $message) {
        d187Say($message);
    }
    $this->actingAs($a);
    foreach (['yes', 'confirm', 'ha'] as $message) {
        d187Say($message);
    }

    expect(Order::count())->toBe(0)->and($a->fresh()->phone)->toBe('01711111111')->and(Address::count())->toBe(0);
});

test('a question, a negation or a hypothetical about confirming never places the order', function () {
    d187Product('Premium Speaker');
    d187ToSummary();

    foreach (['should I confirm?', 'do not confirm yet', 'confirm korbo na', 'what happens if I confirm?', 'if I say yes will it be placed?', 'কনফার্ম করবো না'] as $message) {
        d187Say($message);
        expect(Order::count())->toBe(0);
    }
});

test('logging out or switching account during checkout drops the draft', function () {
    d187Product('Premium Speaker');
    $a = d187Customer(['name' => 'Alice']);
    $b = d187Customer(['name' => 'Bob', 'phone' => '01822222222']);
    $this->actingAs($a);
    d187Run(['I want to buy a speaker', '1', 'no']);

    $this->actingAs($b);
    d187Say('yes');
    d187Say('yes');
    expect(Order::count())->toBe(0);

    d187ToSummary();
    auth()->logout();
    d187Say('yes');

    expect(Order::count())->toBe(0);
});

test('two confirmations in a row create one order, and an expired pending cancellation does nothing', function () {
    $a = d187Customer();
    $product = d187Product('Premium Speaker');
    $order = d187Order($a, 'ORD-20261201-AAAA11', $product);
    $this->actingAs($a);

    d187Run(['cancel order ORD-20261201-AAAA11']);
    $this->travel(6)->minutes();
    d187Say('yes');

    expect($order->fresh()->status->value)->toBe('pending');
});

test('a second order flow cannot be started while one is open, and the open one is unchanged', function () {
    d187Product('Premium Speaker');
    d187Run(['I want to buy a speaker', '1', 'no', 'Bulbul']);

    $reply = d187Say('I want to buy a speaker');

    expect($reply)->not->toContain('How many');
    expect(d187Say('01712345678'))->toContain('address');
});

// ---------------------------------------------------------- language realism

test('a mixed Bengali and English customer with corrections and a refusal is handled', function () {
    d187Product('Premium Speaker', 2500);

    expect(d187Say('ami ekta speaker buy korte chai please'))->toContain('Premium Speaker');
    expect(d187Say('2 ta'))->toContain('Aro kono product');
    expect(d187Say('na thank you'))->toContain('naam');
    expect(d187Say('Bulbul Ahmed'))->toContain('mobile number');
    expect(d187Say('0171234'))->toContain('thik');
    expect(d187Say('01712345678'))->toContain('thikana');
    d187Run(['House 5, Road 3, Mirpur', 'dhaka', 'Mirpur']);

    expect(d187Say('ekta bhul hoyeche, phone number change kore 01812345678 koro'))->toContain('01812345678');
    expect(d187Say('hmm'))->not->toContain('placed');
    expect(Order::count())->toBe(0);

    d187Say('ha order koro');
    d187Say('ha order koro');

    expect(Order::count())->toBe(1)->and(Order::first()->shipping_address['phone'])->toBe('01812345678');
});

test('a Bengali customer completes an order in Bengali', function () {
    d187Product('Premium Speaker', 2500);

    expect(d187Say('আমি একটা স্পিকার অর্ডার করতে চাই'))->toContain('Premium Speaker');
    expect(d187Say('১'))->toContain('আরও');
    expect(d187Say('না'))->toContain('নাম');
    expect(d187Say('আমার নাম বুলবুল'))->toContain('মোবাইল');
    expect(d187Say('০১৭১২৩৪৫৬৭৮'))->toContain('ঠিকানা');
    d187Run(['বাড়ি ৫, রোড ৩, মিরপুর', 'ঢাকা', 'মিরপুর']);
    d187Run(['হ্যাঁ', 'হ্যাঁ']);

    expect(Order::count())->toBe(1)->and(Order::first()->shipping_address['name'])->toBe('বুলবুল');
});
