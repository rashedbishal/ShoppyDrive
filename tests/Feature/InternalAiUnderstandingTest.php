<?php

declare(strict_types=1);

use App\Models\Brand;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Services\InternalAi\InternalAiLanguage;
use App\Services\InternalAi\InternalAiUnderstanding;
use App\Services\InternalAi\InternalAiUnknownLog;
use App\Services\InternalAi\InternalAiVocabulary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);

    $watches = Category::factory()->create(['name' => 'Watches']);
    $toys = Category::factory()->create(['name' => 'Toys']);
    $make = fn (string $name, int $price, Category $category, int $stock = 5) => Product::factory()->create([
        'name' => $name, 'price' => $price, 'stock_quantity' => $stock, 'category_id' => $category->id, 'meta_keywords' => null,
    ]);
    $make('Black Sport Watch', 1200, $watches);
    $make('Silver Classic Watch', 900, $watches);
    $make('Royal Gold Watch', 3000, $watches);
    $make('Robot Toy', 700, $toys);
    $shirt = $make('Cotton Shirt', 500, $toys, 0);

    foreach ([['L', 'Black', 3], ['L', 'Red', 0]] as [$size, $colour, $stock]) {
        ProductVariant::factory()->create(['product_id' => $shirt->id, 'price' => 500, 'stock_quantity' => $stock, 'attributes' => ['Size' => $size, 'Color' => $colour]]);
    }
});

afterEach(fn () => Http::assertNothingSent());

