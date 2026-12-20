<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ReturnRequest;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wishlist;
use App\Services\InternalAi\InternalAiCatalog;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    // A saved Groq key must make no difference.
    Setting::updateOrCreate(['key' => 'ai_assistant_api_key'], ['value' => 'test-groq-key', 'group' => 'ai_assistant']);
    Http::fake();
    // Actions are off by default (InternalAiSafetyTest covers that).
    config(['internal_ai.actions' => ['cart_add', 'cart_remove', 'cart_update', 'wishlist', 'coupon', 'cancel_order', 'return_request', 'claim_bonus']]);
});

afterEach(fn () => Http::assertNothingSent());

function ask(string $message, array $extra = []): string
{
    return test()->postJson(route('assistant.chat'), ['message' => $message] + $extra)->assertOk()->json('reply');
}

function internalProduct(array $attributes = []): Product
{
    return Product::factory()->create($attributes + ['name' => 'Classic Watch', 'price' => 900, 'stock_quantity' => 10]);
}

/** @return array<string, ProductVariant> Keyed "Size/Color". */
function internalShirt(): array
{
    $product = internalProduct(['name' => 'Cotton Shirt']);

    return collect([['S', 'Red'], ['XL', 'Red'], ['L', 'Red'], ['L', 'Blue']])
        ->mapWithKeys(fn (array $option): array => [implode('/', $option) => ProductVariant::factory()->create([
            'product_id' => $product->id,
            'price' => 500,
            'stock_quantity' => 5,
            'attributes' => ['Size' => $option[0], 'Color' => $option[1]],
        ])])
        ->all();
}

function internalOrder(User $user, array $attributes = []): Order
{
    return Order::create($attributes + [
        'order_number' => 'ORD-20261201-AAAA11',
        'user_id' => $user->id,
        'status' => OrderStatus::PENDING,
        'payment_status' => 'unpaid',
        'payment_method' => 'cod',
        'subtotal' => 900,
        'total' => 970,
        'shipping_address' => ['name' => 'Rahim', 'phone' => '01712345678', 'email' => 'rahim@example.com'],
        'billing_address' => ['name' => 'Rahim', 'phone' => '01712345678'],
    ]);
}

test('it answers in English and in Bengali', function () {
    expect(ask('hello'))->toContain('Hi!')
        ->and(ask('আসসালামু আলাইকুম'))->toContain('আসসালামু আলাইকুম!');
});

test('Banglish is understood and answered in Banglish', function () {
    internalProduct();

    expect(ask('watch er dam koto'))->toContain('Classic Watch')->toContain('৳900')->toContain('Stock-e ache')->not->toMatch('/[\x{0980}-\x{09F2}]/u');
});

test('a Bengali product word finds an English-named product', function () {
    internalProduct();

    expect(ask('ঘড়ি আছে?'))->toContain('Classic Watch');
});

test('off-topic questions are refused', function (string $question, string $answer) {
    expect(ask($question))->toBe($answer);
})->with([
    ['Who is the current president of the USA?', 'I can only help with ShoppyDrive products, orders, shopping and customer support.'],
    ['বাংলাদেশের প্রধানমন্ত্রী কে?', 'আমি শুধু ShoppyDrive-এর পণ্য, অর্ডার, কেনাকাটা এবং কাস্টমার সাপোর্ট বিষয়ে সাহায্য করতে পারি।'],
]);

test('a gift request is treated as shopping, not refused', function () {
    internalProduct();

    expect(ask('Help me choose a birthday gift for my girlfriend.'))->toContain("can't judge personal taste")->toContain('Classic Watch');
});

test('a budget limits the suggestions', function () {
    internalProduct();
    internalProduct(['name' => 'Premium Watch', 'price' => 5000]);

    expect(ask('suggest a watch under 1000'))->toContain('Classic Watch')->not->toContain('Premium Watch');
});

test('products can be compared', function () {
    internalProduct();
    internalProduct(['name' => 'Night Lamp', 'price' => 350]);

    expect(ask('compare classic watch and night lamp'))->toContain('৳900')->toContain('৳350');
});

test('search, availability and a follow-up question use the conversation', function () {
    internalProduct(['stock_quantity' => 0]);

    expect(ask('do you have classic watch'))->toContain('Out of stock')
        ->and(ask('how much is it?'))->toContain('৳900');
});

test('a hidden product is never shown', function () {
    internalProduct(['is_active' => false]);

    expect(ask('classic watch price'))->not->toContain('৳900');
});

test('a guest cannot use account actions', function () {
    internalProduct();

    expect(ask('add classic watch to cart'))->toContain('log in')
        ->and(CartItem::count())->toBe(0);
});

test('adding to the cart reports what was added', function () {
    $product = internalProduct();
    actingAs(User::factory()->create());

    $response = $this->postJson(route('assistant.chat'), ['message' => 'add 2 classic watch to my cart'])->assertOk();

    expect($response->json('reply'))->toContain('Added 2 × Classic Watch')
        ->and($response->json('cart.items'))->toHaveCount(1)
        ->and((int) CartItem::where('product_id', $product->id)->value('quantity'))->toBe(2);
});

