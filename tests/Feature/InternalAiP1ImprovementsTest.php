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
 * The five P1 findings of the Internal AI current-state assessment:
 * product warranty routing, plurals, weak typo matches, size filtering and
 * follow-ups that stay with the product in view. Every message goes through
 * the real chat endpoint; a test with several messages shares one session.
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Cache::flush();
});

function p1Say(string $message): string
{
    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

/** @return array<string, Product> */
function p1Catalogue(): array
{
    $p = [];
    $p['widget'] = stressProduct('Quantum Widget', 'Gadgets', 'Airly', ['description' => '<p>Fresh upload with 2 year warranty.</p>', 'price' => 999]);
    $p['plain'] = stressProduct('Plain Gadget', 'Gadgets', 'Airly', ['description' => '<p>A simple gadget for the desk.</p>', 'price' => 500]);
    $p['lamp'] = stressProduct('Lumina Study Lamp', 'Home Lighting', 'Brightly', ['description' => '<p>Eye-care desk lamp.</p>']);
    $p['lampmini'] = stressProduct('Lumina Study Lamp Mini', 'Home Lighting', 'Brightly', ['description' => '<p>Compact desk lamp.</p>', 'price' => 600]);
    $p['watch'] = stressProduct('Smart Watch', 'Wearables', 'Tickly', ['description' => '<p>A watch.</p>']);
    $p['umbrella'] = stressProduct('Sunshield Patio Umbrella', 'Outdoor Living', 'Nomadix', ['description' => '<p>UV-protective canopy.</p>']);
    $p['riser'] = stressProduct('Ergolift Laptop Riser', 'Office Accessories', 'Deskly', ['description' => '<p>Height adjustable stand.</p>']);
    $p['earbuds'] = stressProduct('Nova Earbuds', 'Audio', 'Sonic', [
        'description' => '<p>Wireless earbuds.</p>', 'price' => 1800,
        'specifications' => [['key' => 'Battery life', 'value' => '20 hours']],
    ]);
    $p['pro'] = stressProduct('Nova Earbuds Pro', 'Audio', 'Sonic', [
        'description' => '<p>Wireless earbuds with noise cancelling.</p>', 'price' => 3200,
        'specifications' => [['key' => 'Battery life', 'value' => '30 hours'], ['key' => 'Noise cancelling', 'value' => 'Yes']],
    ]);
    $p['mitt'] = stressProduct('Kiln Mitt Pro', 'Kitchen Helpers', 'Hearthware', ['description' => '<p>Oven mitt.</p>']);
    $p['hammock'] = stressProduct('Drift Hammock Duo', 'Outdoor Living', 'Nomadix', ['description' => '<p>Quick-dry hammock for two.</p>']);
    $p['tee'] = stressProduct('Urban Cotton T-Shirt', 'Clothing', 'Urbanic', ['description' => '<p>Soft cotton t-shirt.</p>', 'price' => 600]);

    foreach ([['M', 'Red', 5], ['L', 'Red', 4], ['M', 'Blue', 3], ['L', 'Blue', 2]] as [$size, $colour, $stock]) {
        ProductVariant::factory()->create(['product_id' => $p['tee']->id, 'price' => 600, 'stock_quantity' => $stock, 'attributes' => ['Size' => $size, 'Colour' => $colour]]);
    }

    $p['shoes'] = stressProduct('Trail Running Shoes', 'Footwear', 'Stridex', ['description' => '<p>Light running shoes.</p>', 'price' => 2400]);

    foreach ([['41', 3], ['42', 6]] as [$size, $stock]) {
        ProductVariant::factory()->create(['product_id' => $p['shoes']->id, 'price' => 2400, 'stock_quantity' => $stock, 'attributes' => ['Size' => $size]]);
    }

    return $p;
}

// ── P1-1: a product's warranty question reaches the product ─────────────────

it('answers a product warranty question from the listing instead of the shop information', function (string $message) {
    p1Catalogue();

    expect(p1Say($message))->toContain('Quantum Widget')->toContain('2 year warranty')->not->toContain('Contact page');
})->with([
    'English' => 'does the quantum widget have warranty',
    'Banglish' => 'quantum widget er warranty ache?',
    'Bengali word' => 'quantum widget এর ওয়ারেন্টি আছে?',
]);

it('answers a warranty question about the product in view', function () {
    p1Catalogue();
    p1Say('quantum widget');

    expect(p1Say('does it have warranty?'))->toContain('2 year warranty');
});

it('says the listing does not state a warranty when it does not', function () {
    p1Catalogue();

    expect(p1Say('does the plain gadget have warranty'))->toContain('Plain Gadget')->not->toContain('2 year');
});

it('still answers a shop-level warranty question from the shop information', function (string $message) {
    p1Catalogue();

    expect(p1Say($message))->not->toContain('Quantum Widget')->not->toContain('Plain Gadget');
})->with(['do you give warranty on products', 'what is your warranty policy', 'where is your shop', 'আপনাদের দোকানের ঠিকানা কী']);

it('does not let a viewed product swallow a shop-level store question', function () {
    p1Catalogue();
    p1Say('quantum widget');

    expect(p1Say('where is your shop'))->not->toContain('Quantum Widget');
});

// ── P1-2: plurals ───────────────────────────────────────────────────────────

it('finds products from a plural word', function (string $message) {
    p1Catalogue();

    expect(p1Say($message))->toContain('Lumina Study Lamp')->not->toContain('night light');
})->with(['lamps', 'show me lamps', 'lamps price', 'do you have lamps']);

it('still finds a product from its singular word', function () {
    p1Catalogue();

    expect(p1Say('lamp'))->toContain('Lumina Study Lamp');
});

it('finds a product named with a singular word from the plural of another word', function () {
    p1Catalogue();

    expect(p1Say('watches'))->toContain('Smart Watch');
});

// ── P1-3: a weak typo match is never presented as a result ──────────────────

it('corrects a misspelt product name to that product', function (string $message) {
    p1Catalogue();

    expect(p1Say($message))->toContain('Sunshield Patio Umbrella')->not->toContain('Laptop Riser');
})->with(['umbrela', 'umbrela price', 'umbrella']);

it('does not present an unrelated product as the result of a misspelt word nothing is sold for', function () {
    p1Catalogue();
    Product::query()->where('name', 'Sunshield Patio Umbrella')->delete();
    Cache::flush();

    $reply = p1Say('umbrela');

    expect($reply)->not->toContain('Here is what I found');
});

it('does not invent a result for nonsense', function () {
    p1Catalogue();

    expect(p1Say('qwertyu'))->not->toContain('Laptop Riser')->not->toContain('Lumina');
});

// ── P1-4: size and colour narrow the variants ───────────────────────────────

it('shows only the asked size and colour with that variant\'s own stock', function (string $message) {
    p1Catalogue();
    p1Say('urban t-shirt');

    $reply = p1Say($message);

    expect($reply)->toContain('Size: L, Colour: Blue')->toContain('Available')
        ->not->toContain('Size: M')->not->toContain('Colour: Red');
})->with(['Blue L price', 'blue one in L', 'size L blue', 'L blue']);

it('narrows by size alone, across colours', function () {
    p1Catalogue();
    p1Say('urban t-shirt');

    expect(p1Say('size L'))->toContain('Size: L, Colour: Red')->toContain('Size: L, Colour: Blue')
        ->not->toContain('Size: M')->not->toContain('These products mention');
});

it('narrows when the product is named in the same message', function () {
    p1Catalogue();

    expect(p1Say('blue t-shirt in L'))->toContain('Size: L, Colour: Blue')->not->toContain('Size: M')->not->toContain('Colour: Red');
});

it('narrows a Banglish message and a Bengali colour', function (string $message) {
    p1Catalogue();

    expect(p1Say($message))->toContain('Size: L, Colour: Red')->not->toContain('Size: M')->not->toContain('Colour: Blue');
})->with(['urban t-shirt L red ache?', 'urban t-shirt লাল L']);

it('says clearly when the size does not exist', function () {
    p1Catalogue();
    $reply = p1Say('urban t-shirt in XL');

    expect($reply)->toContain('XL is not available')->toContain('Size: M')->toContain('Size: L');
});

it('says clearly when a size typed before the product does not exist', function () {
    p1Catalogue();

    expect(p1Say('xl tshirt'))->toContain('XL is not available')->toContain('Size: M');
});

it('says clearly when the colour and size combination does not exist', function () {
    p1Catalogue();
    $reply = p1Say('green urban t-shirt in L');

    expect($reply)->toContain('green is not available')->toContain('Size: L, Colour: Blue');
});

it('filters numeric sizes', function () {
    p1Catalogue();

    expect(p1Say('trail running shoes size 42'))->toContain('Size: 42')->not->toContain('Size: 41')
        ->and(p1Say('trail running shoes size 44'))->toContain('44')->toContain('not');
});

it('does not read an ordinary single letter as a size', function () {
    p1Catalogue();

    expect(p1Say('i m looking for the urban t-shirt'))->toContain('Urban Cotton T-Shirt')->not->toContain('showing M')->not->toContain('is not available');
});

it('leaves the order flow\'s own variant choice alone', function () {
    p1Catalogue();
    $user = User::factory()->create();
    $this->actingAs($user);
    Setting::updateOrCreate(['key' => 'internal_ai_actions'], ['value' => ['place_order'], 'group' => 'ai_assistant']);

    $reply = p1Say('I want to buy urban t-shirt');

    expect($reply)->toContain('Urban Cotton T-Shirt');
});

it('narrows variants for a signed-in customer as well', function () {
    p1Catalogue();
    $this->actingAs(User::factory()->create());
    p1Say('urban t-shirt');

    expect(p1Say('size L blue'))->toContain('Size: L, Colour: Blue')->not->toContain('Size: M');
});

// ── P1-5: follow-ups stay with the conversation ─────────────────────────────

it('resolves "and the pro?" to the sibling of the product in view', function (string $message) {
    p1Catalogue();
    p1Say('nova earbuds');

    expect(p1Say($message))->toContain('Nova Earbuds Pro')->not->toContain('Kiln Mitt Pro');
})->with(['and the pro?', 'the pro one', 'pro ta koto']);

it('resolves "the normal one" to the base product of the line in view', function (string $message) {
    p1Catalogue();
    p1Say('nova earbuds pro');

    $reply = p1Say($message);

    expect($reply)->toContain('Nova Earbuds')->toContain('1,800')->not->toContain('Nova Earbuds Pro');
})->with(['what about the normal one?', 'and the regular one', 'basic ta']);

it('lets an explicit product name override the one in view', function () {
    p1Catalogue();
    p1Say('nova earbuds');

    expect(p1Say('kiln mitt pro'))->toContain('Kiln Mitt Pro')->not->toContain('Nova');
});

it('compares the two products in view from the catalogue, without naming a winner', function (string $message) {
    p1Catalogue();
    p1Say('nova earbuds');
    p1Say('nova earbuds pro');

    $reply = p1Say($message);

    expect($reply)->toContain('Nova Earbuds Pro')->toContain('Nova Earbuds')
        ->toContain('1,800')->toContain('3,200')->toContain('20 hours')->toContain('30 hours')->toContain('Noise cancelling')
        ->not->toMatch('/\b(is|are) (the )?(better|best)\b|\bwinner\b|\bI recommend\b/i');
})->with(['which one is better?', 'what is the difference?', 'difference between them']);

it('compares the products of the list just shown', function () {
    p1Catalogue();
    p1Say('earbuds');

    expect(p1Say('which one is better'))->toContain('20 hours')->toContain('30 hours');
});

it('asks which products to compare instead of guessing when nothing is in view', function () {
    p1Catalogue();

    expect(p1Say('which one is better?'))->toContain('compare')->not->toContain('Nova')->not->toContain('Lumina');
});

it('asks instead of comparing products that are not related', function () {
    p1Catalogue();
    p1Say('hammock');
    p1Say('kiln mitt pro');
    p1Say('smart watch');

    $reply = p1Say('which one is better?');

    expect($reply)->not->toContain('Battery life');
});

it('answers comparison follow-ups in Bengali', function () {
    p1Catalogue();
    p1Say('nova earbuds');
    p1Say('nova earbuds pro');

    $reply = p1Say('কোনটা ভালো?');

    expect($reply)->toContain('Nova Earbuds Pro')->toContain('30 hours')->toMatch('/\p{Bengali}/u');
});

it('keeps context across a topic change and back', function () {
    p1Catalogue();
    p1Say('nova earbuds');
    p1Say('delivery charge');

    expect(p1Say('and the pro?'))->toContain('Nova Earbuds Pro');
});

it('keeps a size follow-up with the product when the colour is asked next', function () {
    p1Catalogue();
    p1Say('urban t-shirt');
    p1Say('size L');

    expect(p1Say('red one price?'))->toContain('Size: L, Colour: Red: ৳600')->not->toContain('Colour: Blue');
});