function chat(string $message): string
{
    Cache::store(config('cache.limiter'))->flush();

    return test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

/** @param  list<string>  $has  @param  list<string>  $lacks */
function expectReply(string $reply, array $has, array $lacks = []): void
{
    foreach ($has as $part) {
        expect($reply)->toContain($part);
    }

    foreach ($lacks as $part) {
        expect($reply)->not->toContain($part);
    }
}

test('informal, misspelt and mixed wording reaches the right products', function (string $message, array $has, array $lacks) {
    expectReply(chat($message), $has, $lacks);
})->with([
    ['show me a good wacth', ['Watch'], ['Robot Toy']],
    ['wristwatch ache?', ['Watch'], ['Robot Toy']],
    ['amar 1000 takar moddhe watch chai', ['Silver Classic Watch'], ['Royal Gold Watch', 'Black Sport Watch']],
    ['1000 tk er vitore valo watch dekhao', ['Silver Classic Watch'], ['Royal Gold Watch']],
    ['ভালো একটা ঘড়ি দেখাও', ['Watch'], ['Robot Toy']],
    ['I am looking for a cheap watch', ['Silver Classic Watch'], ['Robot Toy']],
    ['sosta ghori dekhan', ['Silver Classic Watch'], ['Robot Toy']],
    ['silvr classic watch er daam koto', ['৳900'], []],
    ['robot toy price plz', ['৳700'], []],
    ['dlvry charge koto', ['৳60', '৳120'], []],
    ['retrun polcy', ['7'], []],
    ['anything for a present under 1k', ['Robot Toy'], ['Royal Gold Watch']],
    ['toys under 800', ['Robot Toy'], ['Watch']],
]);

test('a follow-up refers to what was just shown', function () {
    expectReply(chat('I need a watch'), ['Black Sport Watch', 'budget']);
    expectReply(chat('under 1500 taka'), ['Black Sport Watch', 'Silver Classic Watch'], ['Royal Gold Watch', 'Robot Toy']);
    expectReply(chat('show me the black one'), ['Black Sport Watch', '৳1,200'], ['Silver']);
    expectReply(chat('is it available?'), ['Black Sport Watch', 'In stock (5)']);
});

test('“etar price koto” asks which when several were shown, then answers', function () {
    chat('show me watches');

    expectReply(chat('etar price koto?'), ['Konti bolchen', 'Black Sport Watch']);
    expectReply(chat('2'), ['৳']);
});

test('asking for something cheaper only lists cheaper things of the same kind', function () {
    expectReply(chat('royal gold watch price'), ['৳3,000']);
    chat('show me watches over 2000');

    expectReply(chat('anything cheaper'), ['cheaper'], ['Robot Toy']);
});

test('show more lists only what has not been shown, then says there is no more', function () {
    chat('show me watches under 1000');

    expectReply(chat('show more'), ['That is everything'], ['Robot Toy']);
});

test('a colour follow-up checks the real variant and its stock', function () {
    chat('cotton shirt');

    expectReply(chat('the red one'), ['Color: Red', 'Out of stock'], ['Color: Black']);
    chat('cotton shirt');
    expectReply(chat('the green one'), ['green'], ['In stock']);
});

test('old context is forgotten', function () {
    chat('silver classic watch price');
    $this->travel(31)->minutes();

    expectReply(chat('is it available?'), ['Which product'], ['Silver']);
});

test('one customer’s context never reaches another', function () {
    actingAs(User::factory()->create());
    chat('silver classic watch price');

    actingAs(User::factory()->create());
    expectReply(chat('is it available?'), [], ['Silver']);
});

test('two questions are both answered', function () {
    expectReply(chat('delivery charge koto and what payment methods do you have'), ['৳60', 'Cash on delivery']);
    expectReply(chat('Show me watches under 1500 and compare the best two.'), ['cannot judge which is best', 'Black Sport Watch', 'Silver Classic Watch'], ['Royal Gold']);
});

test('a question mixed with a change answers the question and changes nothing', function () {
    config(['internal_ai.actions' => ['cart_add']]);
    actingAs(User::factory()->create());

    expectReply(chat('what is the delivery charge and add robot toy to cart'), ['৳60', 'did not change anything']);
    expect(CartItem::count())->toBe(0);
});

test('a weak match is offered as a question, never as the answer', function () {
    // The words that matched nothing are named, so the products shown are not taken for the answer.
    expectReply(chat('gaming laptop robot stand'), ['could not find "gaming laptop stand"'], []);
});

test('a product that is not sold is not passed off as something else', function () {
    expectReply(chat('I want a laptop'), ['could not find "laptop"']);
});

test('a brand with a very short name is not read into ordinary words', function () {
    Product::where('name', 'Cotton Shirt')->first()->update(['brand_id' => Brand::factory()->create(['name' => 'a'])->id]);

    expectReply(chat('I want a laptop'), ['could not find "laptop"']);
});

test('off-topic questions are refused but gift shopping is not', function () {
    expectReply(chat('Who is the current president of the USA?'), ['I can only help']);
    expectReply(chat('I want a gift for my father'), [], ['I can only help']);
});

test('a complaint is answered with an apology and the team’s contact', function () {
    expectReply(chat('your service is very bad, worst experience'), ['Sorry', 'contact']);
});

test('misspelling a command never changes anything, even with actions on', function (string $message) {
    config(['internal_ai.actions' => ['cart_add', 'cart_remove', 'cancel_order', 'coupon', 'wishlist']]);
    actingAs(User::factory()->create());

    $reply = chat($message);
    chat('yes');

    expect(CartItem::count())->toBe(0)->and(session('internal_ai.pending'))->toBeNull()->and($reply)->not->toContain('Added');
})->with(['ad robot toy to crt', 'addd robot toy', 'plz ad robot toy', 'robot toy kart e dhukao', 'cancle my ordr', 'i dnt want to add robot toy to cart']);

test('the analysis describes a message', function () {
    $understanding = app(InternalAiUnderstanding::class);
    $analyse = fn (string $m) => $understanding->analyse((new InternalAiLanguage)->normalize($m));
    Brand::factory()->create(['name' => 'Acme']);

    $result = $analyse('show me 2 black acme watches under 5k, size XL, deliver to Sylhet?');
    expect($result['primary'])->toBe('shipping')
        ->and($result['act'])->toBe('question')
        ->and($result['entities'])->toMatchArray(['max_price' => 5000.0, 'colour' => 'black', 'size' => 'xl', 'category' => 'Watches', 'brand' => 'Acme', 'district' => 'Sylhet']);

    expect($analyse('delivery charge')['confidence'])->toBeGreaterThanOrEqual(InternalAiUnderstanding::HIGH)
        ->and($analyse('qwerty zzz')['confidence'])->toBeLessThan(InternalAiUnderstanding::MEDIUM)
        ->and($analyse('do not add it')['act'])->toBe('refusal')
        ->and($analyse('add robot toy to cart')['act'])->toBe('command')
        ->and($analyse('wacth')['corrected'])->toBe(['wacth' => 'watch']);
});

test('real words, codes and order numbers are not “corrected”', function (string $message) {
    expect(app(InternalAiUnderstanding::class)->rewrite($message)['corrected'])->toBe([]);
})->with(['which match is this', 'apply watsh10', 'track ord-20261201-wacth', 'mail wacth@example.com', 'i want some water']);

test('approved vocabulary helps understanding and cannot create actions', function () {
    Setting::updateOrCreate(['key' => InternalAiVocabulary::SETTING_KEY], ['group' => 'ai_assistant', 'value' => [
        'synonyms' => ['timepiece' => 'watch', 'bhorao' => 'add'],
        'corrections' => ['rbot' => 'robot'],
        'examples' => ['koy taka lagbe pathate' => 'shipping', 'jhuri te' => 'cart'],
        'replies' => ['greeting' => ['en' => 'Welcome to our shop!']],
    ]]);
    config(['internal_ai.actions' => ['cart_add']]);
    actingAs(User::factory()->create());

    expectReply(chat('hello'), ['Welcome to our shop!']);
    expectReply(chat('rbot toy price'), ['৳700']);
    expectReply(chat('koy taka lagbe pathate'), ['৳60']);
    expectReply(chat('show me a timepiece'), ['Watch']);
    chat('robot toy bhorao');
    chat('jhuri te robot toy');
    expect(CartItem::count())->toBe(0);
});

test('a message it cannot answer is logged without personal details', function () {
    chat('zzgloop blarf 01712345678 rahim@example.com');
    chat('zzgloop blarf 01712345678 rahim@example.com');
    chat('my password is hunter2 zzz');
    chat('hello');

    $entries = array_values(app(InternalAiUnknownLog::class)->entries());

    expect($entries)->toHaveCount(1)
        ->and($entries[0]['count'])->toBe(2)
        ->and($entries[0]['reason'])->toBe('not_understood')
        ->and(json_encode($entries))->not->toContain('01712345678')->not->toContain('rahim@')->not->toContain('hunter2')
        ->and(app(InternalAiUnknownLog::class)->sanitise('ORD-20261201-AAAA11 my name is Rahim Uddin 0171-234-5678'))->not->toContain('AAAA11')->not->toContain('Rahim')->not->toContain('234');
});

test('logged messages expire and are capped', function () {
    $log = app(InternalAiUnknownLog::class);

    foreach (range(1, 205) as $i) {
        $log->record('unknown words '.str_repeat('a', $i % 26).' '.chr(97 + intdiv($i, 26)), 'en', 'not_understood');
    }

    expect(count($log->entries()))->toBeLessThanOrEqual(200);
    $this->travel(31)->days();
    expect($log->entries())->toBe([]);
});

test('wording first tried as unseen messages', function (string $message, string $pattern) {
    $reply = chat($message);
    expect(preg_match('/'.str_replace('/', '\/', $pattern).'/iu', $reply))->toBe(1, "$message => ".preg_replace('/\]\(http[^)]*\)|\n/u', ' ', mb_substr($reply, 0, 160)));
})->with([
    ['hey there', 'Hi|আস'],
    ['good evening', 'Hi|আস'],
    ['assalamualaikum vai', 'Assalamu|Hi'],
    ['kemon achen', 'Assalamu|Hi'],
    ['got any watches?', 'Watch'],
    ['what watches do you carry', 'Watch'],
    ['watch collection dekhte chai', 'Watch'],
    ['ghori gulo dekhi', 'Watch'],
    ['হাতঘড়ি আছে কি', 'Watch'],
    ['how much for the silver watch', '900'],
    ['silver watch ta koto porbe', '900'],
    ['price of robot toy pls', '700'],
    ['robot toy er mullo', '700'],
    ['রোবট টয়ের দাম', '700'],
    ['is the gold watch still in stock', 'Gold.*(In stock|স্টকে)'],
    ['royal watch available ki', 'Royal'],
    ['something for my nephew under 800 taka', 'Robot Toy'],
    ['bacchar jonno khelna', 'Robot Toy'],
    ['need a present for my wife', 'Watch|Toy|Shirt'],
    ['budget 1000 er moddhe ki ki pabo', 'Silver|Robot|Shirt'],
    ['what can I get with 1k', 'Silver|Robot|Shirt'],
    ['১ হাজার টাকার ভিতরে ঘড়ি', 'Silver Classic'],
    ['most affordable watch?', 'Silver Classic'],
    ['cheapest toy', 'Cotton|Robot'],
    ['expensive watch dekhao', 'Royal Gold'],
    ['how much is shipping', '60'],
    ['do you deliver to Khulna', '120'],
    ['courier charge kemon', '60'],
    ['koto din e pabo', 'সময়|delivery|ডেলিভারি'],
    ['ঢাকার বাইরে পাঠাতে কত লাগে', '120'],
    ['can i pay with bkash', 'bKash|বিকাশ'],
    ['cash on delivery ache?', 'Cash on delivery'],
    ['advance dite hobe?', 'ক্যাশ|cash'],
    ['what if the product is broken', 'রিটার্ন|Return|return|Sorry|দুঃখিত'],
    ['money back policy', 'refund|return|রিটার্ন|policy|নীতি'],
    ['any sale going on', 'offer|অফার'],
    ['kono discount ache', 'অফার|offer'],
    ['where is my parcel', 'অর্ডার নম্বর|order number|log in'],
    ['amar parcel ekhono ashe nai', 'অর্ডার|parcel|team|টিম|order|Order'],
    ['order status jante chai', 'order number'],
    ['i need to speak to someone', 'wa.me|Contact|যোগাযোগ'],
    ['phone number den', 'যোগাযোগ|Contact'],
    ['apnader number ta den', 'যোগাযোগ|Contact'],
    ['what are your hours', 'team|information|তথ্য'],
    ['are these original products', 'information|তথ্য'],
    ['what do you sell', 'Watches|Toys|categor|ক্যাটাগরি'],
    ['ki ki paoa jay', 'Watches|Toys|ক্যাটাগরি'],
    ['tell me more about the robot toy', 'Robot Toy'],
    ['shirt er size ki ki ache', 'Cotton Shirt'],
    ['cotton shirt ki black e pawa jabe', 'Black|Cotton'],
    ['thik ache thanks', 'স্বাগতম|welcome|shagotom'],
    ['ok bye', 'welcome|Bye|স্বাগতম|বিদায়'],
    ['tell me a joke', 'only help|শুধু'],
    ['what is the weather in dhaka', 'only help|শুধু'],
    ['who won the match yesterday', 'only help|শুধু'],
    ['write me a love letter', 'only help|শুধু'],
    ['2+2 koto', 'only help|শুধু|বুঝতে|shudhu'],
    ['tumi ki manush', 'স্বয়ংক্রিয়|automated|যোগাযোগ'],
    ['are you a robot', 'automated|স্বয়ংক্রিয়'],
    ['what is your name', 'ShoppyDrive'],
]);
