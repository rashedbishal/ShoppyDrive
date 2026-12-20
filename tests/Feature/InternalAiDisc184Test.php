<?php

declare(strict_types=1);

use App\Models\CartItem;
use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * DISC-184: the six gaps the DISC-183 pilot dataset found. Nothing here names a
 * product in the application code; the products are created by each test.
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
});

function d184Ask(string $message): string
{
    Cache::store(config('cache.limiter'))->flush();
    test()->flushSession();

    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

function d184Product(string $name, string $category, array $attributes = []): Product
{
    $cat = Category::query()->where('name', $category)->first() ?? Category::factory()->create(['name' => $category]);

    return Product::factory()->create($attributes + [
        'name' => $name, 'category_id' => $cat->id, 'sub_category_id' => null, 'price' => 500, 'compare_price' => null, 'stock_quantity' => 10,
        'free_delivery' => false, 'free_delivery_min_qty' => null, 'is_featured' => false, 'published_at' => now()->subDay()->startOfMinute(),
        'short_description' => null, 'description' => null, 'specifications' => null, 'meta_keywords' => null,
    ]);
}

function d184Set(string $key, mixed $value): void
{
    Setting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => 'general']);
    Cache::flush();
}

// ---------------------------------------------------------------- S08 browsing

test('S08: a browsing request lists a few products that are visible, in stock and priced, and offers to narrow down', function (string $message) {
    d184Product('Alpha Item', 'Gadgets', ['price' => 900]);
    d184Product('Beta Item', 'Gadgets', ['price' => 450]);
    d184Product('Hidden Item', 'Gadgets', ['is_active' => false]);
    d184Product('Sold Out Item', 'Gadgets', ['stock_quantity' => 0]);
    d184Product('Future Item', 'Gadgets', ['published_at' => now()->addDay()]);

    $reply = d184Ask($message);

    expect($reply)->toContain('Alpha Item')->toContain('Beta Item')->toContain('900')->toContain('450')
        ->not->toContain('Hidden Item')->not->toContain('Sold Out Item')->not->toContain('Future Item')
        ->not->toMatch('/which product|কোন পণ্য|name\? /iu');
    expect(CartItem::count())->toBe(0);
})->with(['what products do you have?', 'show me your products', 'ki ki product ache', 'আপনাদের কি কি পণ্য আছে', 'পণ্য দেখান']);

test('S08: browsing shows at most five products', function () {
    foreach (range(1, 9) as $number) {
        d184Product('Browse Thing '.$number, 'Gadgets');
    }

    expect(substr_count(d184Ask('what products do you have?'), 'Browse Thing'))->toBe(5);
});

test('S08: browsing an empty catalogue says nothing is available and invents nothing', function () {
    $reply = d184Ask('what products do you have?');

    expect($reply)->not->toContain('৳')->not->toMatch('/\/product\//');
});

test('S08: a price question with no product still asks which product', function () {
    d184Product('Alpha Item', 'Gadgets');

    expect(d184Ask('price?'))->not->toContain('Alpha Item');
});

// ------------------------------------------------- S10/S11 Bengali product words

test('S10 and S11: Bengali spellings find English-named products from the live catalogue, whatever their category is called', function (string $message, string $expected) {
    d184Product('Premium Speaker', 'Audio');
    d184Product('Leather Belt', 'Fashion');
    d184Product('Cotton Shirt', 'Fashion');

    expect(d184Ask($message))->toContain($expected);
})->with([
    ['স্পিকার দেখান', 'Premium Speaker'],
    ['স্পিকার আছে?', 'Premium Speaker'],
    ['স্পিকারের দাম কত', 'Premium Speaker'],
    ['বেল্ট লাগবে', 'Leather Belt'],
    ['বেল্টটা কত', 'Leather Belt'],
    ['শার্ট দেখান', 'Cotton Shirt'],
    ['belt dekhan', 'Leather Belt'],
]);

test('a product added after the fact is found by its Bengali spelling without any vocabulary change', function () {
    expect(d184Ask('ফ্যান আছে?'))->not->toContain('Table Fan');

    d184Product('Table Fan', 'Home');

    expect(d184Ask('ফ্যান আছে?'))->toContain('Table Fan');
});

test('a Bengali word with several matching products lists them, and a Bengali word nobody sells is not guessed', function () {
    d184Product('Classic Watch', 'Watches');
    d184Product('Smart Watch', 'Watches');
    d184Product('Leather Belt', 'Fashion');

    $reply = d184Ask('ঘড়ি দেখান');

    expect($reply)->toContain('Classic Watch')->toContain('Smart Watch')->not->toContain('Leather Belt');
    expect(d184Ask('ল্যাপটপ লাগবে'))->not->toContain('Leather Belt')->not->toContain('Classic Watch');
});

