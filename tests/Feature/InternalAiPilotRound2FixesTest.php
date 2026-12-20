<?php

declare(strict_types=1);

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/InternalAiStressCatalogue.php';

/*
 * Staff pilot Round 2 (rows 50 and 54 to 58): the messages a tester typed against
 * the pilot catalogue, where every product name starts with "TEST". The catalogue
 * below mirrors that structure. Synthetic data: these tests prove the rules, not
 * how real customers write.
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Cache::flush();
});

function r2Say(string $message): string
{
    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

/** @return array<string, Product> */
function r2Catalogue(): array
{
    $p = [];
    $make = fn (string $name, int $price, int $stock, string $description, ?array $specs = null): Product => stressProduct($name, 'TEST Goods', null, [
        'description' => '<p>'.$description.'</p>', 'price' => $price, 'stock_quantity' => $stock, 'specifications' => $specs,
    ]);
    $p['p'] = $make('TEST P', 500, 10, 'Pilot test product - do not sell.');
    $p['q'] = $make('TEST Q', 300, 10, 'Pilot test product - do not sell.');
    $p['s'] = $make('TEST S', 500, 1, 'Pilot test product with only one in stock.');
    $p['w'] = $make('TEST W', 999, 10, 'Pilot test product. Comes with 2 year warranty.');
    $p['plain'] = $make('TEST Plain', 400, 10, 'A simple pilot test item for the desk.');
    $p['lamp'] = $make('TEST Lamp', 700, 10, 'Pilot test desk lamp.');
    $p['mini'] = $make('TEST Lamp Mini', 500, 10, 'Compact pilot test desk lamp.');
    $p['umbrella'] = $make('TEST Umbrella', 650, 10, 'Pilot test umbrella with UV-protective canopy.');
    $p['buds'] = $make('TEST Buds', 1800, 10, 'Pilot test wireless earbuds.', [['key' => 'Battery life', 'value' => '20 hours']]);
    $p['pro'] = $make('TEST Buds Pro', 3200, 10, 'Pilot test wireless earbuds with noise cancelling.', [['key' => 'Battery life', 'value' => '30 hours'], ['key' => 'Noise cancelling', 'value' => 'Yes']]);
    $p['r'] = $make('TEST R', 500, 20, 'Pilot test product with size options.');
    $p['tee'] = $make('TEST Tee', 600, 14, 'Pilot test cotton t-shirt.');

    foreach ([['M', 500], ['L', 600]] as [$size, $price]) {
        ProductVariant::factory()->create(['product_id' => $p['r']->id, 'price' => $price, 'stock_quantity' => 10, 'attributes' => ['Size' => $size]]);
    }

    foreach ([['M', 'Red', 600, 5], ['L', 'Red', 650, 4], ['M', 'Blue', 600, 3], ['L', 'Blue', 650, 2]] as [$size, $colour, $price, $stock]) {
        ProductVariant::factory()->create(['product_id' => $p['tee']->id, 'price' => $price, 'stock_quantity' => $stock, 'attributes' => ['Size' => $size, 'Color' => $colour]]);
    }

    return $p;
}

// ── Siblings: a shared "TEST" prefix is not a product line ──────────────────

it('compares the two products of a line after they were viewed, and no others', function (string $ask) {
    r2Catalogue();
    r2Say('TEST Buds');
    r2Say('TEST Buds Pro');

    $reply = r2Say($ask);

    expect($reply)->toContain('TEST Buds')->toContain('TEST Buds Pro')->toContain('20 hours')->toContain('30 hours')
        ->not->toContain('TEST Lamp')->not->toContain('TEST Umbrella')->not->toContain('TEST Plain')->not->toContain('TEST W');
})->with(['which one is better?', 'what is the difference?', 'কোনটা ভালো?']);

it('compares the base product and the Pro named in one message', function (string $ask) {
    r2Catalogue();

    $reply = r2Say($ask);

    expect($reply)->toContain('TEST Buds')->toContain('TEST Buds Pro')->toContain('30 hours')
        ->not->toContain('TEST Lamp')->not->toContain('TEST Umbrella')->not->toContain('TEST Plain')->not->toMatch('/\bTEST P\b/');
})->with([
    'the exact message from the pilot' => 'Compare the normal one and the Pro. Which is better?',
    'compare the regular one and the pro' => 'compare the regular one and the pro',
    'pro first' => 'compare the Pro and the normal one',
]);

it('never pairs unrelated TEST products as a line', function () {
    r2Catalogue();
    r2Say('TEST Umbrella');

    $reply = r2Say('what about the normal one?');

    expect($reply)->not->toMatch('/\bTEST P\b/')->not->toContain('TEST Q');
});

it('asks which two products when the two viewed last are unrelated', function () {
    r2Catalogue();
    r2Say('TEST Umbrella');
    r2Say('TEST Plain');

    $reply = r2Say('which one is better?');

    expect($reply)->toContain('Which two products')->not->toContain('This is how the listings differ');
});