test('it never adds more than is in stock or anything sold out', function () {
    internalProduct(['stock_quantity' => 1]);
    internalProduct(['name' => 'Night Lamp', 'stock_quantity' => 0]);
    actingAs(User::factory()->create());

    expect(ask('add 3 classic watch to cart'))->toContain("isn't enough stock of Classic Watch")->not->toContain('Only 1')
        ->and(ask('add night lamp to cart'))->toContain('out of stock')
        ->and(CartItem::count())->toBe(0);
});

test('a partly matching name is asked about, not added', function () {
    internalProduct(['name' => 'Leather Belt']);
    actingAs(User::factory()->create());

    expect(ask('add leather wallet to cart'))->toContain('"wallet"')
        ->and(ask('1'))->not->toContain('Added')
        ->and(CartItem::count())->toBe(0);
});

test('the exact variant is added, never a look-alike', function () {
    $variants = internalShirt();
    actingAs(User::factory()->create());

    expect(ask('add cotton shirt L to cart'))->toContain('Which one')
        ->and(CartItem::count())->toBe(0)
        ->and(ask('blue'))->toContain('Added 1 × Cotton Shirt')
        ->and((int) CartItem::sole()->variant_id)->toBe($variants['L/Blue']->id);
});

test('a Bengali colour picks the matching variant', function () {
    $variants = internalShirt();
    actingAs(User::factory()->create());

    ask('cotton shirt L নীল কার্টে যোগ করুন');

    expect((int) CartItem::sole()->variant_id)->toBe($variants['L/Blue']->id);
});

test('a colour that is not sold is never swapped for another', function () {
    internalShirt();
    actingAs(User::factory()->create());

    expect(ask('add green cotton shirt L to cart'))->toContain('not available in "green"')
        ->and(CartItem::count())->toBe(0);
});

test('a cart line can be changed and removed', function () {
    internalProduct();
    actingAs(User::factory()->create());
    ask('add classic watch to cart');

    expect(ask('change classic watch quantity to 3 in cart'))->toContain('is now 3')
        ->and(ask('remove classic watch from cart'))->toContain('removed')
        ->and(CartItem::count())->toBe(0);
});

test('a coupon is applied and removed under the normal rules', function () {
    internalProduct();
    Coupon::factory()->create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 10]);
    actingAs(User::factory()->create());
    ask('add classic watch to cart');

    expect(ask('apply coupon SAVE10'))->toContain('SAVE10 applied')
        ->and(ask('remove coupon'))->toContain('Coupon removed')
        ->and(ask('apply coupon NOPE99'))->toContain('not valid');
});

test('the wishlist can be changed', function () {
    internalProduct();
    actingAs(User::factory()->create());

    expect(ask('add classic watch to wishlist'))->toContain('added to your wishlist')
        ->and(Wishlist::count())->toBe(1)
        ->and(ask('remove classic watch from wishlist'))->toContain('removed')
        ->and(Wishlist::count())->toBe(0);
});

test('a guest needs the order number and a matching contact, over two messages', function () {
    internalOrder(User::factory()->create());

    expect(ask('where is my order ORD-20261201-AAAA11'))->toContain('mobile number')
        ->and(ask('01712345678'))->toContain('Status: pending');
});

test('a wrong contact reveals nothing', function () {
    internalOrder(User::factory()->create());

    expect(ask('status of order ORD-20261201-AAAA11 phone 01999999999'))->toBe("I couldn't find an order with those details. Please check them.");
});

test('a customer cannot see or cancel another customer’s order', function () {
    $order = internalOrder(User::factory()->create());
    actingAs(User::factory()->create());

    expect(ask('track order ORD-20261201-AAAA11'))->toContain("couldn't find")
        ->and(ask('cancel order ORD-20261201-AAAA11'))->toContain("couldn't find")
        ->and(ask('yes'))->toContain('nothing waiting')
        ->and($order->fresh()->status)->toBe(OrderStatus::PENDING);
});

test('cancellation needs a yes', function () {
    $user = User::factory()->create();
    $order = internalOrder($user);
    actingAs($user);

    expect(ask('cancel my order'))->toContain('Reply **yes**')
        ->and($order->fresh()->status)->toBe(OrderStatus::PENDING)
        ->and(ask('yes'))->toContain('has been cancelled')
        ->and($order->fresh()->status)->toBe(OrderStatus::CANCELLED);
});

test('saying no or changing the subject drops the pending cancellation', function () {
    $user = User::factory()->create();
    $order = internalOrder($user);
    actingAs($user);

    ask('cancel my order');
    expect(ask('না'))->toContain('কিছুই পরিবর্তন করা হয়নি');

    ask('cancel my order');
    ask('delivery charge?');
    ask('yes');

    expect($order->fresh()->status)->toBe(OrderStatus::PENDING);
});

test('a confirmation expires', function () {
    $user = User::factory()->create();
    $order = internalOrder($user);
    actingAs($user);
    ask('cancel my order');

    $this->travel(6)->minutes();
    ask('yes');

    expect($order->fresh()->status)->toBe(OrderStatus::PENDING);
});