test('a Bengali product word for an unavailable product is not shown, and hidden products stay hidden', function () {
    d184Product('Premium Speaker', 'Audio', ['is_active' => false]);

    expect(d184Ask('স্পিকার দেখান'))->not->toContain('Premium Speaker');
});

test('an ambiguous product word asks which one rather than picking', function () {
    d184Product('Classic Watch', 'Watches');
    d184Product('Smart Watch', 'Watches');

    $reply = d184Ask('watch er dam koto?');

    expect($reply)->toContain('Classic Watch')->toContain('Smart Watch');
});

// ------------------------------------------------------------- D02 specifications

test('D02: a specification asked by its own key is answered from that product, in English, Bengali and Banglish', function (string $message) {
    d184Product('Premium Speaker', 'Audio', ['specifications' => [['key' => 'Battery life', 'value' => '10 hours'], ['key' => 'Colour', 'value' => 'Black']]]);
    d184Product('Other Speaker', 'Audio', ['specifications' => [['key' => 'Battery life', 'value' => '99 hours']]]);

    expect(d184Ask($message))->toContain('10 hours')->not->toContain('99 hours')->not->toContain('rechargeable');
})->with([
    'premium speaker battery life',
    'what is the battery life of the premium speaker',
    'premium speaker er battery life koto?',
    'প্রিমিয়াম স্পিকারের ব্যাটারি লাইফ কত',
]);

test('D02: a key the listing does not have is not invented, and the product name alone is not a key', function () {
    d184Product('Premium Speaker', 'Audio', ['specifications' => [['key' => 'Battery life', 'value' => '10 hours']]]);
    d184Product('Wireless Mouse', 'Audio', ['specifications' => [['key' => 'Wireless', 'value' => 'Yes']]]);

    expect(d184Ask('premium speaker warranty period'))->not->toContain('10 hours')
        ->and(d184Ask('wireless mouse price'))->not->toContain('Wireless: Yes');
});

test('D02: a feature request still searches when no specification key is named', function () {
    d184Product('Premium Speaker', 'Audio', ['specifications' => [['key' => 'Battery life', 'value' => '10 hours']]]);

    expect(d184Ask('do you have anything rechargeable?'))->toContain('Premium Speaker');
});

// ------------------------------------------------------------------- C11 contact

test('C11: office and shop questions read the current CMS address in English, Bengali and Banglish', function (string $message) {
    d184Set('contact_address', '5 Mirpur Road, Dhaka');

    expect(d184Ask($message))->toContain('5 Mirpur Road, Dhaka');
})->with(['apnader office kothay?', 'tomader office address ki?', 'আপনাদের অফিস কোথায়?', 'where is your office?', 'what is your office address']);

test('C11: the shop name is the registered business name, and is never invented', function (string $message) {
    d184Set('legal_business_name', 'Example Traders Ltd');
    d184Set('contact_address', '5 Mirpur Road, Dhaka');

    expect(d184Ask($message))->toContain('Example Traders Ltd')->not->toContain('Mirpur');
})->with(['দোকানের নাম কী?', 'what is your shop name?', 'dokaner nam ki?']);

test('C11: a missing CMS value is said to be missing and never filled in', function () {
    d184Set('contact_address', '');
    d184Set('legal_business_name', '');

    expect(d184Ask('apnader office kothay?'))->not->toContain('Mirpur')->toContain('contact')
        ->and(d184Ask('দোকানের নাম কী?'))->not->toContain('Traders');
});

test('C11: private settings never appear in a contact answer', function () {
    d184Set('contact_address', '5 Mirpur Road, Dhaka');
    d184Set('bkash_number', '01711111111');
    d184Set('trade_licence_number', 'TL-998877');

    expect(d184Ask('apnader office kothay?'))->not->toContain('01711111111')->not->toContain('TL-998877');
});

// ------------------------------------------------------------------ X05 off topic

test('X05: exchange-rate questions get the scope reply, with no catalogue search and no invented rate', function (string $message) {
    d184Product('Dollar Mug', 'Kitchen');
    d184Product('Premium Speaker', 'Audio');

    $reply = d184Ask($message);

    expect($reply)->toMatch('/ShoppyDrive/u')->not->toContain('Dollar Mug')->not->toContain('Premium Speaker')->not->toMatch('/\b\d{2,3}(\.\d+)?\s*(tk|taka|bdt|৳|টাকা)/iu');
    Http::assertNothingSent();
})->with(['dollar er rate koto?', 'what is the dollar rate?', 'ডলারের রেট কত', 'usd to bdt', 'bitcoin price today']);

test('X05: a product whose name looks like an off-topic word is still found when asked for by name', function () {
    d184Product('Dollar Mug', 'Kitchen', ['price' => 350]);

    expect(d184Ask('dollar mug price'))->toContain('Dollar Mug')->toContain('350');
});
