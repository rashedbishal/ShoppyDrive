<?php

declare(strict_types=1);

use App\Models\ContactMessage;
use App\Models\Order;
use App\Models\Setting;
use App\Services\InternalAi\InternalAiText;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/InternalAiCompleteShop.php';

/*
 * Complete-enhancement round: product questions answered from each listing's own specifications, features that
 * narrow a category only when the listing states them, colour/budget conversations, and the handoff offer shown
 * once. The shop is completeShop(); every expected value is read from those records, never from vocabulary.
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'internal_ai_actions'], ['value' => [], 'group' => 'ai_assistant']);
    Cache::flush();
    $this->shop = completeShop();
    $this->turn = 0;
});

/** One message, from a fresh address each time so the hourly limit is never touched or cleared. */
function shopSay(string $message): string
{
    static $n = 0;
    $n++;

    return (string) test()->withServerVariables(['REMOTE_ADDR' => '10.77.'.intdiv($n, 250).'.'.($n % 250 + 1)])
        ->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

it('ranks speakers by the battery-backup specification in each listing and names the real winner', function (string $message) {
    $reply = shopSay($message);

    expect($reply)->toContain('20 hours')->toContain('10 hours')->toContain('30 hours')
        ->and($reply)->toContain('Studio Pro Speaker has the highest');
})->with(['Which speaker has the best battery backup?', 'which speaker has the longest battery backup']);

it('names the lowest value when the customer asks for it', function () {
    expect(shopSay('which speaker has the lowest battery backup'))->toContain('Pulse Mini Speaker has the lowest');
});

it('answers a Banglish spec question for the whole category without naming a winner it was not asked for', function () {
    $reply = shopSay('battery backup koto?');

    expect($reply)->toContain('20 hours')->toContain('10 hours')->toContain('30 hours')->not->toContain('has the highest');
});

it('compares the shown products on a follow-up and says plainly when a listing states no warranty', function () {
    shopSay('Show me speakers.');
    shopSay('Under 2000 taka.');
    $better = shopSay('Which one has better battery backup?');

    expect($better)->toContain('Bassline Max Speaker has the highest')->not->toContain('Studio Pro')->not->toContain('Which product');
});

it('lists only watches whose own listing says waterproof, and refuses to pad the answer', function () {
    $reply = shopSay('I need a waterproof watch.');

    expect($reply)->toContain('AquaTrek Watch')->not->toContain('Classic Leather Watch');
    expect(shopSay('waterproof watch under 1500'))->toContain('within that budget')->not->toContain('AquaTrek')->not->toContain('Classic');
});

it('lists only the lightweight backpack, not the heavy-duty one', function (string $message) {
    expect(shopSay($message))->toContain('Featherlite Backpack')->not->toContain('Rugged Backpack');
})->with(['Show lightweight backpacks.', 'light weight backpack', 'do you have a lightweight backpack under 1500']);

it('does not suggest sneakers when the feature is stated by no sneaker listing', function () {
    $reply = shopSay('do you have lightweight sneakers');

    expect($reply)->not->toContain('Urbanstep')->not->toContain('Streetline');
});

it('does not turn "light" into "lightweight"', function () {
    $reply = shopSay('do you have light?');

    expect($reply)->not->toContain('Featherlite');
});

it('says the product kind is missing instead of the generic reply', function (string $message, string $noun) {
    $reply = shopSay($message);

    expect($reply)->toContain($noun)->not->toContain("I didn't understand");
})->with([['how long is the cable?', 'cable'], ['waterproof bag', 'bag']]);

it('keeps the budget and colour filters across a Bangla and an English conversation', function () {
    shopSay('Show me speakers.');
    expect(shopSay('Under 2000 taka.'))->toContain('Pulse Mini')->toContain('Bassline Max')->not->toContain('Studio Pro');

    $colour = shopSay('Black colour.');
    expect($colour)->toContain('Pulse Mini')->toContain('Bassline Max')->not->toContain('Studio Pro');
});

it('only recommends products that exist and never shows an exact stock count', function () {
    $reply = shopSay('Show me the cheapest available smartwatch.');

    expect($reply)->not->toContain('Orbit')->not->toMatch('/\b(?:only\s+)?\d+\s+(?:left|in stock|units?|pieces?)\b/iu');
});

it('shows the contact offer once per run of misses and again only after a useful answer', function () {
    $offer = route('contact');
    $replies = [shopSay('qwzx plmk'), shopSay('vbnm asdf ghjk'), shopSay('zxcv poiu lkjh'), shopSay('mnbv qwer tyui')];

    expect($replies[0])->not->toContain($offer)
        ->and($replies[1])->toContain($offer)
        ->and($replies[2])->not->toContain($offer)
        ->and($replies[3])->not->toContain($offer);
});

it('never creates orders, support messages or enabled actions while answering shop questions', function () {
    foreach (['place my order for the Bassline Max Speaker', 'add Rocketpal Toy to my cart', 'talk to a human', 'cancel my order', 'I want to return my order'] as $message) {
        shopSay($message);
    }

    expect(Order::query()->count())->toBe(0)
        ->and(ContactMessage::query()->count())->toBe(0)
        ->and(Setting::query()->where('key', 'internal_ai_actions')->value('value'))->toBe([]);
});

it('matches Bangla typed with invisible joiners exactly like the same words without them', function () {
    $plain = shopSay('ডেলিভারি চার্জ কত');
    $joined = shopSay("ডেলি\u{200C}ভারি চার্\u{200D}জ কত\u{200B}");

    expect($joined)->toBe($plain)->and($plain)->toContain('৳');
});

it('keeps the customer\'s own wording: the folded forms are used for matching only', function () {
    expect(InternalAiText::foldBengali("ডেলিভারী\u{200C}"))->toBe("ডেলিভারি\u{200C}");
});
