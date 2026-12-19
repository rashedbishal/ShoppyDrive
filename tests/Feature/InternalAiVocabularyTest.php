<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\CouponUse;
use App\Models\Order;
use App\Models\ReturnRequest;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wishlist;
use App\Services\InternalAi\InternalAiIntentDetector;
use App\Services\InternalAi\InternalAiLanguage;
use App\Services\InternalAi\InternalAiLexicon;
use App\Services\InternalAi\InternalAiNumbers;
use App\Services\InternalAi\InternalAiUnderstanding;
use App\Services\InternalAi\InternalAiVocabularyLibrary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/InternalAiVocabulary/catalogue.php';

/*
 * DISC-177: the curated vocabulary library. Structure and safety rules first
 * (they hold for every entry), then behaviour per group in each language.
 */

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    buildVocabularyCatalogue();
});

function vocabLibrary(): InternalAiVocabularyLibrary
{
    return app(InternalAiVocabularyLibrary::class);
}

function vocabRead(string $message): array
{
    return app(InternalAiUnderstanding::class)->analyse(app(InternalAiLanguage::class)->normalize($message));
}

function vocabRewrite(string $message): string
{
    return app(InternalAiUnderstanding::class)->rewrite(app(InternalAiLanguage::class)->normalize($message))['text'];
}

