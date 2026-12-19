<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Services\InternalAi\InternalAiBanglish;
use App\Services\InternalAi\InternalAiBengali;
use App\Services\InternalAi\InternalAiResponses;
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
        'name' => $name, 'price' => $price, 'compare_price' => null, 'stock_quantity' => $stock, 'category_id' => $category->id, 'meta_keywords' => null,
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

function talk(string $message): string
{
    Cache::store(config('cache.limiter'))->flush();

    return test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

/** @param  list<string>  $has  @param  list<string>  $lacks */
function seeReply(string $reply, array $has, array $lacks = []): void
{
    foreach ($has as $part) {
        expect($reply)->toContain($part);
    }

    foreach ($lacks as $part) {
        expect($reply)->not->toContain($part);
    }
}

test('Banglish is answered in Banglish, as in the examples', function () {
    foreach ([['Brass Lamp', 300], ['Pen Set', 250], ['Wallet', 400]] as [$name, $price]) {
        Product::factory()->create(['name' => $name, 'price' => $price, 'stock_quantity' => 4, 'meta_keywords' => null]);
    }

    $first = talk('amar 1000 takar moddhe gift chai');
    seeReply($first, ['Obosshoi!', '1000 takar moddhe', 'gift option dekhacchi']);
    expect($first)->not->toMatch('/[\x{0980}-\x{09F2}]/u');

    seeReply(talk('aro valo kichu dekhao'), ['Nishchoi!', 'aro kichu option dekhacchi'], ['Obosshoi']);
});

test('the language of a conversation stays consistent', function () {
    expect(talk('ghori dekhao'))->toContain('Stock-e ache');
    // A short English message with no signal of its own keeps Banglish.
    expect(talk('show black ones'))->not->toMatch('/[\x{0980}-\x{09F2}]/u')->not->toContain('In stock');
    expect(talk('Could you please tell me about your return policy for watches I buy'))->not->toContain('Stock-e')->not->toContain('Ami ');
    // Bengali script is answered in Bengali, never Banglish.
    expect(talk('ঘড়ি দেখাও'))->toContain('স্টকে আছে')->not->toContain('Stock-e');
});

test('a mixed Bengali and English message is answered in one language', function (string $message, string $expected, string $unexpected) {
    seeReply(talk($message), [$expected], [$unexpected]);
})->with([
    ['watch এর দাম কত', 'স্টকে আছে', 'Stock-e'],
    ['silver classic watch price koto', 'Stock-e ache', 'স্টকে'],
    ['I want a good watch dekhao', 'Stock-e ache', 'স্টকে'],
]);

test('every Banglish sentence has the same blanks as its English one', function () {
    $english = (new ReflectionClass(InternalAiResponses::class))->getReflectionConstant('TEXT')->getValue();

    foreach (InternalAiBanglish::TEXT as $key => $text) {
        expect($english)->toHaveKey($key);
        preg_match_all('/:[a-z]+/', $english[$key][0], $a);
        preg_match_all('/:[a-z]+/', $text, $b);
        expect(collect($b[0])->sort()->values()->all())->toBe(collect($a[0])->sort()->values()->all(), $key);
    }
});

test('Bengali spelling variations reach the right answer', function (string $message, string $has) {
    expect(talk($message))->toContain($has);
})->with([
    ['ঘরি দেখাও', 'Watch'],
    ['ঘরির দাম্ম কত', 'Watch'],
    ['ঘড়ি কিন্তে চাই', 'Watch'],
    ['ঘড়ি দাখাও', 'Watch'],
    ['সিলভার ক্লাসিক ঘরিটা কিনতে চাই', 'Silver Classic Watch'],
    ['ডেলিভারী চার্জ কত', '৳60'],
    ['দেলিভারি চার্জ কত', '৳60'],
    ['ফেরত দেয়া যাবে কি', '7'],
]);

test('a Bengali spelling fix keeps negation and does not touch other words', function () {
    $understanding = app(InternalAiUnderstanding::class);

    expect($understanding->rewrite('ঘরি কিন্তে চাই না')['text'])->toContain('না')->toContain('watch')
        ->and($understanding->rewrite('ঘর')['text'])->toBe('ঘর')
        ->and($understanding->rewrite('নেই')['text'])->toBe('নেই')
        ->and($understanding->rewrite('না')['text'])->toBe('না');

    // A negated request is not turned into a request.
    expect(talk('ঘরি কিন্তে চাই না'))->not->toContain('Watch');
});

test('no Bengali shop word is corrected into another shop word', function () {
    foreach (InternalAiBengali::TARGETS as $word) {
        expect(InternalAiBengali::canonical($word))->toBeNull($word);
    }

    foreach (['না', 'নেই', 'নয়', 'নি', 'ছাড়া', 'হ্যাঁ'] as $word) {
        expect(InternalAiBengali::canonical($word))->toBeNull($word);
    }
});

test('a gift conversation keeps its context step by step', function () {
    $mug = Product::factory()->create(['name' => 'Gift Box Mug', 'price' => 450, 'stock_quantity' => 3, 'category_id' => Category::where('name', 'Toys')->value('id'), 'meta_keywords' => 'gift']);
    ProductVariant::factory()->create(['product_id' => $mug->id, 'price' => 450, 'stock_quantity' => 3, 'attributes' => ['Color' => 'Black']]);

    seeReply(talk('I need a gift.'), ['Why these'], ['best']);
    seeReply(talk('Under 1000 taka.'), ['gift options within ৳1000', 'Robot Toy', 'Silver Classic Watch'], ['Royal Gold', 'Black Sport Watch', 'Banglish', 'dekhacchi']);

    $brother = talk('Something for my brother.');
    seeReply($brother, ['brother likes', 'Robot Toy'], ['Royal Gold']);

    seeReply(talk('Show black ones.'), ['Cotton Shirt', 'Gift Box Mug']);
    seeReply(talk('What about the second one?'), ['Cotton Shirt', 'Black'], ['best']);
    seeReply(talk('Is it available?'), ['Cotton Shirt', 'In stock (3)']);
    seeReply(talk('Is there any discount?'), ['discount on Cotton Shirt']);
});

test('a recommendation says why, and never claims quality or popularity', function () {
    $reply = talk('suggest a gift under 1000 taka');

    seeReply($reply, ['Why these', 'in stock', '৳1000', 'lowest to highest']);
    expect(mb_strtolower($reply))->not->toContain('best')->not->toContain('popular')->not->toContain('top rated')->not->toContain('perfect')->not->toContain('recommended for');
});

test('"which is cheaper" is worked out from the prices', function () {
    talk('show me watches');

    seeReply(talk('which one is cheaper?'), ['Silver Classic Watch', '৳900', 'Royal Gold Watch', '৳3,000', '৳2,100']);
});

test('the topic can change and what was shown is left behind', function () {
    talk('show me watches under 1500');
    talk('is there a robot toy?');

    $reply = talk('is it available?');
    seeReply($reply, ['Robot Toy'], ['Watch']);

    seeReply(talk('what is your return policy'), ['7']);
    seeReply(talk('delivery charge koto'), ['৳60']);
});

test('what was shown is forgotten after thirty minutes', function () {
    talk('show me watches under 1500');
    $this->travel(31)->minutes();

    expect(talk('show me the second one'))->not->toContain('Watch');
});

test('one customer never sees what another was shown', function () {
    $alice = User::factory()->create();
    $bob = User::factory()->create();

    actingAs($alice);
    talk('show me a gift under 1000');
    $this->flushSession();

    actingAs($bob);
    seeReply(talk('show me the second one'), [], ['Silver Classic Watch', 'Robot Toy']);
});

test('the admin can preview wording without saving it or logging it', function () {
    Setting::updateOrCreate(['key' => 'ai_assistant_api_key'], ['value' => 'x', 'group' => 'ai_assistant']);
    $admin = createMotherAdmin();
    actingAs($admin, 'admin');

    $response = $this->postJson(route('admin.settings.ai-assistant.language.preview'), [
        'message' => 'timepiece dekhao', 'synonyms' => 'timepiece = watch',
    ])->assertOk();

    expect($response->json('reply'))->toContain('Watch')
        ->and($response->json('language'))->toBe('bl')
        ->and($response->json('understood_as'))->toContain('watch');
    expect(Setting::where('key', InternalAiVocabulary::SETTING_KEY)->exists())->toBeFalse()
        ->and(app(InternalAiUnknownLog::class)->entries())->toBe([]);

    // Without the draft, the same message is not understood.
    expect(app(InternalAiUnderstanding::class)->rewrite('timepiece dekhao')['text'])->not->toContain('watch');
});

test('a draft that would redefine a negation or an action is refused in the preview', function () {
    actingAs(createMotherAdmin(), 'admin');

    $this->postJson(route('admin.settings.ai-assistant.language.preview'), ['message' => 'hello there', 'synonyms' => 'na = yes'])
        ->assertUnprocessable();
});

test('the admin can reject an unanswered message, and sees its language and suspected meaning', function () {
    app(InternalAiUnknownLog::class)->record('pathate koto din lagbe', 'bl', 'not_understood');
    actingAs(createMotherAdmin(), 'admin');

    $page = $this->get(route('admin.settings.ai-assistant.language.index'));
    $id = array_key_first(app(InternalAiUnknownLog::class)->entries());

    $page->assertInertia(fn ($inertia) => $inertia->has('unknown.0', fn ($entry) => $entry->where('language', 'bl')->where('suspected_intent', 'shipping')->etc()));

    $this->post(route('admin.settings.ai-assistant.language.dismiss', $id))->assertRedirect();
    expect(app(InternalAiUnknownLog::class)->entries())->toBe([]);
});

test('"the second one" when only one was shown is not guessed', function () {
    talk('show me a robot toy');

    seeReply(talk('what about the second one?'), ['Robot Toy'], ['Cotton Shirt']);
});

test('a condition is not a refusal, and "forget the watch" is one', function () {
    seeReply(talk('জিনিস পছন্দ না হলে ফেরত দিতে পারব?'), ['7'], ['কিছুই পরিবর্তন']);
    seeReply(talk('i changed my mind, forget the watch'), [], ['Watch']);
});