it('still finds the Pro and then the base product from the follow-ups', function () {
    r2Catalogue();
    r2Say('TEST Buds');

    expect(r2Say('and the pro?'))->toContain('TEST Buds Pro');
    expect(r2Say('what about the normal one?'))->toContain('TEST Buds')->not->toContain('TEST Buds Pro')->not->toMatch('/\bTEST P\b/');
});

it('keeps the lamp and its mini together without pulling in other products', function () {
    r2Catalogue();
    r2Say('TEST Lamp');
    r2Say('TEST Lamp Mini');

    expect(r2Say('which one is better?'))->toContain('TEST Lamp Mini')->not->toContain('TEST Buds');
});

// ── Size and colour words in a search ───────────────────────────────────────

it('finds the red size L variant of a product asked for by what it is', function (string $message) {
    r2Catalogue();

    $reply = r2Say($message);

    expect($reply)->toContain('TEST Tee')->toContain('650')->toContain('Available')
        ->not->toContain('Blue')->not->toContain('could not find');
})->with([
    'the pilot message' => 'Show me the red T-shirt in size L.',
    'without the word size' => 'show me the red t-shirt in L',
    'with the word colour' => 'red colour t-shirt size L',
]);

it('says a colour and size the product does not come in are unavailable, and lists only what exists', function (string $message) {
    r2Catalogue();

    $reply = r2Say($message);

    expect($reply)->toContain('TEST Tee')->toContain('not available')->toContain('Red')->toContain('Blue')
        ->not->toContain('mention')->not->toContain('Green:')->not->toContain('XXL:');
})->with([
    'the pilot message' => 'Do you have the green T-shirt in XXL?',
    'size only' => 'do you have a t-shirt in XXL',
    'colour only' => 'show me the green t-shirt',
]);

it('still names the product when it is asked for by name with a missing option', function () {
    r2Catalogue();

    expect(r2Say('TEST Tee in green XXL'))->toContain('not available')->toContain('TEST Tee');
});

// ── One-letter distinguishing words ─────────────────────────────────────────

it('recognises a product by its full name when its last word is one letter', function (string $message, string $name) {
    r2Catalogue();
    foreach (['Vitamin C', 'Galaxy S', 'Model X'] as $other) {
        stressProduct($other, 'TEST Goods', null, ['price' => 250]);
    }
    Cache::flush();

    expect(r2Say($message))->toContain($name);
})->with([
    ['I am looking for TEST R', 'TEST R'],
    ['do you have TEST R', 'TEST R'],
    ['TEST R price', 'TEST R'],
    ['do you have vitamin c', 'Vitamin C'],
    ['galaxy s price', 'Galaxy S'],
    ['i want to see model x', 'Model X'],
]);

it('does not read a lone article as a product with a one-letter name', function () {
    r2Catalogue();
    stressProduct('Plan A', 'TEST Goods', null, ['price' => 250]);
    Cache::flush();

    expect(r2Say('do you have a lamp'))->not->toContain('Plan A');
});

// ── Store-level questions stay store-level ──────────────────────────────────

it('answers a store warranty policy question from the shop information even with a warranty product in view', function (string $message) {
    r2Catalogue();
    expect(r2Say('does TEST W have warranty'))->toContain('2 year warranty');

    expect(r2Say($message))->not->toContain('TEST W')->not->toContain('2 year warranty');
})->with([
    'the pilot message' => 'What is your store warranty policy?',
    'shop' => 'what is the shop warranty policy',
    'on products' => 'do you give warranty on products',
]);

it('still answers a warranty question about the product in view', function (string $message) {
    r2Catalogue();
    r2Say('TEST W');

    expect(r2Say($message))->toContain('2 year warranty');
})->with(['does it have warranty?', 'is there any warranty on this one']);

// ── Retest of rows 54 and 56 ────────────────────────────────────────────────

it('starts over for the other kinds of option when a message names one outright', function () {
    r2Catalogue();
    r2Say('TEST Tee');
    r2Say('blue TEST Tee in L');

    $reply = r2Say('size L');

    expect($reply)->toContain('TEST Tee')->toContain('Red')->toContain('Blue')->toContain('Available')->toContain('Available')
        ->not->toContain('Size: M');
});

it('starts over for the size when a message names a colour outright', function () {
    r2Catalogue();
    r2Say('TEST Tee');
    r2Say('size L');

    $reply = r2Say('colour blue');

    expect($reply)->toContain('Size: M, Color: Blue')->toContain('Size: L, Color: Blue')->not->toContain('Red');
});

it('keeps the size when only a colour is added afterwards', function () {
    r2Catalogue();
    r2Say('TEST Tee');
    r2Say('size L');

    $reply = r2Say('red');

    expect($reply)->toContain('Size: L, Color: Red')->toContain('Available')->not->toContain('Size: M')->not->toContain('Blue');
});