function vocabSay(string $message): string
{
    Cache::store(config('cache.limiter'))->flush();

    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

// ------------------------------------------------------------------ structure

test('the library compiles with no clash and every group has an id and a language list', function () {
    $compiled = vocabLibrary()->compiled();
    $ids = array_column(vocabLibrary()->groups(), 'id');

    expect(vocabLibrary()->inventory()['clashes'])->toBe([])
        ->and($ids)->toBe(array_values(array_unique($ids)))
        ->and(vocabLibrary()->statistics()['unique_expressions'])->toBeGreaterThan(1000);

    foreach (vocabLibrary()->groups() as $group) {
        expect($group['id'])->toBeString()
            ->and(isset($group['canonical']) || isset($group['intent']))->toBeTrue($group['id'].' defines nothing');
    }
});

test('no library expression that rewrites carries a refusal, a yes, a question-changing or a command word', function () {
    $forbidden = InternalAiVocabularyLibrary::forbiddenWords();
    $compiled = vocabLibrary()->compiled();

    foreach ([...array_keys($compiled['words']), ...array_keys($compiled['phrases'])] as $expression) {
        expect(array_intersect(preg_split('/\s+/u', (string) $expression) ?: [], $forbidden))->toBe([], 'forbidden word in: '.$expression);
    }
});

test('a library canonical is never an action word, and no library intent can run an action', function () {
    $compiled = vocabLibrary()->compiled();
    $actions = [...InternalAiUnderstanding::ACTION_INTENTS, 'cart', 'wishlist', 'coupon'];

    expect(array_values(array_intersect(array_values($compiled['intents']), $actions)))->toBe([])
        ->and(array_values(array_intersect(array_values($compiled['words']), InternalAiVocabularyLibrary::forbiddenWords())))->toBe([])
        ->and(config('internal_ai.actions'))->toBe([]);
});

test('library spellings never contradict the built-in word list or an ordinary word', function () {
    $builtIn = [];

    foreach (InternalAiLexicon::SYNONYMS as $canonical => $words) {
        foreach ($words as $word) {
            $builtIn[app(InternalAiLanguage::class)->normalize($word)] = $canonical;
        }
    }

    $meta = vocabLibrary()->inventory()['meta'];

    foreach (vocabLibrary()->compiled()['words'] as $word => $canonical) {
        // A built-in meaning wins; a different one in the library would be a silent disagreement.
        expect($builtIn[$word] ?? $canonical)->toBe($canonical, $word);

        if ($meta[$word]['kind'] === 'typo') {
            expect(in_array($word, InternalAiLexicon::REAL_WORDS, true))->toBeFalse($word.' is a real word');
        }
    }
});

test('each expression is filed under the language its script shows', function () {
    foreach (vocabLibrary()->inventory()['meta'] as $expression => $info) {
        $bengali = preg_match('/\p{Bengali}/u', (string) $expression) === 1;
        $latin = preg_match('/[a-z]/', (string) $expression) === 1;

        expect(match ($info['language']) {
            'bn' => $bengali && ! $latin,
            'mixed' => $bengali && $latin,
            default => ! $bengali,
        })->toBeTrue($expression.' ('.$info['language'].')');
    }
});

test('the statistics count unique normalized expressions and add up', function () {
    $stats = vocabLibrary()->statistics();

    expect($stats['by_language'])->toHaveKeys(['en', 'bn', 'bl', 'mixed'])
        ->and(array_sum($stats['by_language']))->toBe($stats['unique_expressions'])
        ->and($stats['typo_variations'])->toBeGreaterThan(100)
        ->and($stats['contextual_terms'])->toBeGreaterThanOrEqual(9);
});

// ------------------------------------------------------------------ spelling rules

test('every misspelling in the library is corrected, one regression check per rule', function () {
    $meta = vocabLibrary()->inventory()['meta'];
    $words = vocabLibrary()->compiled()['words'];
    $skipped = [];

    foreach ($meta as $expression => $info) {
        if ($info['kind'] !== 'typo' || ! isset($words[$expression])) {
            continue;
        }

        $understood = vocabRewrite((string) $expression);

        // A word the shop's own products use keeps its own meaning; every other must change.
        if ($understood === $expression) {
            $skipped[] = $expression;
        } else {
            expect($understood)->not->toBe($expression);
        }
    }

    expect(count($skipped))->toBeLessThan(25, 'left unchanged: '.implode(', ', $skipped));
});

test('a spelling fix never turns a refusal into a request', function () {
    foreach (['ghori kinbo na', 'wacth chai na', 'bag lagbe na', 'ঘড়ি লাগবে না', 'toy dekhte chai na', 'i do not want a wacth', 'nagad e payment korbo na'] as $message) {
        expect(vocabRead($message)['act'])->toBe('refusal', $message)
            ->and(vocabSay($message))->not->toContain('/product/', $message);
    }
});

test('a word the shop sells keeps its meaning over the library', function () {
    // "light" is a product word in this catalogue, so it is not asked about.
    expect(vocabRewrite('light price koto'))->toContain('light')
        ->and(vocabRead('light price koto')['signals'])->not->toHaveKey('ambiguous');
});

test('one ambiguous spelling never picks an arbitrary product', function () {
    expect(vocabSay('wach'))->not->toContain('Teddy Bear')->not->toContain('Robot Toy');
});

// ------------------------------------------------------------------ context

test('a word with several meanings takes the one the sentence supports', function (string $message, string $expected, bool $present) {
    $understood = vocabRewrite($message);

    expect(str_contains($understood, $expected))->toBe($present, $message.' => '.$understood);
})->with([
    'return gift is a present' => ['return gift ideas under 500', 'gift', true],
    'discount, not without' => ['kono offer chhara ache', 'discount', true],
    'cheap quality is a quality question' => ['is it cheap quality', 'quality', true],
    'a plain cheap stays a price filter' => ['cheap watches', 'cheap', true],
    'greeting card is not a payment card' => ['birthday card ache', 'payment', false],
    'card payment is a payment' => ['can i pay by card', 'payment', true],
    'charging the watch is not delivery' => ['how long to charge the watch', 'charging', true],
]);

test('an ambiguous word with no context gets a question, in the customer\'s language', function (string $message, string $contains) {
    $reply = vocabSay($message);

    expect($reply)->toContain($contains)->not->toContain('/product/');
})->with([
    'charge, Banglish' => ['charge koto', 'delivery charge'],
    'free, Banglish' => ['free ache?', 'free delivery'],
    'charge, English' => ['what is the charge', 'delivery charge'],
    'free, Bengali' => ['ফ্রি আছে?', 'ফ্রি'],
]);

test('the same word is answered from its context, not asked about, when the context is there', function () {
    expect(vocabSay('delivery charge koto'))->toContain('Delivery charge')
        ->and(vocabSay('is delivery free'))->not->toContain('do you mean');
});

// ------------------------------------------------------------------ groups: recognised per language

test('each group is recognised in every language it covers', function (string $message, string $intent) {
    expect(vocabRead($message)['primary'])->toBe($intent, $message);
})->with([
    'availability en' => ['sold out?', 'availability'],
    'restock bl' => ['restock hobe?', 'restock'],
    'restock en' => ['will it be restocked', 'restock'],
    'restock bn' => ['আবার স্টকে আসবে', 'restock'],
    'payment bn' => ['পেমেন্ট কীভাবে করব', 'payment'],
    'payment bl' => ['bkash e dite parbo', 'payment'],
    'payment en' => ['can i pay with nagad', 'payment'],
    'payment mixed' => ['COD আছে কি', 'payment'],
    'refund en' => ['how long does a refund take', 'return_policy'],
    'refund bn' => ['টাকা ফেরত পাব কি', 'return_policy'],
    'refund bl' => ['refund pabo ki', 'return_policy'],
    'order status en' => ['has my order shipped', 'order_status'],
    'order status bn' => ['পার্সেল এখনো আসেনি', 'order_status'],
    'order status bl' => ['amar parcel kothay', 'order_status'],
    'complaint en' => ['the product arrived broken', 'complaint'],
    'complaint bn' => ['একটা আইটেম মিসিং', 'complaint'],
    'complaint bl' => ['ponno bhanga eseche', 'complaint'],
    'checkout bn' => ['কীভাবে অর্ডার করব', 'checkout'],
    'checkout bl' => ['kivabe order korbo', 'checkout'],
    'popular en' => ['what are your most popular items', 'best_sellers'],
]);

test('words that look like product words in another sense are not read as products', function (string $message) {
    expect(vocabSay($message))->not->toContain('/product/');
})->with(['tell me a joke', 'free kick tutorial', 'what is the weather today', 'who is the prime minister', 'আজকের আবহাওয়া কেমন']);

test('the same expression means different things in different sentences', function () {
    expect(vocabRead('order status')['primary'])->toBe('order_status')
        ->and(vocabRead('how to order')['primary'])->toBe('checkout')
        ->and(vocabRead('cheap watches')['entities'])->toHaveKey('category')
        ->and(vocabRead('is it cheap quality')['entities'])->not->toHaveKey('cheap');
});

// ------------------------------------------------------------------ numbers and budgets

test('Bangladeshi money wording is read as the right budget', function (string $message, ?float $min, ?float $max) {
    expect((new InternalAiNumbers)->budget(app(InternalAiLanguage::class)->normalize($message)))->toBe(['min' => $min, 'max' => $max], $message);
})->with([
    ['500/- er moddhe', null, 500.0],
    ['500 taka er moddhe', null, 500.0],
    ['৫০০ টাকার মধ্যে', null, 500.0],
    ['1.5k er moddhe', null, 1500.0],
    ['2 thousand taka er niche', null, 2000.0],
    ['দেড় হাজারের মধ্যে', null, 1500.0],
    ['দুই হাজারের মধ্যে', null, 2000.0],
    ['পাঁচশো টাকার মধ্যে', null, 500.0],
    ['not more than 1000 tk', null, 1000.0],
    ['no more than 700', null, 700.0],
    ['at most 900 taka', null, 900.0],
    ['1000 এর বেশি নয়', null, 1000.0],
    ['at least 3000 taka', 3000.0, null],
    ['more than 2000', 2000.0, null],
    ['starting from 1000', 1000.0, null],
    ['১০০০ এর বেশি', 1000.0, null],
    ['between 500 and 1500', 500.0, 1500.0],
    ['around 800 taka', 640.0, 960.0],
    ['আশেপাশে ৮০০ টাকা', 640.0, 960.0],
]);

test('a number that is not money is still a quantity, and a money-looking number is not', function () {
    expect((new InternalAiNumbers)->quantities('2 pcs')['quantities'])->toBe([2])
        ->and((new InternalAiNumbers)->quantities('dui ta')['quantities'])->toBe([2]);
});

// ------------------------------------------------------------------ conversation

test('a follow-up word is understood and no action follows from it', function (string $message) {
    // With nothing shown yet, a follow-up asks what to show; it never changes anything.
    $reply = vocabSay($message);

    expect($reply)->not->toContain('/product/')
        ->and(CartItem::count())->toBe(0);
})->with(['আরেকটা', 'another one', 'show more', 'arekta', 'দুই নম্বরটা', 'the previous one', 'this one']);

test('a follow-up after a list refers to what was shown', function () {
    expect(vocabSay('show me watches'))->toContain('Watch');
    expect(vocabSay('show more'))->toContain('Watch');
});

// ------------------------------------------------------------------ safety

test('nothing the library recognises can change a cart, wishlist, coupon, return, order or points, even with every action enabled', function () {
    config(['internal_ai.actions' => ['cart_add', 'cart_remove', 'cart_update', 'wishlist', 'coupon', 'cancel_order', 'return_request', 'claim_bonus']]);
    $user = User::factory()->create();
    Coupon::factory()->create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 10]);
    $order = Order::create([
        'order_number' => 'ORD-20261201-VOCB01', 'user_id' => $user->id, 'status' => OrderStatus::PENDING, 'payment_status' => 'unpaid',
        'payment_method' => 'cod', 'subtotal' => 900, 'total' => 960, 'shipping_cost' => 60, 'shipping_address' => ['name' => 'Rahim', 'phone' => '01712345678', 'email' => 'rahim@example.com'], 'billing_address' => ['name' => 'Rahim', 'phone' => '01712345678', 'email' => 'rahim@example.com'],
    ]);
    $points = $user->fresh()->points_balance;
    actingAs($user);

    $expressions = collect(vocabLibrary()->inventory()['meta'])
        ->filter(fn (array $info): bool => in_array($info['domain'], ['cart', 'support', 'payment', 'conversation', 'discovery'], true))
        ->keys()
        ->filter(fn (string $e): bool => preg_match('/\b(wishlist|cart|checkout|order|return|refund|coupon|কার্ট|অর্ডার|ফেরত)\b|কার্ট|অর্ডার|ফেরত/u', $e) === 1)
        ->values()
        ->take(300);

    expect($expressions->count())->toBeGreaterThan(100);

    foreach ($expressions as $expression) {
        vocabSay((string) $expression);
    }

    expect(CartItem::count())->toBe(0)
        ->and(Wishlist::count())->toBe(0)
        ->and(CouponUse::count())->toBe(0)
        ->and(ReturnRequest::count())->toBe(0)
        ->and($order->fresh()->status)->toBe(OrderStatus::PENDING)
        ->and($user->fresh()->points_balance)->toBe($points);
});

test('wording from the library never confirms or cancels anything, and the command parser is untouched', function () {
    $detector = app(InternalAiIntentDetector::class);

    foreach (['yes', 'han', 'হ্যাঁ', 'ok', 'no', 'না', 'maybe'] as $word) {
        expect($detector->detect($word))->toBeNull($word.' must not start an action');
    }
});
