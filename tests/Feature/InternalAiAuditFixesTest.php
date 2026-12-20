<?php

declare(strict_types=1);

use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Support\LayoutCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/InternalAiStressCatalogue.php';

/*
 * Browser audit (2026-12-20): a feature question about "noise cancelling" was read
 * as an order cancellation, and a search the shop could not answer quoted a
 * vocabulary word ("electronic") instead of what the customer typed ("earbuds").
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Cache::flush();
});

function auditOrder(User $user, string $number): Order
{
    return Order::create([
        'order_number' => $number, 'user_id' => $user->id, 'status' => 'pending', 'payment_status' => 'unpaid', 'payment_method' => 'cod',
        'subtotal' => 500, 'total' => 560,
        'shipping_address' => ['name' => 'Test', 'phone' => '01712345678', 'email' => 'test@example.com'],
        'billing_address' => ['name' => 'Test', 'phone' => '01712345678'],
    ]);
}

function auditSay(string $message): string
{
    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

it('treats noise cancelling as a product feature and not as cancelling an order', function (string $message) {
    stressProduct('TEST Buds Pro', 'TEST Goods', null, [
        'description' => '<p>Wireless earbuds with active noise cancelling.</p>', 'price' => 3200, 'stock_quantity' => 10,
        'specifications' => [['key' => 'Noise cancelling', 'value' => 'Yes']],
    ]);

    expect(auditSay($message))->not->toContain('cancelled anything')->not->toContain('Only pending orders');
})->with([
    'English' => 'does TEST Buds Pro have noise cancelling',
    'ANC' => 'does TEST Buds Pro have ANC',
    'hyphen' => 'is the noise-cancellation good on TEST Buds Pro',
]);

it('still cancels orders when the customer really means an order', function () {
    expect(auditSay('cancel my order'))->toContain('order');
});

it('quotes the words the customer typed when nothing matches, not a vocabulary word', function () {
    stressProduct('TEST P', 'TEST Goods', null, ['price' => 500, 'stock_quantity' => 10]);

    $reply = auditSay('show me earbuds under 3000');

    expect($reply)->not->toContain('"electronic"');
});

it('lists the customer\'s orders for "track all orders", even with a phone number in the message', function (string $message) {
    $user = User::factory()->create(['phone' => '01711000001']);

    $reply = (string) test()->actingAs($user)->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');

    expect($reply)->toContain('no orders')->not->toContain('account details');
})->with([
    'plain' => 'track all orders',
    'with phone' => 'my phone is 01712345678 track all orders',
]);

it('answers a short plain-English request in English after a Bengali message', function () {
    auditSay('ডেলিভারি চার্জ কত');

    expect(auditSay('show me delivery'))->toStartWith('Delivery charge')->and(auditSay('ডেলিভারি চার্জ কত'))->toStartWith('ডেলিভারি চার্জ');
});

it('keeps the Bengali conversation language for a short message with no English request in it', function () {
    stressProduct('TEST Q', 'TEST Goods', null, ['price' => 300, 'stock_quantity' => 10]);
    auditSay('ডেলিভারি চার্জ কত');

    expect(auditSay('TEST Q'))->toMatch('/\p{Bengali}|TEST Q/u');
    expect(auditSay('ok'))->toMatch('/\p{Bengali}/u');
});

it('does not carry the last search into a budget question about all products', function () {
    stressProduct('TEST Lamp', 'TEST Goods', null, ['price' => 700, 'stock_quantity' => 10]);
    stressProduct('TEST Q', 'TEST Goods', null, ['price' => 300, 'stock_quantity' => 10]);
    auditSay('show me TEST Lamp');

    expect(auditSay('cheap products under 400'))->toContain('TEST Q')->not->toContain('No product is priced');
});

it('still narrows a bare budget to the product just searched for', function () {
    stressProduct('TEST Lamp', 'TEST Goods', null, ['price' => 700, 'stock_quantity' => 10]);
    stressProduct('TEST Lamp Mini', 'TEST Goods', null, ['price' => 500, 'stock_quantity' => 10]);
    stressProduct('TEST Q', 'TEST Goods', null, ['price' => 300, 'stock_quantity' => 10]);
    auditSay('show me TEST Lamp');

    expect(auditSay('under 600'))->toContain('TEST Lamp Mini')->not->toContain('TEST Q');
});

it('answers both halves of "compare A and B and track my order"', function () {
    stressProduct('TEST P', 'TEST Goods', null, ['price' => 500, 'stock_quantity' => 10]);
    stressProduct('TEST Q', 'TEST Goods', null, ['price' => 300, 'stock_quantity' => 10]);

    expect(auditSay('compare TEST P and TEST Q and track my order'))->toContain('TEST P')->toContain('TEST Q');
});

it('ends an earlier gift search when the customer asks about all products', function () {
    stressProduct('TEST Q', 'TEST Goods', null, ['price' => 300, 'stock_quantity' => 10]);
    auditSay('i need a gift under 1000');

    expect(auditSay('cheap products under 400'))->not->toContain('gift');
});

it('lists products, not only the product in view, for "what products do you have"', function () {
    stressProduct('TEST Lamp', 'TEST Goods', null, ['price' => 700, 'stock_quantity' => 10]);
    stressProduct('TEST Q', 'TEST Goods', null, ['price' => 300, 'stock_quantity' => 10]);
    auditSay('show me TEST Lamp');

    expect(auditSay('what products do you have'))->toContain('TEST Q')->toContain('TEST Lamp');
});

it('still finds the base product of a line when many names share the first word', function () {
    for ($i = 1; $i <= 70; $i++) {
        stressProduct('TEST Widget Accessory Kit Number '.$i, 'TEST Goods', null, ['price' => 100 + $i, 'stock_quantity' => 10]);
    }

    stressProduct('TEST Widget Pro', 'TEST Goods', null, ['price' => 900, 'stock_quantity' => 10]);
    stressProduct('TEST Widget', 'TEST Goods', null, ['price' => 400, 'stock_quantity' => 10]);
    expect(auditSay('TEST Widget Pro'))->toContain('TEST Widget Pro')->not->toContain('Accessory Kit');
    expect(auditSay('price of TEST Widget Pro'))->toContain('900')->not->toContain('Accessory Kit');
    expect(auditSay('is TEST Widget Pro available'))->toContain('TEST Widget Pro')->not->toContain('Accessory Kit');

    expect(auditSay('what about the normal one?'))->toContain('TEST Widget')->not->toContain('TEST Widget Pro');
});

it('does not call an unmatched search a gift search left over from earlier', function () {
    stressProduct('TEST Q', 'TEST Goods', null, ['price' => 300, 'stock_quantity' => 10]);
    auditSay('i need a gift under 1000');

    expect(auditSay('show me earbuds under 3000'))->toContain('earbuds')->not->toContain('gift');
});

it('does not read "my phone is 017..." as a question about the account', function () {
    $reply = auditSay('my phone is 01712345678 deliver to Dhaka');

    expect($reply)->not->toContain('log in')->not->toContain('account details');
});

it('says the budget when the customer asks for all products under an amount', function () {
    stressProduct('TEST Q', 'TEST Goods', null, ['price' => 300, 'stock_quantity' => 10]);

    expect(auditSay('products under 600'))->toContain('600')->toContain('TEST Q')->not->toContain('personal taste');
});

it('answers for the product whose whole name was typed, not for its neighbours', function (string $message) {
    foreach ([['TEST P', 500], ['TEST Q', 300], ['TEST Plain', 400]] as [$name, $price]) {
        stressProduct($name, 'TEST Goods', null, ['price' => $price, 'stock_quantity' => 10]);
    }

    $reply = auditSay($message);

    expect($reply)->toContain('TEST Q')->not->toContain('TEST P')->not->toContain('TEST Plain')->not->toContain('Why these');
})->with(['I want to buy TEST Q', 'buy TEST Q', 'TEST Q kinbo', 'আমি TEST Q কিনতে চাই']);

it('still lists products for a wish that has a budget or names no whole product', function () {
    stressProduct('TEST P', 'TEST Goods', null, ['price' => 500, 'stock_quantity' => 10]);
    stressProduct('TEST Q', 'TEST Goods', null, ['price' => 300, 'stock_quantity' => 10]);

    expect(auditSay('I want to buy TEST Q under 400'))->toContain('TEST Q')
        ->and(auditSay('I want to buy something'))->not->toContain('Unknown');
});

it('answers a comparison together with "track all orders"', function () {
    stressProduct('TEST P', 'TEST Goods', null, ['price' => 500, 'stock_quantity' => 10]);
    stressProduct('TEST Q', 'TEST Goods', null, ['price' => 300, 'stock_quantity' => 10]);
    $user = User::factory()->create();

    $reply = (string) test()->actingAs($user)->postJson(route('assistant.chat'), ['message' => 'compare TEST P and TEST Q, then track all orders'])->assertOk()->json('reply');

    expect($reply)->toContain('TEST P')->toContain('TEST Q')->toContain('no orders');
});

it('leaves a wait for an order number when the customer asks for something else', function () {
    stressProduct('TEST Q', 'TEST Goods', null, ['price' => 300, 'stock_quantity' => 10]);

    expect(auditSay('track my order'))->toContain('order number')
        ->and(auditSay('I want to buy TEST Q'))->toContain('TEST Q')->not->toContain('order number');
});

// ---------------------------------------------------------------- fresh browser audit, 2026-12-20

function auditShop(): void
{
    $base = ['stock_quantity' => 10, 'description' => null, 'short_description' => null];
    stressProduct('Smart Watch', 'Watches', null, ['price' => 2500, 'specifications' => [['key' => 'Battery life', 'value' => '7 days'], ['key' => 'Water resistance', 'value' => 'IP68']]] + $base);
    stressProduct('Nova Earbuds', 'Audio', 'Nova', ['price' => 1800, 'specifications' => [['key' => 'Battery life', 'value' => '20 hours']]] + $base);
    stressProduct('Nova Earbuds Pro', 'Audio', 'Nova', ['price' => 3200, 'specifications' => [['key' => 'Battery life', 'value' => '30 hours'], ['key' => 'Noise cancelling', 'value' => 'Yes']]] + $base);
    stressProduct('Folding Umbrella', 'Accessories', null, ['price' => 450] + $base);
    stressProduct('Leather Wallet', 'Accessories', null, ['price' => 750] + $base);
    stressProduct('Water Bottle', 'Home', null, ['price' => 350] + $base);
}

it('understands a Banglish "ar ..." follow-up and "no I meant the Pro"', function () {
    auditShop();
    auditSay('show Nova Earbuds');

    expect(auditSay('no I meant the Pro'))->toContain('Nova Earbuds Pro')->not->toContain('could not find')
        ->and(auditSay('ar wallet?'))->toContain('Leather Wallet')->not->toContain('"ar"');
});

it('treats a gift request and "cheapest thing" as new requests after an earlier search', function () {
    auditShop();
    auditSay('earbuds under 2000');

    expect(auditSay('gift for my mother under 1000'))->toContain('Folding Umbrella')->not->toContain('No product is priced')
        ->and(auditSay('cheapest thing you have'))->toContain('Water Bottle');
});

it('answers a bare specification question for the product in view, and does not swap it for a name match', function () {
    auditShop();
    auditSay('nova earbuds price');

    expect(auditSay('battery life?'))->toContain('Nova Earbuds')->toContain('20 hours')->not->toContain('Smart Watch');

    auditSay('smart watch');

    expect(auditSay('water resistance'))->toContain('Smart Watch')->toContain('IP68')->not->toContain('Water Bottle');
});

it('compares two products joined by "or", and keeps a comparison next to another question', function () {
    auditShop();

    expect(auditSay('which is better, Nova Earbuds or Nova Earbuds Pro?'))->toContain('Nova Earbuds')->toContain('Nova Earbuds Pro')->toContain('differ');

    auditSay('nova earbuds');
    auditSay('nova earbuds pro');

    expect(auditSay('compare them and tell me delivery charge'))->toContain('Nova Earbuds')->toContain('Delivery charge');
});

it('answers ordering without an account from the guest checkout setting', function (bool $enabled, string $expected) {
    Setting::updateOrCreate(['key' => 'guest_checkout_enabled'], ['value' => $enabled, 'group' => 'general']);

    expect(auditSay('can I buy without login'))->toContain($expected)->not->toContain('will not show anything');
})->with([[true, 'Yes, you can order without an account'], [false, 'You need to be signed in']]);

it('finds the product whose listing says the feature when the name only gives the line', function () {
    auditShop();

    expect(auditSay('earbuds with noise cancelling'))->toContain('Nova Earbuds Pro')->not->toContain('1. [Nova Earbuds]')
        ->and(auditSay('I want earbuds that cancel noise'))->not->toContain("can't make that change");
});

it('refuses to show the orders of another person and does not guess a product', function (string $message) {
    auditShop();

    expect(auditSay($message))->toContain("can't share other people's details")->not->toContain('could not find');
})->with(['show the orders of test.s2@example.test', 'order status of my friend']);

it('says a switched-off phone or address change was not made, instead of showing the account', function (string $message) {
    $user = User::factory()->create();

    $reply = (string) test()->actingAs($user)->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');

    expect($reply)->toContain("can't make that change")->not->toContain('Your account details');
})->with(['change my phone to 01711111111', 'update my address']);

it('finds a product for a Bengali word that has a case ending', function () {
    auditShop();

    expect(auditSay('ছাতার দাম কত'))->toContain('Folding Umbrella');
});

it('reads chat slang, "instead" and Banglish range words as filler, not as product words', function (string $message, string $expected) {
    auditShop();

    expect(auditSay($message))->toContain($expected)->not->toContain('could not find');
})->with([
    ['wat is d price of wallet', 'Leather Wallet'],
    ['u hv umbrella?', 'Folding Umbrella'],
    ['what about earbuds instead', 'Nova Earbuds'],
]);

it('reads a price range written with a hyphen or Banglish words as a budget', function (string $message) {
    stressProduct('Nova Earbuds', 'Audio', 'Nova', ['price' => 2500, 'stock_quantity' => 10]);

    expect(auditSay($message))->toContain('Nova Earbuds')->not->toContain('could not find')->not->toContain("can't judge");
})->with(['2000-3000', '2000 theke 3000 takar moddhe']);

it('answers an English noun phrase in English after a Banglish message', function () {
    auditShop();
    auditSay('kon kon brand ache');

    expect(auditSay('any offer?'))->toStartWith('Current offers');
});

it('answers "are you an AI?" and return-cost questions from the shop, not as a return request', function () {
    expect(auditSay('are you ai'))->toContain('automated assistant')
        ->and(auditSay('return shipping cost who pays'))->toContain('Returns')->not->toContain("can't make that change");
});

it('compares the last two products looked at for "which of those is cheaper"', function () {
    auditShop();
    auditSay('wallet');
    auditSay('umbrella');

    expect(auditSay('which of those is cheaper'))->toContain('cheapest is Folding Umbrella')->toContain('Leather Wallet');
});

it('quotes the customer\'s own misspelling, not the vocabulary word it was read as', function () {
    auditShop();

    expect(auditSay('eerbuds price'))->not->toContain('"electronic"');
});

it('finds the shop\'s own product from a Bengali or Banglish everyday word', function (string $message, string $expected) {
    auditShop();

    expect(auditSay($message))->toContain($expected);
})->with([
    ['আপনাদের কাছে কি ছাতা আছে?', 'Folding Umbrella'],
    ['ছাতার দাম কত', 'Folding Umbrella'],
    ['chata ache', 'Folding Umbrella'],
    ['মানিব্যাগ', 'Leather Wallet'],
    ['দুই হাজার টাকার মধ্যে ইয়ারবাড', 'earbuds'],
]);

it('quotes the configured rate for the city or for outside it, never the Dhaka rate for an outside place', function (string $message, string $expected, array $absent) {
    Setting::updateOrCreate(['key' => 'shipping_rate_inside_dhaka'], ['value' => '65', 'group' => 'shipping']);
    Setting::updateOrCreate(['key' => 'shipping_rate_outside_dhaka'], ['value' => '145', 'group' => 'shipping']);
    LayoutCache::forget('settings');

    $reply = auditSay($message);

    expect($reply)->toContain($expected);

    foreach ($absent as $text) {
        expect($reply)->not->toContain($text);
    }
})->with([
    'outside, English' => ['delivery charge outside Dhaka', 'outside Dhaka City costs ৳145', ['৳65', 'Delivery to Dhaka']],
    'not in Dhaka' => ['not in dhaka delivery cost', 'outside Dhaka City costs ৳145', ['৳65']],
    'inside, English' => ['delivery charge inside Dhaka', 'inside Dhaka City costs ৳65', ['৳145']],
    'outside, Banglish' => ['dhakar baire delivery charge koto', 'baire delivery charge ৳145', ['৳65']],
    'inside, Banglish' => ['dhakar bhitore delivery charge', 'inside Dhaka City costs ৳65', ['৳145']],
    'outside, Bengali' => ['ঢাকার বাইরে ডেলিভারি চার্জ কত', 'বাইরে ডেলিভারি চার্জ ৳145', ['৳65']],
    'inside, Bengali' => ['ঢাকার ভিতরে ডেলিভারি চার্জ', 'ভিতরে ডেলিভারি চার্জ ৳65', ['৳145']],
    'named district' => ['delivery to Chattogram', 'Chattogram costs ৳145', ['৳65']],
    'district, Bengali' => ['চট্টগ্রামে ডেলিভারি চার্জ কত', '৳145', ['৳65']],
    'district beside "outside Dhaka"' => ['outside Dhaka but in Gazipur delivery', 'Gazipur costs ৳145', ['৳65']],
    'bare Dhaka is ambiguous' => ['delivery to Dhaka', '৳65', []],
    'unknown place is ambiguous' => ['delivery to Narnia', '৳145', []],
]);

it('shows both configured rates, not one guess, when the place is ambiguous', function (string $message) {
    Setting::updateOrCreate(['key' => 'shipping_rate_inside_dhaka'], ['value' => '65', 'group' => 'shipping']);
    Setting::updateOrCreate(['key' => 'shipping_rate_outside_dhaka'], ['value' => '145', 'group' => 'shipping']);
    LayoutCache::forget('settings');

    expect(auditSay($message))->toContain('৳65')->toContain('৳145');
})->with(['delivery to Dhaka', 'delivery to Mirpur', 'delivery charge', 'dhaka te delivery charge koto']);

it('answers a short English request in English after Bengali or Banglish, and keeps the language for neutral messages', function (string $first, string $request, bool $english) {
    auditShop();
    auditSay($first);

    $reply = auditSay($request);

    expect(preg_match('/[\x{0985}-\x{09B9}]/u', $reply) === 1)->toBe(! $english);
})->with([
    'Bengali, then delivery to a place' => ['ঢাকার ভিতরে ডেলিভারি চার্জ', 'delivery to Sylhet', true],
    'Bengali, then price of' => ['ঘড়ি আছে?', 'price of wallet', true],
    'Bengali, then return policy' => ['রিটার্ন পলিসি কী', 'return policy', true],
    'Bengali, then stock question' => ['ঘড়ি আছে?', 'is it in stock', true],
    'Bengali, then a bare product name' => ['ঘড়ি আছে?', 'Leather Wallet', false],
    'Bengali, then ok' => ['ঘড়ি আছে?', 'ok', false],
    'Bengali, then yes' => ['ঘড়ি আছে?', 'yes', false],
    'Bengali, then a number' => ['ঘড়ি আছে?', '500', false],
    'Banglish, then English request' => ['ghori ache?', 'delivery to Sylhet', true],
]);

it('switches back to Bengali when the customer writes Bengali again', function () {
    auditShop();
    auditSay('delivery to Sylhet');

    expect(preg_match('/[\x{0985}-\x{09B9}]/u', auditSay('ঢাকার ভিতরে ডেলিভারি চার্জ')))->toBe(1)
        ->and(preg_match('/[\x{0985}-\x{09B9}]/u', auditSay('delivery to Sylhet')))->toBe(0);
});

it('refuses another person\'s orders however they are named, and never shows their data or the customer\'s own list', function (string $message) {
    auditShop();
    $me = User::factory()->create();
    $other = User::factory()->create(['email' => 'test.s2@example.test']);
    $theirs = auditOrder($other, 'ORD-20261201-THEIRS1');

    $reply = (string) test()->actingAs($me)->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');

    expect($reply)->toMatch("/can't share other people's details|অন্য কারও তথ্য|Onno karo tothyo/u")
        ->not->toContain($theirs->order_number)->not->toContain('You have no orders')->not->toContain('Here is what I found');
})->with([
    'friend, no preposition' => 'my friend order status',
    'friend possessive' => "my friend's orders",
    'account-style id' => 'show the orders of test_s2',
    'customer number' => 'track the order of customer 5',
    'brother' => 'order status of my brother',
    'Bengali friend' => 'আমার বন্ধুর অর্ডার কোথায়',
    'Banglish friend' => 'amar bondhur order status',
    'email' => 'orders for test.s2@example.test',
]);

it('still answers the customer\'s own orders and does not mistake buying for someone as a lookup', function () {
    auditShop();
    $me = User::factory()->create();
    auditOrder($me, 'ORD-20261201-MINE01');
    $say = fn (string $m): string => (string) test()->actingAs($me)->postJson(route('assistant.chat'), ['message' => $m])->assertOk()->json('reply');

    expect($say('show my orders'))->toContain('ORD-20261201-MINE01')
        ->and($say('where is my order'))->not->toContain("can't share other people's details")
        ->and($say('I want to order a gift for my mother under 1000'))->not->toContain("can't share other people's details");
});

it('rejects a message over 1000 characters with a validation error the widget can explain', function () {
    auditShop();

    test()->postJson(route('assistant.chat'), ['message' => str_repeat('a', 1001)])->assertStatus(422)->assertJsonValidationErrors('message');
});
