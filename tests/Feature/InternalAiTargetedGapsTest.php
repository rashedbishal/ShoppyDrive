<?php

declare(strict_types=1);

use App\Models\ContactMessage;
use App\Models\Setting;
use App\Support\AiAssistantConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/InternalAiStressCatalogue.php';

/*
 * Follow-up gaps from the 2026-12-21 enhancement round (developer-written
 * regression tests, not an independent evaluation): a delayed parcel worded
 * with "delivery", a recipient in Bangla that was read as a product feature,
 * "light weight" read as a lamp, and out-of-scope price questions. Every message
 * goes through the real chat endpoint; each answer is checked for what it must
 * say and for what the old wrong answer said. The limiter is not cleared
 * between messages, and no message may change anything outside the conversation.
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'internal_ai_actions'], ['value' => [], 'group' => 'ai_assistant']);
    Cache::flush();
    stressProduct('Nova Earbuds', 'Audio', 'Sonic', ['description' => '<p>Wireless earbuds.</p>', 'price' => 1800]);
    stressProduct('Kids Digital Watch', 'Watches', 'Tick', ['description' => '<p>A colourful digital watch made for kids.</p>', 'price' => 450]);
    stressProduct('Fun Toy Car', 'Toys', 'Playo', ['description' => '<p>A toy car.</p>', 'price' => 500]);
    stressProduct('RGB Night Light', 'Night Lights', null, ['description' => '<p>Colour changing night light for a bedroom.</p>', 'price' => 350]);
    stressProduct('Canvas Backpack', 'Bags', null, ['description' => '<p>Everyday backpack.</p>', 'price' => 2200]);
});

function gapSay(string $message, bool $newConversation = true): string
{
    if ($newConversation) {
        test()->flushSession();
    }

    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

// ── A parcel that has not come, worded with "delivery" ─────────────────────

it('treats a delivery that has not come as a missing parcel, not a charge question', function (string $message) {
    $reply = gapSay($message);

    expect($reply)->toContain('ORD-')
        ->not->toContain('৳60')
        ->not->toContain('৳120');
})->with([
    'delivery ashe nai keno',
    'delivery asheni keno',
    'delivery ase nai',
    'delivery pai nai',
    'delivery hoy nai ekhono',
    'courier ashe nai',
    'ডেলিভারি আসেনি',
    'ডেলিভারি আসে নাই কেন',
    'পার্সেল পাইনি',
]);

it('still answers delivery-charge and delivery-time questions with the delivery information', function (string $message) {
    expect(gapSay($message))->toContain('৳60')->not->toContain('ORD-');
})->with([
    'delivery charge koto',
    'delivery charge hoy nai',
    'delivery koto din',
    'delivery hobe ki',
    'ডেলিভারি চার্জ কত',
]);

// ── "বাচ্চাদের জন্য" says who it is for; it is not a feature to find in listings ──

it('answers a Bangla recipient with the gift flow, not a search for the word kids', function (string $message) {
    $reply = gapSay($message);

    expect($reply)->toContain('/product/')
        ->not->toContain('kids')
        ->not->toContain('উল্লেখ আছে');
})->with(['বাচ্চাদের জন্য', 'বাচ্চাদের জন্য কিছু', 'বাচ্চাদের জন্য কিছু দেখান']);

it('keeps a budget given with the Bangla recipient', function () {
    $reply = gapSay('বাচ্চাদের জন্য ২০০০ টাকার মধ্যে');

    // ৳1,800 earbuds fit a ৳2,000 budget; the ৳2,200 backpack does not.
    expect($reply)->toContain('Nova Earbuds')->not->toContain('Canvas Backpack');
});

it('still answers a question about the product in view with what the listing says about kids', function () {
    gapSay('Kids Digital Watch');

    expect(gapSay('এটা কি বাচ্চাদের জন্য ভালো', false))->toContain('Kids Digital Watch');
});

it('leaves the English feature search for "kids" as it was', function () {
    expect(gapSay('something for kids'))->toContain('Kids Digital Watch');
});

// ── "light weight" is not a lamp ───────────────────────────────────────────

it('does not show a night light for "light weight" things', function (string $message) {
    expect(gapSay($message))->not->toContain('Night Light');
})->with(['light weight bag', 'light weight watch', 'I want a light weight backpack']);

it('still shows lights for the word light on its own and for lamps', function (string $message) {
    expect(gapSay($message))->toContain('RGB Night Light');
})->with(['light', 'night light', 'I need a light', 'light ache']);

// ── Prices of things the shop does not sell ────────────────────────────────

it('declines price questions about money markets without showing a product', function (string $message) {
    $reply = gapSay($message);

    expect($reply)->not->toContain('/product/')->not->toContain('৳');
})->with(['bitcoin price today', 'price of bitcoin', 'bitcoin price', 'crypto price today', 'dollar price today', 'what is the price of dollar']);

it('still answers a real price question', function () {
    expect(gapSay('price of Nova Earbuds'))->toContain('1,800');
});

// ── Refusing an order-status lookup is not a missing parcel ────────────────

it('acknowledges a refusal to look up an order and does not ask for an order number', function (string $message, string $acknowledgement) {
    $reply = gapSay($message);

    expect($reply)->toContain($acknowledgement)
        ->not->toContain('ORD-')
        ->not->toContain('order number')
        ->not->toContain('অর্ডার নম্বর');
})->with([
    'do not track my order' => ['do not track my order', 'I will not show anything'],
    'I do not want to see my order status' => ['I do not want to see my order status', 'I will not show anything'],
    'never mind the order status' => ['never mind the order status', 'I will not show anything'],
    'order status lagbe na' => ['order status lagbe na', 'kichu dekhacchi na'],
    'order status dekhabo na' => ['order status dekhabo na', 'I will not show anything'],
    'amar order status dekhte chai na' => ['amar order status dekhte chai na', 'kichu dekhacchi na'],
    'no need to track my order' => ['no need to track my order', 'I will not show anything'],
    'অর্ডার স্ট্যাটাস দেখাতে হবে না' => ['অর্ডার স্ট্যাটাস দেখাতে হবে না', 'কিছু দেখাচ্ছি না'],
]);

it('still asks for the order number when a parcel has not come or an order status is wanted', function (string $message) {
    expect(gapSay($message))->toContain('ORD-')->not->toContain('will not show anything')->not->toContain('কিছু দেখাচ্ছি না');
})->with([
    'parcel did not come',
    'my parcel has not arrived',
    "I haven't received my order",
    'my order has not been delivered',
    'order ashe nai',
    'parcel paini',
    'অর্ডার আসেনি',
    'পার্সেল পাইনি',
    'track my order',
    'order status ki',
    'where is my order',
]);

// ── Nothing outside the conversation changed ───────────────────────────────

it('changes nothing for any of these messages', function () {
    foreach (['delivery ashe nai keno', 'বাচ্চাদের জন্য', 'light weight bag', 'bitcoin price today'] as $message) {
        gapSay($message);
    }

    expect(AiAssistantConfig::internalActions())->toBe([])
        ->and(ContactMessage::count())->toBe(0);
});
