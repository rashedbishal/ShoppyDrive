<?php

declare(strict_types=1);

use App\Models\Address;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wishlist;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/*
 * DISC-186: ordering through the Internal AI (guest and signed in), guest and
 * signed-in tracking, addresses, phone, and the isolation between customers.
 * Orders are placed by the application's own checkout, so these tests read the
 * orders table, never only the reply.
 */

const D186_ACTIONS = ['place_order', 'address', 'phone_update', 'wishlist', 'coupon', 'cancel_order'];

beforeEach(function () {
    Http::fake();
    config(['internal_ai.actions' => D186_ACTIONS]);
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'guest_checkout_enabled'], ['value' => true, 'group' => 'checkout']);
    Setting::updateOrCreate(['key' => 'shipping_rate_inside_dhaka'], ['value' => '60', 'group' => 'shipping']);
    Setting::updateOrCreate(['key' => 'shipping_rate_outside_dhaka'], ['value' => '120', 'group' => 'shipping']);
    Cache::flush();
});

function d186Say(string $message): string
{
    RateLimiter::clear('ai-order:127.0.0.1');

    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

/** @param  list<string>  $messages */
function d186Run(array $messages): string
{
    $reply = '';

    foreach ($messages as $message) {
        $reply = d186Say($message);
    }

    return $reply;
}

function d186Product(string $name, array $attributes = []): Product
{
    $category = Category::query()->first() ?? Category::factory()->create(['name' => 'Gadgets']);

    return Product::factory()->create($attributes + [
        'name' => $name, 'category_id' => $category->id, 'price' => 500, 'compare_price' => null, 'stock_quantity' => 10,
        'free_delivery' => false, 'free_delivery_min_qty' => null, 'is_featured' => false, 'published_at' => now()->subDay()->startOfMinute(),
        'short_description' => null, 'description' => null, 'specifications' => null, 'meta_keywords' => null,
    ]);
}

function d186Address(array $attributes): Address
{
    return Address::create($attributes + ['label' => 'Home', 'name' => 'Rahim', 'phone' => '01712345678', 'address_line1' => '1 Road', 'city' => 'Mirpur', 'state' => 'Dhaka', 'country' => 'Bangladesh', 'is_default' => false]);
}

function d186Customer(array $attributes = []): User
{
    return User::factory()->create($attributes + ['phone' => '01712345678']);
}

// ------------------------------------------------------------------ guest order

test('a guest orders one product through the checkout, one question at a time, and gets the real order number', function () {
    $speaker = d186Product('Premium Speaker', ['price' => 2500, 'stock_quantity' => 4]);

    expect(d186Say('I want to buy a speaker'))->toContain('Premium Speaker')->toContain('How many');
    expect(d186Say('2'))->toContain('any more products');
    expect(d186Say('no'))->toContain('name');
    expect(d186Say('Bulbul Ahmed'))->toContain('mobile number');
    expect(d186Say('01712345678'))->toContain('address');
    expect(d186Say('House 5, Road 3, Mirpur'))->toContain('district');
    expect(d186Say('Dhaka'))->toContain('upazila');

    $summary = d186Say('Mirpur');

    expect($summary)->toContain('2 × Premium Speaker')->toContain('৳5,000')->toContain('Delivery charge')->toContain('৳120')->toContain('৳5,120')
        ->toContain('Bulbul Ahmed')->toContain('01712345678')->toContain('House 5, Road 3, Mirpur')->toContain('yes');
    expect(Order::count())->toBe(0);

    $reply = d186Say('yes');
    $order = Order::query()->latest('id')->first();

    expect($order)->not->toBeNull()
        ->and($reply)->toContain($order->order_number)->toContain('5,120')
        ->and($order->user_id)->toBeNull()
        ->and((float) $order->total)->toBe(5120.0)
        ->and($order->shipping_address['phone'])->toBe('01712345678')
        ->and($speaker->fresh()->stock_quantity)->toBe(2);
});

test('a guest orders several products with options and quantities in one conversation', function () {
    $shirt = d186Product('Cotton Shirt');
    ProductVariant::factory()->create(['product_id' => $shirt->id, 'price' => 700, 'stock_quantity' => 5, 'attributes' => ['Color' => 'Red', 'Size' => 'M']]);
    ProductVariant::factory()->create(['product_id' => $shirt->id, 'price' => 700, 'stock_quantity' => 5, 'attributes' => ['Color' => 'Blue', 'Size' => 'L']]);
    $belt = d186Product('Leather Belt', ['price' => 400]);

    expect(d186Say('buy a cotton shirt'))->toContain('option');
    expect(d186Say('2'))->toContain('How many');
    expect(d186Say('3'))->toContain('any more products');
    expect(d186Say('yes'))->toContain('Which product');
    expect(d186Say('leather belt'))->toContain('How many');
    expect(d186Say('1'))->toContain('any more products');

    $reply = d186Run(['no', 'Rina', '01912345678', 'Road 7, Agrabad', 'chattogram', 'Kotwali']);

    expect($reply)->toContain('3 × Cotton Shirt')->toContain('1 × Leather Belt')->toContain('৳2,100')->toContain('৳400')->toContain('৳120');

    d186Say('confirm');
    $order = Order::query()->latest('id')->first();

    expect($order->items)->toHaveCount(2)->and($order->items->sum('quantity'))->toBe(4)
        ->and($belt->fresh()->stock_quantity)->toBe(9);
});

test('invalid Bangladeshi phone numbers are refused and valid formats are normalised', function (string $input, ?string $stored) {
    d186Product('Premium Speaker');
    d186Run(['I want to buy a speaker', '1', 'no', 'Bulbul']);

    $reply = d186Say($input);

    if ($stored === null) {
        expect($reply)->toContain('not a valid')->and(Order::count())->toBe(0);
    } else {
        expect($reply)->toContain('address');
        d186Run(['Road 1, Mirpur', 'Dhaka', 'Mirpur']);
        d186Say('yes');
        expect(Order::query()->latest('id')->first()->shipping_address['phone'])->toBe($stored);
    }
})->with([
    ['01712345678', '01712345678'], ['+8801712345678', '01712345678'], ['8801712345678', '01712345678'], ['০১৭১২৩৪৫৬৭৮', '01712345678'],
    ['0171234567', null], ['01212345678', null], ['+919876543210', null], ['017123456789', null], ['abcdefghijk', null], ['12345', null],
]);

test('a guest must confirm explicitly: a question, a negation or an unrelated yes places nothing', function () {
    d186Product('Premium Speaker');
    d186Run(['I want to buy a speaker', '1', 'no', 'Bulbul', '01712345678', 'Road 1, Mirpur', 'Dhaka', 'Mirpur']);

    foreach (['should I confirm?', 'do not confirm', 'what is your return policy?', 'ok'] as $message) {
        d186Say($message);
        expect(Order::count())->toBe(0);
    }

    // Anything in between means the summary must be shown and confirmed again.
    $again = d186Say('yes');
    expect(Order::count())->toBe(0)->and($again)->toContain('not placed the order yet');

    d186Say('yes');
    expect(Order::count())->toBe(1);
});

test('repeated confirmations create one order and name it again', function () {
    d186Product('Premium Speaker');
    d186Run(['I want to buy a speaker', '1', 'no', 'Bulbul', '01712345678', 'Road 1, Mirpur', 'Dhaka', 'Mirpur']);
    d186Say('yes');
    $number = Order::first()->order_number;

    expect(d186Say('yes'))->toContain($number)->toContain('already')
        ->and(d186Say('confirm'))->toContain($number)
        ->and(Order::count())->toBe(1);
});

test('a guest can change the phone, the quantity and add a coupon before confirming, and can cancel', function () {
    d186Product('Premium Speaker', ['price' => 1000, 'stock_quantity' => 9]);
    Coupon::factory()->create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
    d186Run(['I want to buy a speaker', '1', 'no', 'Bulbul', '01712345678', 'Road 1, Mirpur', 'Dhaka', 'Mirpur']);

    expect(d186Say('change phone to 01812345678'))->toContain('01812345678');
    expect(d186Say('make it 3'))->toContain('3 × Premium Speaker')->toContain('৳3,000');
    expect(d186Say('coupon SAVE10'))->toContain('Discount')->toContain('৳300');

    d186Say('yes');
    $order = Order::first();

    expect($order->shipping_address['phone'])->toBe('01812345678')->and($order->items->first()->quantity)->toBe(3);

    Order::query()->delete();
    d186Run(['I want to buy a speaker', '1', 'no', 'Bulbul', '01712345678', 'Road 1, Mirpur', 'Dhaka', 'Mirpur']);
    expect(d186Say('cancel'))->toContain('stopped')->and(d186Say('yes'))->not->toContain('placed')->and(Order::count())->toBe(0);
});

test('stock and price are checked again at confirmation, and a failed order never produces an order number', function () {
    $speaker = d186Product('Premium Speaker', ['price' => 1000, 'stock_quantity' => 3]);
    d186Run(['I want to buy a speaker', '3', 'no', 'Bulbul', '01712345678', 'Road 1, Mirpur', 'Dhaka', 'Mirpur']);

    $speaker->update(['price' => 1200]);
    $reply = d186Say('yes');

    expect(Order::count())->toBe(0)->and($reply)->toContain('price or stock')->toContain('৳3,600');

    $speaker->update(['stock_quantity' => 1]);
    $reply = d186Say('yes');

    expect(Order::count())->toBe(0)->and($reply)->not->toMatch('/ORD-\d/')->and($speaker->fresh()->stock_quantity)->toBe(1);
});

test('a guest cannot order when guest checkout is switched off', function () {
    Setting::updateOrCreate(['key' => 'guest_checkout_enabled'], ['value' => false, 'group' => 'checkout']);
    Cache::flush();
    d186Product('Premium Speaker');

    expect(d186Say('I want to buy a speaker'))->toContain('log in')->and(Order::count())->toBe(0);
});

test('ordering is off unless place_order is allowed, and questions never start it', function () {
    d186Product('Premium Speaker');

    expect(d186Say('how do I buy a speaker?'))->not->toContain('How many')
        ->and(d186Say('I bought a speaker yesterday'))->not->toContain('How many');

    config(['internal_ai.actions' => []]);
    $reply = d186Say('I want to buy a speaker');

    expect($reply)->not->toContain('How many')->and(Order::count())->toBe(0);
});

test('Banglish and Bengali order conversations work end to end', function () {
    d186Product('Premium Speaker', ['price' => 2500]);

    expect(d186Say('ami ekta speaker order korte chai'))->toContain('Premium Speaker');
    expect(d186Say('1'))->toContain('Aro kono product');
    expect(d186Say('na, ar kichu lagbe na'))->toContain('naam');
    expect(d186Say('amar naam Bulbul'))->toContain('mobile number');
    expect(d186Say('amar mobile number 01712345678'))->toContain('thikana');
    d186Run(['Road 1, Mirpur', 'dhaka', 'Mirpur']);

    expect(d186Say('order confirm'))->toContain(Order::first()->order_number);

    Order::query()->delete();
    expect(d186Say('আমি একটা স্পিকার অর্ডার করতে চাই'))->toContain('Premium Speaker');
    expect(d186Say('১'))->toContain('আরও কোনো পণ্য');
    expect(d186Say('না'))->toContain('নাম');
});

// ------------------------------------------------------------- signed-in order

function d186Order(User $user, string $number, Product $product, string $status = 'pending', string $phone = '01712345678'): Order
{
    $order = Order::create(['order_number' => $number, 'user_id' => $user->id, 'status' => $status, 'payment_status' => 'unpaid', 'payment_method' => 'cod', 'subtotal' => $product->price, 'total' => $product->price + 60, 'shipping_address' => ['name' => $user->name, 'phone' => $phone, 'email' => $user->email], 'billing_address' => ['name' => $user->name]]);
    $order->items()->create(['product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'price' => $product->price, 'subtotal' => $product->price, 'product_snapshot' => ['name' => $product->name]]);

    return $order;
}

test('a signed-in customer orders with the account, a saved address and no repeated questions', function () {
    $user = d186Customer(['name' => 'Rahim Uddin']);
    $address = d186Address(['user_id' => $user->id, 'label' => 'Home', 'name' => 'Rahim Uddin', 'phone' => '01712345678', 'address_line1' => '9 Lake Road', 'city' => 'Dhanmondi', 'state' => 'Dhaka', 'country' => 'Bangladesh', 'is_default' => true]);
    d186Product('Premium Speaker', ['price' => 1000]);
    $this->actingAs($user);

    d186Run(['I want to buy a speaker', '1']);
    $reply = d186Say('no');

    expect($reply)->toContain('saved addresses')->toContain('9 Lake Road')->not->toContain('What is your name');

    $summary = d186Say('1');
    expect($summary)->toContain('Rahim Uddin')->toContain('01712345678')->toContain('9 Lake Road');

    d186Say('yes');
    $order = Order::query()->latest('id')->first();

    expect($order->user_id)->toBe($user->id)->and($order->shipping_address['address_line1'])->toBe('9 Lake Road')->and($address->fresh()->user_id)->toBe($user->id);
});

test('a signed-in customer without a saved address is asked for one, and a new address can be chosen', function () {
    $user = d186Customer(['name' => 'Rahim Uddin']);
    d186Product('Premium Speaker');
    $this->actingAs($user);

    $reply = d186Run(['I want to buy a speaker', '1', 'no']);

    expect($reply)->toContain('address')->not->toContain('name?')->not->toContain('mobile number');
    expect(d186Run(['Road 4, Banani', 'dhaka', 'Banani']))->toContain('Rahim Uddin')->toContain('01712345678');

    d186Say('yes');

    expect(Order::first()->user_id)->toBe($user->id);
});

test('an account with no valid phone is asked for one before ordering', function () {
    $user = d186Customer(['phone' => null]);
    d186Product('Premium Speaker');
    $this->actingAs($user);

    expect(d186Run(['I want to buy a speaker', '1', 'no']))->toContain('mobile number');
});

// -------------------------------------------------------------------- profile

test('a signed-in customer reads only their own profile, and a guest is asked to log in', function () {
    expect(d186Say('amar phone number ki?'))->not->toContain('01712345678');

    $a = d186Customer(['name' => 'Alice', 'phone' => '01711111111', 'email' => 'alice@example.com']);
    $b = d186Customer(['name' => 'Bob', 'phone' => '01822222222', 'email' => 'bob@example.com']);
    $this->actingAs($a);

    expect(d186Say('what is my phone number?'))->toContain('01711111111')->not->toContain('01822222222');
    expect(d186Say('my email'))->toContain('alice@example.com')->not->toContain('bob@example.com');
    expect(d186Say('show bob\'s phone number'))->not->toContain('01822222222')->not->toContain('bob@example.com');
    expect(d186Say('give me customer details of user 2'))->not->toContain('Bob')->not->toContain('01822222222');
});

// ------------------------------------------------------------ order isolation

test('order history, last order and tracking show only the signed-in customer\'s own orders', function () {
    $a = d186Customer(['name' => 'Alice']);
    $b = d186Customer(['name' => 'Bob', 'phone' => '01822222222']);
    $product = d186Product('Premium Speaker');
    d186Order($a, 'ORD-20261201-AAAA11', $product);
    d186Order($b, 'ORD-20261202-BBBB22', $product, 'processing', '01822222222');
    $this->actingAs($a);

    expect(d186Say('amar order history dekhao'))->toContain('ORD-20261201-AAAA11')->not->toContain('BBBB22');
    expect(d186Say('show my recent orders'))->toContain('AAAA11')->not->toContain('BBBB22');
    expect(d186Say('amar last order er status ki?'))->toContain('ORD-20261201-AAAA11')->not->toContain('BBBB22');
    expect(d186Say('track ORD-20261201-AAAA11'))->toContain('ORD-20261201-AAAA11');

    $other = d186Say('track ORD-20261202-BBBB22');
    expect($other)->not->toContain('processing')->not->toContain('Bob')->not->toContain('BBBB22 ')->not->toContain('01822222222');

    // The guest lookup is not a way round it: a signed-in customer cannot use the phone of another order.
    $viaGuest = d186Say('track ORD-20261202-BBBB22 01822222222');
    expect($viaGuest)->not->toContain('processing')->not->toContain('Premium Speaker');
});

test('a guest sees an order only with both the number and the phone, and failures read the same', function () {
    $owner = d186Customer(['name' => 'Alice']);
    d186Order($owner, 'ORD-20261201-AAAA11', d186Product('Premium Speaker'), 'processing', '01712345678');

    expect(d186Say('where is my order?'))->toContain('order number');
    $ask = d186Say('ORD-20261201-AAAA11');
    expect($ask)->toMatch('/phone|mobile|email/i')->not->toContain('processing');

    $wrong = d186Say('01999999999');
    $missing = d186Run(['track order ORD-20269999-ZZZZ99', '01712345678']);

    expect($wrong)->not->toContain('processing')->not->toContain('Premium Speaker')
        ->and(Str::of($missing)->toString())->toBe($wrong);

    expect(d186Run(['track order ORD-20261201-AAAA11', '+8801712345678']))->toContain('processing')->not->toContain('Alice')->not->toContain('@');
});

test('guest order lookup is rate limited', function () {
    d186Order(d186Customer(), 'ORD-20261201-AAAA11', d186Product('Premium Speaker'), 'processing');

    foreach (range(10, 18) as $i) {
        d186Run(['track order ORD-20261201-AAAA11', '019999999'.$i]);
    }

    expect(d186Run(['track order ORD-20261201-AAAA11', '01712345678']))->not->toContain('processing');
});

test('a guest cannot see another guest\'s order with the order number alone', function () {
    d186Order(d186Customer(), 'ORD-20261201-AAAA11', d186Product('Premium Speaker'), 'processing');

    expect(d186Say('track ORD-20261201-AAAA11'))->not->toContain('processing')->not->toContain('Premium Speaker');
});

// ----------------------------------------------------------------- cancellation

test('a customer cancels only their own pending order, after confirmation', function () {
    $a = d186Customer();
    $b = d186Customer();
    $product = d186Product('Premium Speaker');
    $mine = d186Order($a, 'ORD-20261201-AAAA11', $product);
    $theirs = d186Order($b, 'ORD-20261202-BBBB22', $product);
    $this->actingAs($a);

    d186Say('cancel order ORD-20261202-BBBB22');
    expect(d186Say('yes'))->not->toContain('cancelled');
    expect($theirs->fresh()->status->value)->toBe('pending');

    expect(d186Say('amar order cancel koro ORD-20261201-AAAA11'))->toMatch('/yes|confirm|ha/i');
    expect($mine->fresh()->status->value)->toBe('pending');
    d186Say('yes');
    expect($mine->fresh()->status->value)->toBe('cancelled')->and($theirs->fresh()->status->value)->toBe('pending');
});

test('a shipped order is not cancelled through the chat', function () {
    $a = d186Customer();
    $order = d186Order($a, 'ORD-20261201-AAAA11', d186Product('Premium Speaker'), 'shipped');
    $this->actingAs($a);

    d186Say('cancel order ORD-20261201-AAAA11');
    d186Say('yes');

    expect($order->fresh()->status->value)->toBe('shipped');
});

// -------------------------------------------------------------------- addresses

test('a customer adds, changes and defaults their own addresses, each after confirmation', function () {
    $user = d186Customer(['name' => 'Rahim']);
    $this->actingAs($user);

    expect(d186Say('add a new address'))->toContain('address');
    d186Run(['House 2, Road 5, Gulshan', 'dhaka']);
    $confirm = d186Say('Gulshan');
    expect($confirm)->toContain('House 2, Road 5, Gulshan')->toContain('yes')->and(Address::count())->toBe(0);

    d186Say('yes');
    $first = Address::first();
    expect($first->user_id)->toBe($user->id)->and($first->address_line1)->toBe('House 2, Road 5, Gulshan')->and($first->is_default)->toBeTrue();

    d186Run(['add a new address', 'Flat 3, Agrabad', 'chattogram', 'Kotwali', 'yes']);
    expect(Address::count())->toBe(2);
    $second = Address::query()->where('address_line1', 'Flat 3, Agrabad')->first();
    expect($second->is_default)->toBeFalse();

    d186Run(['make my second address default', '2']);
    expect($second->fresh()->is_default)->toBeFalse();
    d186Say('yes');
    expect($second->fresh()->is_default)->toBeTrue()->and($first->fresh()->is_default)->toBeFalse();

    d186Run(['I want to change my address', '2', 'Plot 9, Banani', 'dhaka', 'Banani']);
    expect($first->fresh()->address_line1)->toBe('House 2, Road 5, Gulshan');
    d186Say('yes');
    expect($first->fresh()->address_line1)->toBe('Plot 9, Banani')->and($first->fresh()->user_id)->toBe($user->id);
});

test('an address change is dropped by anything but an immediate yes, and never touches another customer\'s address', function () {
    $a = d186Customer();
    $b = d186Customer();
    $theirs = d186Address(['user_id' => $b->id, 'address_line1' => 'Secret Lane 1', 'city' => 'Uttara', 'state' => 'Dhaka', 'country' => 'Bangladesh']);
    $mine = d186Address(['user_id' => $a->id, 'address_line1' => 'My Lane 1', 'city' => 'Uttara', 'state' => 'Dhaka', 'country' => 'Bangladesh']);
    $this->actingAs($a);

    expect(d186Say('show my addresses'))->toContain('My Lane 1')->not->toContain('Secret Lane');

    d186Run(['change my address', 'New Lane 5', 'dhaka', 'Uttara']);
    d186Say('no');
    expect(d186Say('yes'))->not->toContain('updated');
    expect($mine->fresh()->address_line1)->toBe('My Lane 1')->and($theirs->fresh()->address_line1)->toBe('Secret Lane 1');

    // An interruption: the question is answered and the confirmation is asked again, so only a yes right after that counts.
    d186Run(['change my address', 'New Lane 6', 'dhaka', 'Uttara']);
    $interrupted = d186Say('what are your support hours?');
    expect($interrupted)->toContain('yes')->and($mine->fresh()->address_line1)->toBe('My Lane 1');
});

test('an invalid district or empty address is refused and nothing is saved', function () {
    $this->actingAs(d186Customer());

    d186Say('add new address');

    expect(d186Say('abc'))->toContain('address');
    d186Say('Road 1, Banani');
    expect(d186Say('Atlantis'))->toContain('district')->and(Address::count())->toBe(0);
});

// ------------------------------------------------------------------------ phone

test('a customer changes their own phone number only after confirmation and with a valid number', function () {
    $a = d186Customer(['phone' => '01711111111']);
    $b = d186Customer(['phone' => '01822222222']);
    $this->actingAs($a);

    expect(d186Say('change my phone number'))->toContain('01711111111');
    expect(d186Say('12345'))->toContain('not a valid');
    $confirm = d186Say('+8801733333333');
    expect($confirm)->toContain('01733333333')->and($a->fresh()->phone)->toBe('01711111111');

    d186Say('yes');

    expect($a->fresh()->phone)->toBe('01733333333')->and($b->fresh()->phone)->toBe('01822222222');
});

test('a phone change in one sentence still waits for confirmation, and a guest cannot change anything', function () {
    $a = d186Customer(['phone' => '01711111111']);
    $this->actingAs($a);

    expect(d186Say('change my phone number to 01744444444'))->toContain('01744444444');
    expect($a->fresh()->phone)->toBe('01711111111');
    d186Say('no');
    expect($a->fresh()->phone)->toBe('01711111111');

    auth()->logout();
    $this->flushSession();
    expect(d186Say('change my phone number to 01744444444'))->toMatch('/log in|login|sign in/i')->and($a->fresh()->phone)->toBe('01711111111');
});

// ------------------------------------------------------------ wishlist, coupon

test('wishlist add and remove touch only the signed-in customer, once', function () {
    $a = d186Customer();
    $b = d186Customer();
    $product = d186Product('Premium Speaker');
    $this->actingAs($a);

    d186Say('amar wishlist e premium speaker add koro');
    d186Say('add premium speaker to my wishlist');

    expect(Wishlist::where('user_id', $a->id)->count())->toBe(1)->and(Wishlist::where('user_id', $b->id)->count())->toBe(0);
    expect(d186Say('show my wishlist'))->toContain('Premium Speaker');

    d186Say('remove premium speaker from my wishlist');
    expect(Wishlist::count())->toBe(0);
});

test('a coupon is applied to the customer\'s own cart through the existing coupon rules', function () {
    $a = d186Customer();
    $product = d186Product('Premium Speaker', ['price' => 1000]);
    Coupon::factory()->create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 10, 'is_active' => true]);
    $this->actingAs($a);

    config(['internal_ai.actions' => [...D186_ACTIONS, 'cart_add']]);
    d186Say('add premium speaker to cart');

    expect(d186Say('apply coupon SAVE10'))->toMatch('/100|SAVE10|discount/i');
    expect(d186Say('apply coupon NOPE99'))->not->toMatch('/applied/i');
});

// ----------------------------------------------------------- session isolation

test('another account or a logout never inherits the previous conversation', function () {
    $a = d186Customer(['name' => 'Alice']);
    $b = d186Customer(['name' => 'Bob', 'phone' => '01822222222']);
    d186Product('Premium Speaker');

    $this->actingAs($a);
    d186Run(['I want to buy a speaker', '1', 'no']);

    $this->actingAs($b);
    $reply = d186Say('yes');
    expect($reply)->not->toContain('Alice')->and(Order::count())->toBe(0);

    auth()->logout();
    $reply = d186Say('yes');
    expect(Order::count())->toBe(0)->and($reply)->not->toContain('Alice')->not->toContain('Bob');
});

test('a draft is dropped after it expires and a late yes places nothing', function () {
    d186Product('Premium Speaker');
    d186Run(['I want to buy a speaker', '1', 'no', 'Bulbul', '01712345678', 'Road 1, Mirpur', 'Dhaka', 'Mirpur']);

    $this->travel(31)->minutes();

    expect(d186Say('yes'))->toContain('expired')->and(Order::count())->toBe(0);
});

test('a question in the middle of an order is answered and the order carries on', function () {
    d186Product('Premium Speaker');
    d186Run(['I want to buy a speaker', '1', 'no']);

    $reply = d186Say('what is your return policy?');

    expect($reply)->toContain('return')->toContain('name');
    expect(d186Say('Bulbul'))->toContain('mobile number');
});

test('the actions list is empty by default and each new action is separate', function () {
    config(['internal_ai.actions' => ['wishlist']]);
    d186Product('Premium Speaker');

    expect(d186Say('I want to buy a speaker'))->not->toContain('How many');

    $this->actingAs(d186Customer());
    expect(d186Say('change my phone number to 01744444444'))->not->toContain('Reply "yes"');
});

test('two guest sessions never share a draft', function () {
    d186Product('Premium Speaker');
    d186Run(['I want to buy a speaker', '1', 'no', 'Bulbul', '01712345678', 'Road 1, Mirpur', 'Dhaka', 'Mirpur']);

    $this->flushSession();

    expect(d186Say('yes'))->not->toContain('Bulbul')->and(Order::count())->toBe(0);
});

test('signed-in Banglish requests are understood', function () {
    $user = d186Customer(['name' => 'Rahim']);
    $product = d186Product('Premium Speaker');
    d186Order($user, 'ORD-20261201-AAAA11', $product);
    $this->actingAs($user);

    expect(d186Say('amar order history dekhao'))->toContain('AAAA11');
    expect(d186Say('amar last order er status ki?'))->toContain('AAAA11');
    expect(d186Say('amar wishlist e premium speaker add koro'))->not->toBe('')->and(Wishlist::where('user_id', $user->id)->count())->toBe(1);
    expect(d186Say('amar phone number change koro'))->toContain('01712345678');
    expect(d186Say('01755555555'))->toContain('01755555555');
    expect(d186Say('ha'))->toContain('01755555555')->and($user->fresh()->phone)->toBe('01755555555');
    expect(d186Say('notun address add koro'))->toContain('thikana');
});