it('shows every variant when a product with options is looked for by name', function (string $message, array $expected) {
    r2Catalogue();

    $reply = r2Say($message);

    foreach ($expected as $text) {
        expect($reply)->toContain($text);
    }
})->with([
    'TEST Tee' => ['i m looking for TEST Tee', ['TEST Tee', 'Size: M, Color: Red', 'Size: L, Color: Blue', 'Available', 'Available']],
    'TEST Tee with am' => ['I am looking for TEST Tee', ['Size: M, Color: Red', 'Size: L, Color: Blue']],
    'TEST R' => ['I am looking for TEST R.', ['TEST R', 'Size: M', 'Size: L', '৳500', '৳600']],
    'TEST R again' => ['looking for TEST R', ['Size: M', 'Size: L']],
]);

it('does not read a lone M in a looking-for message as a size', function () {
    r2Catalogue();

    expect(r2Say('i m looking for TEST Tee'))->toContain('Size: L, Color: Red')->toContain('Size: M, Color: Blue');
});

it('keeps a budget request for a product with options as a short list', function () {
    r2Catalogue();

    $reply = r2Say('TEST Tee under 700');

    expect($reply)->toContain('TEST Tee')->not->toContain('Size: M, Color: Red');
});

it('keeps a looking-for message without a product name as a list of suggestions', function () {
    r2Catalogue();

    expect(r2Say('i am looking for a gift'))->not->toContain('Size: M, Color: Red');
});

// ── Exact stock quantities are never shown to customers ─────────────────────

function r2NoStockNumbers(string $reply): void
{
    expect($reply)
        ->not->toMatch('/(in stock|available|stock|স্টকে আছে|stock-e ache|স্টকে)[^\n]{0,10}\(\s*[0-9০-৯]+\s*\)/iu')
        ->not->toMatch('/\b\d+\s+(pieces?|units?|items?|left|in stock)\b/i')
        ->not->toMatch('/\bonly\s+\d+\s+(of|left)\b/i');
}

it('shows availability without the quantity for a single product', function (string $message) {
    r2Catalogue();

    $reply = r2Say($message);

    expect($reply)->toContain('TEST P')->toContain('Available')->not->toContain('(10)')->not->toMatch('/\b10\b/');
    r2NoStockNumbers($reply);
})->with(['TEST P price', 'is TEST P available', 'how many TEST P are left']);

it('shows availability without quantities for every variant, and says so when one is out of stock', function () {
    $p = r2Catalogue();
    $p['tee']->variants()->where('attributes->Color', 'Blue')->where('attributes->Size', 'L')->update(['stock_quantity' => 0]);
    Cache::flush();

    $reply = r2Say('TEST Tee');

    expect($reply)->toContain('Size: M, Color: Red: ৳600 · Available')->toContain('Size: L, Color: Blue: ৳650 · Out of stock')
        ->not->toContain('(5)')->not->toContain('(4)')->not->toContain('(3)');
    r2NoStockNumbers($reply);
});

it('keeps stock numbers out of a follow-up that narrows the variants', function () {
    r2Catalogue();
    r2Say('TEST Tee');

    $reply = r2Say('size L');

    expect($reply)->toContain('Available')->not->toContain('(4)');
    r2NoStockNumbers($reply);
});

it('compares availability in words, not counts', function () {
    $p = r2Catalogue();
    $p['pro']->update(['stock_quantity' => 0]);
    Cache::flush();

    $reply = r2Say('Compare the normal one and the Pro. Which is better?');

    expect($reply)->toContain('Available')->toContain('Out of stock');
    r2NoStockNumbers($reply);
});

it('hides the quantity in Bengali and Banglish replies too', function (string $message, string $word) {
    r2Catalogue();

    $reply = r2Say($message);

    expect($reply)->toContain('TEST P')->toContain($word)->not->toContain('(10)')->not->toContain('(১০)');
    r2NoStockNumbers($reply);
})->with([
    'Bengali' => ['TEST P এর দাম কত', 'স্টকে আছে'],
    'Banglish' => ['TEST P er dam koto', 'Stock-e ache'],
]);

it('does not tell a customer how many are in stock when a cart quantity is too high', function () {
    r2Catalogue();
    config(['internal_ai.actions' => ['cart_add', 'cart_remove', 'cart_update']]);
    $user = User::factory()->create();
    test()->actingAs($user);

    $reply = r2Say('add 11 TEST P to cart');

    expect($reply)->toContain("isn't enough stock of TEST P")->not->toMatch('/\b10\b/')->not->toMatch('/\bonly\s+\d+/i');
    r2NoStockNumbers($reply);
});

it('does not tell a guest how many are in stock when an order quantity is asked or too high', function () {
    r2Catalogue();
    Setting::updateOrCreate(['key' => 'internal_ai_actions'], ['value' => ['place_order'], 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'guest_checkout_enabled'], ['value' => true, 'group' => 'checkout']);

    $ask = r2Say('I want to buy TEST P');
    $tooMany = r2Say('50');

    expect($ask)->not->toMatch('/\b10\b/')->not->toContain('in stock');
    expect($tooMany)->not->toMatch('/\b10\b/')->not->toMatch('/\bonly\s+\d+/i');
    r2NoStockNumbers($ask);
    r2NoStockNumbers($tooMany);
});
