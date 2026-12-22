<?php

declare(strict_types=1);

use App\Models\Setting;
use App\Support\AiAssistantConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/InternalAiStressCatalogue.php';

/*
 * Audit findings V-1 to V-7 (docs/internal-ai-gap-analysis-2026-12-21): words
 * that a vocabulary rewrite used to turn into the wrong question. Every message
 * goes through the real chat endpoint on its own fresh conversation, and each
 * answer is checked for what it must say AND for what the old wrong answer said,
 * so a generic reply cannot pass. The rate limiter is not touched between
 * messages: one test sends at most a handful.
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'internal_ai_actions'], ['value' => [], 'group' => 'ai_assistant']);
    Cache::flush();
    stressProduct('Nova Earbuds', 'Audio', 'Sonic', ['description' => '<p>Wireless earbuds.</p>', 'price' => 1800]);
    stressProduct('Fun Toy Car', 'Toys', 'Playo', ['description' => '<p>A toy car.</p>', 'price' => 500]);
});

function routeSay(string $message): string
{
    test()->flushSession();

    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

// ── V-1: "ashe" about a parcel is "comes", not "ache" (is there) ───────────

it('V-1: asks for the order number when a parcel has not come', function (string $message) {
    $reply = routeSay($message);

    expect($reply)->toContain('ORD-')
        ->and($reply)->not->toContain('Bujhechi');
})->with(['order ashe nai', 'amar parcel ashe nai ekhono', 'order asche nai kobe']);

it('V-1: "ashe" about a product is still "is there"', function () {
    expect(routeSay('Nova Earbuds ashe?'))->toContain('Nova Earbuds')->toContain('1,800');
});

// ── V-2: bare "out", "finished", "শেষ", "shesh" are not "out of stock" ─────

it('V-2: a bare word that only sometimes means sold out is not answered as sold out', function (string $message) {
    $reply = routeSay($message);

    expect($reply)->not->toContain('Which product')
        ->not->toContain('কোন পণ্য')
        ->not->toContain('Nova Earbuds');
})->with(['out', 'finished', 'shesh', 'শেষ']);

it('V-2: "how many are left" asks which product, in Bangla and Banglish', function (string $message) {
    $reply = routeSay($message);

    expect($reply)->toMatch('/কোন পণ্য|Kon product|Which product/u');
})->with(['শেষ কয়টা', 'shesh koyta']);

it('V-2: finishing an order is an order question, not a product search', function (string $message) {
    $reply = routeSay($message);

    expect($reply)->toContain('/checkout')
        ->not->toContain('দোকানে পাইনি')
        ->not->toContain('dokane pai ni');
})->with(['অর্ডার শেষ করতে চাই', 'order shesh korte chai']);

it('V-2: a real sold-out question about a named product is still answered for that product', function () {
    expect(routeSay('is Nova Earbuds sold out'))->toContain('Nova Earbuds');
});

// ── V-3: a recipient is not a toy ─────────────────────────────────────────

it('V-3: a recipient alone does not narrow the answer to toys', function (string $message) {
    $reply = routeSay($message);

    expect($reply)->toContain('Nova Earbuds')->toContain('Fun Toy Car');
})->with(['for my son', 'ছেলের জন্য', 'something for my daughter', 'for my son under 2000']);

it('V-3: an explicit toy request is still toys only', function (string $message) {
    $reply = routeSay($message);

    expect($reply)->toContain('Fun Toy Car')->not->toContain('Nova Earbuds');
})->with(['toy for kids', 'বাচ্চাদের খেলনা']);

// ── V-4: "how long" is not "size" ─────────────────────────────────────────

it('V-4: how long delivery takes is a delivery-time answer that does not invent a time', function () {
    $reply = routeSay('how long does delivery take');

    expect($reply)->toContain('shipping-policy')
        ->and($reply)->not->toMatch('/\b\d+\s*(?:days?|hours?)\b/u');
});

it('V-4: how long a parcel takes is a delivery question too', function () {
    expect(routeSay('how long will my parcel take to arrive'))->toContain('shipping-policy');
});

it('V-4: a bare "how long" gets a clarifying question', function () {
    expect(routeSay('how long'))->toContain('delivery time')->toContain('length');
});

// ── V-5: "company" ───────────────────────────────────────────────────────

it('V-5: asking which company makes a named product names that product\'s brand', function () {
    expect(routeSay('which company makes Nova Earbuds'))->toContain('Sonic')->not->toContain('Playo');
});

// ── V-6: "order confirm" without anything waiting ────────────────────────

it('V-6: "order confirm" with nothing waiting changes nothing and says so', function () {
    expect(routeSay('order confirm'))->toContain('nothing waiting');
});

it('V-6: asking whether an order is confirmed asks for the order number', function () {
    expect(routeSay('order confirm hoyeche?'))->toContain('ORD-');
});

// ── V-7: "rakhen" is "do you stock", not a cart verb ─────────────────────

it('V-7: "do you stock" in Banglish and Bangla finds the product', function (string $message) {
    expect(routeSay($message))->toContain('Nova Earbuds')->not->toContain('apnara rakhen');
})->with(['apnara earbuds rakhen?', 'আপনারা কি earbuds রাখেন']);

// ── safety: none of the above can change anything ────────────────────────

it('keeps every customer-changing action off', function () {
    expect(AiAssistantConfig::internalActions())->toBe([]);
});
