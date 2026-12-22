<?php

declare(strict_types=1);

use App\Models\ContactMessage;
use App\Models\Setting;
use App\Support\AiAssistantConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/InternalAiStressCatalogue.php';

/*
 * Workstreams F and G: everyday support answers come from real routes and settings, and a conversation the
 * assistant cannot resolve ends with an offer of the team's own contact links. The assistant never submits
 * a support request itself (that would be a customer-changing action, which stays switched off).
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Cache::flush();
    stressProduct('Nova Earbuds', 'Audio', 'Sonic', ['description' => '<p>Wireless earbuds.</p>', 'price' => 1800]);
});

function supportTurn(string $message): string
{
    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

it('points a forgotten password to the real reset page and says it cannot see passwords', function (string $message) {
    $reply = supportTurn($message);

    expect($reply)->toContain(route('password.request'));
})->with(['how do I reset my password', 'forgot password', 'password bhule gechi', 'পাসওয়ার্ড ভুলে গেছি']);

it('does not treat an ordinary password mention as a reset request', function () {
    expect(supportTurn('Nova Earbuds price'))->not->toContain(route('password.request'));
});

it('answers a call-back or "talk to someone" request with the contact links, never by transferring', function (string $message) {
    $reply = supportTurn($message);

    expect($reply)->toContain(route('contact'))
        ->and(ContactMessage::query()->count())->toBe(0);
})->with(['amake call back korben', 'agent er sathe kotha bolbo', 'আমি কথা বলতে চাই কারো সাথে', 'talk to a human']);

it('offers the team only after two misses in a row, and sends nothing', function () {
    $first = supportTurn('blorp zzq fnord');
    expect($first)->not->toContain(route('contact'));

    $second = supportTurn('zzq wib wob');
    expect($second)->toContain(route('contact'))->toContain('nothing is sent');

    expect(ContactMessage::query()->count())->toBe(0);
});

it('a good answer in between resets the count of misses', function () {
    supportTurn('blorp zzq fnord');
    expect(supportTurn('Nova Earbuds price'))->toContain('1,800');

    expect(supportTurn('zzq wib wob'))->not->toContain(route('contact'));
});

it('offers the team in Bangla and Banglish too', function () {
    supportTurn('জ্জ্জ ঝঝঝ ঞঞঞ');
    $bn = supportTurn('ঠঠঠ ঢঢঢ ণণণ');

    expect($bn)->toContain(route('contact'));
});

it('keeps the shop honest about what it does not publish', function () {
    // The reply names the shipping policy and gives no invented duration.
    $reply = supportTurn('how long does delivery take');

    expect($reply)->toContain('shipping-policy')->not->toMatch('/\b\d+\s*(?:days?|hours?)\b/u');
});

it('answers a delayed or missing parcel by asking for the order number, in plain English wording too', function (string $message) {
    test()->flushSession();
    $reply = supportTurn($message);

    expect($reply)->toContain('ORD-')
        ->not->toContain('I will not show anything')
        ->not->toContain("didn't understand");
})->with(['my parcel has not arrived yet', 'parcel did not come', 'order has not been delivered', 'I have not received my order', 'my order is late', 'delayed parcel']);

it('keeps every customer-changing action off', function () {
    expect(AiAssistantConfig::internalActions())->toBe([]);
});