test('an unverified or anonymized customer cannot act through the chat', function (array $state) {
    $user = User::factory()->create($state);
    $order = internalOrder($user);
    actingAs($user);

    ask('cancel my order');
    ask('yes');

    expect($order->fresh()->status)->toBe(OrderStatus::PENDING);
})->with([
    'unverified' => [['email_verified_at' => null]],
    'anonymized' => [['anonymized_at' => now()]],
]);

test('a session from before a password change cannot act', function () {
    $user = User::factory()->create();
    $order = internalOrder($user);
    actingAs($user);

    $this->withSession(['password_hash_web' => 'hash-of-an-old-password'])
        ->postJson(route('assistant.chat'), ['message' => 'cancel my order'])
        ->assertJsonPath('reply', fn (string $reply): bool => str_contains($reply, 'log in'));

    expect($order->fresh()->status)->toBe(OrderStatus::PENDING);
});

test('a pending action never carries over to another account', function () {
    $first = User::factory()->create();
    internalOrder($first);
    $second = User::factory()->create();
    $other = internalOrder($second, ['order_number' => 'ORD-20261201-BBBB22']);

    actingAs($first);
    ask('cancel my order');
    actingAs($second);

    expect(ask('yes'))->toContain('nothing waiting')
        ->and($other->fresh()->status)->toBe(OrderStatus::PENDING);
});

test('a return asks for a reason, lists the items and needs a yes', function () {
    $user = User::factory()->create();
    $order = internalOrder($user, ['status' => OrderStatus::DELIVERED, 'delivered_at' => now()->subDay()]);
    $order->items()->create(['product_id' => internalProduct()->id, 'product_name' => 'Classic Watch', 'quantity' => 2, 'price' => 450, 'subtotal' => 900, 'product_snapshot' => ['name' => 'Classic Watch']]);
    actingAs($user);

    expect(ask('I want to return my order'))->toContain('Why')
        ->and(ask('It arrived scratched'))->toContain('2 × Classic Watch')->toContain('arrived scratched')
        ->and(ReturnRequest::count())->toBe(0)
        ->and(ask('yes'))->toContain('submitted')
        ->and(ReturnRequest::count())->toBe(1);
});

test('delivery charges and policies come from the store’s own data', function () {
    Setting::updateOrCreate(['key' => 'shipping_rate_inside_dhaka'], ['value' => 70, 'group' => 'shipping']);
    Page::updateOrCreate(['slug' => 'return-policy'], ['title' => 'Return Policy', 'content' => '<p>Items must be unused and in their box.</p>', 'is_published' => true]);

    expect(ask('delivery charge inside Dhaka'))->toContain('৳70')
        ->and(ask('return policy'))->toContain('7 days')->toContain('unused')
        ->and(ask('রিটার্ন পলিসি'))->toContain('ইংরেজিতে')->not->toContain('unused');
});

test('asking for a human gives the real contact routes without claiming a transfer', function () {
    Setting::updateOrCreate(['key' => 'whatsapp_number'], ['value' => '8801700000000', 'group' => 'general']);

    expect(ask('I want to talk to a human'))->toContain("can't transfer")->toContain('https://wa.me/8801700000000');
});

test('invalid messages are rejected', function () {
    $this->postJson(route('assistant.chat'), ['message' => str_repeat('a', 1001)])->assertStatus(422);
});

test('the rate limit applies', function () {
    foreach (range(1, 60) as $i) {
        ask('hello');
    }

    $this->postJson(route('assistant.chat'), ['message' => 'hello'])->assertStatus(429);
});

test('an internal failure returns an apology and never falls back to Groq', function () {
    $this->mock(InternalAiCatalog::class)->shouldReceive('terms')->andThrow(new RuntimeException('boom'));

    expect(ask('classic watch'))->toContain('having trouble');
});

test('a category is listed from one word of its name', function () {
    $category = Category::factory()->create(['name' => 'Toys & Games', 'slug' => 'toys-games']);
    internalProduct(['name' => 'Puzzle Box', 'category_id' => $category->id]);

    expect(ask('show me toys'))->toContain('Puzzle Box')
        ->and(ask('খেলনা দেখান'))->toContain('Puzzle Box');
});

test('a message naming nothing does not repeat the last product', function () {
    internalProduct();
    ask('classic watch price');

    expect(ask('what is 2+2'))->not->toContain('৳900')
        ->and(ask('hmm ok'))->not->toContain('৳900');
});

test('a question about an unnamed product asks which one', function () {
    expect(ask('is it in stock?'))->toContain('Which product');
});

test('“remove it” removes the item just added', function () {
    internalProduct();
    actingAs(User::factory()->create());
    ask('add classic watch to cart');

    expect(ask('remove it'))->toContain('removed')
        ->and(CartItem::count())->toBe(0);
});

test('a question about the shop it cannot answer points to the team', function () {
    expect(ask('where are you located'))->toContain("don't have that information");
});
