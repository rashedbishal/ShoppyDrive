<?php

declare(strict_types=1);

use App\Models\ProductVariant;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/InternalAiStressCatalogue.php';

/*
 * Workstream D: multi-turn conversations through the real chat endpoint, one session per test. Each turn is
 * checked for what it must carry over (the product line, the budget, the colour) and for what it must NOT
 * (another category, an invented warranty).
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Cache::flush();
    $mini = stressProduct('Bassline Mini Bluetooth Speaker', 'Speakers', 'Soundly', ['description' => '<p>Portable bluetooth speaker. Comes with a 6 month warranty.</p>', 'price' => 1200]);
    foreach ([['Black', 4], ['Red', 3]] as [$colour, $stock]) {
        ProductVariant::factory()->create(['product_id' => $mini->id, 'price' => 1200, 'stock_quantity' => $stock, 'attributes' => ['Color' => $colour]]);
    }
    stressProduct('Bassline Max Bluetooth Speaker', 'Speakers', 'Soundly', ['description' => '<p>Big party speaker with deep bass.</p>', 'price' => 4500]);
    stressProduct('Pocket Charger', 'Chargers', 'Voltix', ['description' => '<p>Compact charger.</p>', 'price' => 900]);
});

function chatTurn(string $message): string
{
    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

it('carries the speaker, the budget and the colour through a Bangla conversation and reads the warranty from the listing', function () {
    expect(chatTurn('একটা ব্লুটুথ স্পিকার দেখাও।'))->toContain('Bassline Max')->toContain('Bassline Mini')->not->toContain('Pocket Charger');

    $budget = chatTurn('২০০০ টাকার মধ্যে আছে?');
    expect($budget)->toContain('Bassline Mini')->not->toContain('Bassline Max')->not->toContain('Pocket Charger');

    $colour = chatTurn('কালো রঙেরটা?');
    expect($colour)->toContain('Bassline Mini')->toContain('Black')->not->toContain('Red');

    $warranty = chatTurn('এটার warranty আছে?');
    expect($warranty)->toContain('Bassline Mini')->toContain('6 month warranty');
});

it('carries the same conversation in English', function () {
    chatTurn('show me a bluetooth speaker');

    expect(chatTurn('under 2000?'))->toContain('Bassline Mini')->not->toContain('Bassline Max');
    expect(chatTurn('in black?'))->toContain('Black')->not->toContain('Red');
    expect(chatTurn('does it have warranty?'))->toContain('6 month warranty');
});

it('never invents a warranty for a listing that does not mention one', function () {
    chatTurn('Bassline Max Bluetooth Speaker');
    $reply = chatTurn('does it have warranty?');

    expect($reply)->not->toMatch('/\b\d+\s*(?:year|month|day)s?\b/iu')
        ->and($reply)->toContain('Bassline Max');
});

it('a new topic does not carry the old product line', function () {
    chatTurn('bluetooth speaker dekhao');
    chatTurn('under 2000 taka');

    $charger = chatTurn('ar charger ache?');
    expect($charger)->toContain('Pocket Charger')->not->toContain('Bassline');

    $price = chatTurn('daam koto?');
    expect($price)->toContain('Pocket Charger')->toContain('900')->not->toContain('Bassline');
});

it('a shop question after products is answered as a shop question', function () {
    chatTurn('show me a bluetooth speaker');
    $reply = chatTurn('what is the delivery charge');

    expect($reply)->toContain('Inside Dhaka')->not->toContain('Bassline');
});

it('reads a sibling named by one word of its product line ("the max one")', function () {
    chatTurn('Bassline Mini Bluetooth Speaker');

    expect(chatTurn('how much is that'))->toContain('1,200')
        ->and(chatTurn('what about the max one'))->toContain('Bassline Max')->toContain('4,500');
});

it('compares the prices of what was just shown instead of judging taste', function () {
    chatTurn('show me a bluetooth speaker');

    $reply = chatTurn('which one is cheaper');
    expect($reply)->toContain('Bassline Mini')->toContain('cheapest')->toContain('3,300');
});

it('a bare "max" next to a number is still a budget, not a product', function () {
    $reply = chatTurn('speakers max 2000');

    expect($reply)->toContain('Bassline Mini')->not->toContain('Bassline Max');
});
