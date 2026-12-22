<?php

declare(strict_types=1);

use App\Models\Address;
use App\Models\Cart;
use App\Models\Order;
use App\Models\ProductVariant;
use App\Models\Setting;
use App\Models\User;
use App\Services\InternalAi\InternalAiFlowExit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/InternalAiStressCatalogue.php';

/*
 * Leaving an order (or an address or phone change) in the middle: at every question the customer
 * can cancel in English, Bengali or Banglish, the cancellation is never read as a name, phone number
 * or address, nothing is ordered or kept, a new order starts clean, and a name, phone or address
 * that is not one is asked for again. The words of a cancellation inside a name, an address or an
 * ordinary conversation are not one.
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'internal_ai_actions'], ['value' => ['place_order', 'address', 'phone_update'], 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'guest_checkout_enabled'], ['value' => true, 'group' => 'checkout']);
    Cache::flush();
    $base = ['stock_quantity' => 10, 'description' => null, 'short_description' => null];
    stressProduct('Smart Watch', 'Wearables', 'Tickly', ['price' => 2500] + $base);
    stressProduct('Folding Umbrella', 'Accessories', null, ['price' => 450] + $base);
    stressProduct('Nova Earbuds', 'Audio', 'Sonic', ['price' => 1800, 'short_description' => 'Noise cancelling earbuds'] + $base);
});

const FLOW_CANCELLED = '/cancelled the order|বাতিল করেছি|cancel korechi/iu';

function exitSay(string $message): string
{
    return (string) preg_replace('/\(http\S+?\)/', '', (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply'));
}

/** What the conversation says at each step, in order. */
const FLOW_STEPS = [
    'quantity' => [],
    'more' => ['1'],
    'name' => ['1', 'no'],
    'phone' => ['1', 'no', 'Rahim Uddin'],
    'address' => ['1', 'no', 'Rahim Uddin', '01712345678'],
    'district' => ['1', 'no', 'Rahim Uddin', '01712345678', 'House 5, Road 3, Mirpur'],
    'thana' => ['1', 'no', 'Rahim Uddin', '01712345678', 'House 5, Road 3, Mirpur', 'Dhaka'],
    'confirm' => ['1', 'no', 'Rahim Uddin', '01712345678', 'House 5, Road 3, Mirpur', 'Dhaka', 'Mirpur'],
];

/** Starts an order and answers until the given question is the one being asked; returns that question. */
function exitReach(string $step): string
{
    $reply = exitSay('I want to buy Smart Watch');

    foreach (FLOW_STEPS[$step] as $answer) {
        $reply = exitSay($answer);
    }

    return $reply;
}

function exitNothingKept(): void
{
    expect(Order::count())->toBe(0)->and(Cart::count())->toBe(0);
}

$cancellations = [
    'English' => ['cancel', 'cancel order', 'Cancel the order please', 'stop', 'never mind', 'forget it', "don't want to order", 'I dont want to order', 'I changed my mind', 'I do not want it anymore', 'i want to cancel', 'quit', 'start over', 'not ordering'],
    'Bengali' => ['বাদ দাও', 'অর্ডার করবো না', 'অর্ডার বাতিল', 'আর লাগবে না', 'থাক', 'দরকার নেই', 'বাদ দেন', 'অর্ডার বাতিল করুন', 'আমি অর্ডার করব না', 'বাতিল', 'আমার মত বদলেছে', 'আমার দরকার নেই'],
    'Banglish' => ['order korbo na', 'ar lagbe na', 'dorkar nai', 'thak', 'bad dao', 'cancel korte chai', 'order cancel koro', 'cancel koro', 'amar lagbe na', 'order cancel korte chai', 'mon bodle gechi'],
    'typing slips' => ['cancle', 'cencel', 'cancell', 'cancel ordr', 'cancelll', 'CANCEL!!', 'forgit it', 'dont want to oder', 'i dnt want to order', 'nevermind', 'cancel odar', 'অর্ডার বাতিল করুন প্লিজ'],
];

// ── leaving at every question ────────────────────────────────────────────────

foreach ($cancellations as $language => $messages) {
    it("leaves an order at the name, phone and address questions: {$language}", function (string $message) {
        foreach (['name', 'phone', 'address'] as $step) {
            Cache::flush();
            test()->flushSession();
            exitReach($step);

            expect(exitSay($message))->toMatch(FLOW_CANCELLED)->not->toContain('mobile number')->not->toContain('delivery address');
            exitNothingKept();
        }
    })->with($messages);
}

it('leaves at every other question as well', function (string $step, string $message) {
    exitReach($step);

    expect(exitSay($message))->toMatch(FLOW_CANCELLED);
    exitNothingKept();
})->with(function () {
    foreach (['quantity', 'district', 'thana', 'confirm'] as $step) {
        foreach (['cancel', 'অর্ডার করবো না', 'order korbo na', "I don't want to order"] as $message) {
            yield "{$step}: {$message}" => [$step, $message];
        }
    }
});

it('leaves the whole order at the add-another-product question', function (string $message) {
    exitReach('more');

    expect(exitSay($message))->toMatch(FLOW_CANCELLED);
    exitNothingKept();
    // Nothing is left to answer: "no" now is no longer a step of an order.
    expect(exitSay('no'))->not->toMatch('/What is your name|নাম কী|naam ki/iu');
})->with(['cancel', 'cancel order', 'stop', 'never mind', "I don't want to order", 'বাদ দাও', 'অর্ডার বাতিল', 'thak', 'থাক', 'bad dao', 'forget it', 'order korbo na', 'অর্ডার করবো না', 'cancle', 'I changed my mind', 'বাদ দাও, অর্ডার করবো না']);

it('goes on to the name when the answer to "any more products?" is only "no more"', function (string $message) {
    exitReach('more');

    expect(exitSay($message))->toMatch('/What is your name|নাম কী|naam ki/iu');
})->with(['no', 'No.', 'no thanks', "that's all", 'nope', 'না', 'আর লাগবে না', 'দরকার নেই', 'ar lagbe na', 'dorkar nai', 'na', 'no more']);

it('leaves when the customer names the product while refusing the order', function (string $message) {
    foreach (['name', 'phone', 'address', 'more', 'quantity', 'confirm'] as $step) {
        Cache::flush();
        test()->flushSession();
        exitReach($step);

        expect(exitSay($message))->toMatch(FLOW_CANCELLED);
        exitNothingKept();
    }
})->with([
    "I don't want to order the watch", 'I dont want to order this watch', "i don't want to buy the smart watch", 'I changed my mind about this product', 'I changed my mind about the watch',
    'বাদ দাও, অর্ডার করবো না', 'এই পণ্যটা আর অর্ডার করবো না', 'ঘড়িটা অর্ডার করবো না', 'ঘড়ির অর্ডার বাতিল', 'এই ঘড়ি আমি কিনবো না', 'ei watch ta order korbo na', 'ghori order bad dao', 'cancel the watch order', 'cancel my smart watch order', 'I want to cancel the watch order', "I'm not ordering the watch",
]);

it('does not cancel when the customer only changes the selection', function (string $message) {
    exitReach('more');
    $reply = exitSay($message);

    expect($reply)->not->toMatch(FLOW_CANCELLED);
    exitNothingKept();
})->with([
    "I don't want to order the watch, I want the umbrella", "I don't want to order the watch but the umbrella", 'remove the watch', 'cancel the watch', 'change the watch', 'replace the watch with an umbrella', "I don't want the red one", "I don't want to order the watch, only the umbrella", 'ঘড়িটা বাদ দিয়ে ছাতা দিন', 'ghori bad diye chata den',
]);

it('does not keep the cancellation as the name, phone or address, and starts the next order clean', function () {
    exitReach('name');
    exitSay('cancel');

    $reply = exitSay('I want to buy Folding Umbrella');
    expect($reply)->toContain('How many')->not->toContain('cancel');

    foreach (['2', 'no', 'Karim Rahman', '01812345678', 'House 9, Lake Road, Uttara', 'Dhaka', 'Uttara'] as $answer) {
        $reply = exitSay($answer);
    }

    expect($reply)->toContain('Karim Rahman')->toContain('01812345678')->toContain('Folding Umbrella')->not->toContain('Smart Watch');
    exitNothingKept();
});

it('can cancel and start another order straight away, at any step', function (string $step) {
    exitReach($step);
    exitSay('cancel');

    expect(exitSay('I want to buy Smart Watch'))->toContain('How many of Smart Watch');
    exitNothingKept();
})->with(['name', 'phone', 'address', 'confirm']);

it('leaves an address or phone change in the middle too', function () {
    $user = User::factory()->create(['phone' => '01711111111']);
    test()->actingAs($user);

    exitSay('change my phone number');
    expect(exitSay('cancel'))->toMatch('/stopped|thamiyechi|থামিয়েছি/iu');
    expect($user->fresh()->phone)->toBe('01711111111');

    exitSay('add a new address');
    expect(exitSay('stop'))->toMatch('/stopped|thamiyechi|থামিয়েছি/iu');
    expect(Address::where('user_id', $user->id)->count())->toBe(0);
});

it('leaves an order of a signed-in customer, also at the saved-address question', function () {
    $user = User::factory()->create(['name' => 'Rahim Uddin', 'phone' => '01711111111']);
    Address::create(['user_id' => $user->id, 'name' => 'Rahim Uddin', 'phone' => '01711111111', 'address_line1' => '9 Lake Road', 'city' => 'Uttara', 'state' => 'Dhaka', 'country' => 'Bangladesh', 'is_default' => true]);
    test()->actingAs($user);

    exitSay('I want to buy Smart Watch');
    exitSay('1');
    expect(exitSay('no'))->toContain('saved addresses');
    expect(exitSay('বাদ দাও'))->toMatch(FLOW_CANCELLED);
    exitNothingKept();
});

// ── what is not a cancellation ───────────────────────────────────────────────

it('keeps a legitimate name, even one that contains a word of a cancellation', function (string $name) {
    exitReach('name');

    expect(exitSay($name))->toMatch('/mobile number|মোবাইল নম্বর/u')->not->toMatch(FLOW_CANCELLED);
})->with(['Thakur Das', 'Thak Singh', 'Stopa Rani', 'Md. Abdul Karim', 'রহিম উদ্দিন', "Mary-Ann O'Neil", 'Nabil Bad', 'Sk. Cancelo Rahman', 'Anika', 'S. M. Rahman']);

it('keeps a legitimate address, even one that contains a word of a cancellation', function (string $address) {
    exitReach('address');

    expect(exitSay($address))->toMatch('/district|জেলা|jela/iu')->not->toMatch(FLOW_CANCELLED);
})->with(['Bus Stop Road, Mirpur 10', 'House 5, Cancel Road, Dhaka', '12/B Thak Para, Mirpur', 'বাদ পাড়া, মিরপুর', 'Flat 4B, Stop Over Tower, Banani', 'Near the never mind tea stall, Mirpur']);

it('does not treat the words of a cancellation as one outside an order conversation', function (string $message) {
    expect(exitSay($message))->not->toMatch(FLOW_CANCELLED)->not->toMatch('/stopped|thamiyechi|থামিয়েছি/iu');
    exitNothingKept();
})->with(['stop', 'থাক', 'bad dao', 'never mind', 'forget it', 'cancel noise earbuds', 'noise cancelling earbuds', 'ar lagbe na']);

it('recognises a leaving message only when the whole message is one', function (string $message, bool $expected) {
    expect(InternalAiFlowExit::wants($message))->toBe($expected);
})->with([
    ['cancel', true], ['Cancel!', true], ['cancel the order', true], ['cancel my order please', true], ["I don't want to order", true], ['stop', true], ['থাক', true], ['বাদ দাও', true],
    ['অর্ডার করবো না', true], ['thak', true], ['cancel korte chai', true], ['order korbo na', true], ['dorkar nai', true], ['no thanks', true],
    ['cancel noise', false], ["I don't want to order the watch", true], ['এই পণ্যটা আর অর্ডার করবো না', true], ['বাদ দাও, অর্ডার করবো না', true], ['remove the watch', false], ["I don't want the watch, I want the umbrella", false], ['Thak, Singh', false], ['noise cancelling earbuds', false], ['stop watch', false], ['Stop Watch Pro', false], ['Bus Stop Road, Mirpur', false], ['Thakur Das', false],
    ['Cancel Road, Dhaka', false], ['I want to order a watch', false], ['I do not want a red one, show blue', false], ['bad boy tshirt', false], ['বাদ পাড়া', false],
    ['order', false], ['no', false], ['yes', false], ['Rahim Uddin', false], ['01712345678', false], ['House 5, Road 3, Mirpur', false], ['', false],
]);

it('ignores a very long message and a held-down key does not hide a cancellation', function () {
    expect(InternalAiFlowExit::wants(str_repeat('cancel ', 20)))->toBeFalse()->and(InternalAiFlowExit::wants('canceeeeel'))->toBeTrue();
});

// ── what is asked for is checked ─────────────────────────────────────────────

it('asks for the name again when the answer is not a name', function (string $answer) {
    exitReach('name');

    expect(exitSay($answer))->toMatch('/does not look like a name|নাম বলে মনে হচ্ছে না/u');
    // Still waiting for the name: a real one is accepted next.
    expect(exitSay('Rahim Uddin'))->toMatch('/mobile number|মোবাইল নম্বর/u');
})->with(['12345', '01712345678', 'Rahim123', 'House 5 Road 3', 'hello', 'yes', 'ok', 'Rahim@mail.com', 'x', '!!!', 'order', 'আমার ঠিকানা']);

it('asks for the phone number again when the answer is not one', function (string $answer) {
    exitReach('phone');

    expect(exitSay($answer))->toContain('not a valid Bangladeshi mobile number');
    expect(exitSay('01712345678'))->toContain('delivery address');
})->with(['Rahim Uddin', 'House 5, Road 3, Mirpur', '017123456', '12345', 'hello', '01212345678', 'my house number is 12 road 4 sector 7']);

it('accepts a phone number in the usual ways', function (string $answer) {
    exitReach('phone');

    expect(exitSay($answer))->toContain('delivery address');
})->with(['01712345678', '+8801712345678', 'my number is 01712345678', '০১৭১২৩৪৫৬৭৮', '017 1234 5678']);

it('asks for the address again when the answer is not one', function (string $answer) {
    exitReach('address');

    expect(exitSay($answer))->toContain('does not look like a delivery address');
    expect(exitSay('House 5, Road 3, Mirpur'))->toMatch('/district/i');
})->with(['yes', 'hello', 'ok', '01712345678', '12345', 'abc', 'Rahim Uddin 01712345678']);

it('never saves a cancellation as a detail when the order is later continued', function () {
    exitReach('name');
    // A message that is no name is asked again; the order goes on only with a real one.
    exitSay('777');
    exitSay('Rahim Uddin');
    exitSay('hello');
    exitSay('01712345678');
    exitSay('yes');

    $reply = exitSay('House 5, Road 3, Mirpur');
    expect($reply)->toMatch('/district/i');

    foreach (['Dhaka', 'Mirpur'] as $answer) {
        $reply = exitSay($answer);
    }

    expect($reply)->toContain('Rahim Uddin')->toContain('01712345678')->toContain('House 5, Road 3, Mirpur')->not->toContain('hello')->not->toContain('777');
    exitNothingKept();
});

it('leaves at the product, product-choice and option questions', function (string $step, string $message) {
    $tee = stressProduct('Urban Cotton T-Shirt', 'Clothing', 'Urbanic', ['price' => 600, 'stock_quantity' => 10, 'description' => null, 'short_description' => null]);
    stressProduct('Nova Earbuds Pro', 'Audio', 'Sonic', ['price' => 3200, 'stock_quantity' => 10, 'description' => null, 'short_description' => null]);

    foreach ([['M', 'Red'], ['L', 'Blue']] as [$size, $colour]) {
        ProductVariant::factory()->create(['product_id' => $tee->id, 'price' => 600, 'stock_quantity' => 5, 'attributes' => ['Size' => $size, 'Colour' => $colour]]);
    }

    $reply = match ($step) {
        'product' => exitSay('I want to place an order'),
        'choose_product' => exitSay('I want to buy earbuds'),
        'option' => exitSay('I want to buy urban t-shirt'),
    };

    // Each of these asks the customer to pick something; the flow is on.
    expect($reply)->not->toBe('');
    expect(exitSay($message))->toMatch(FLOW_CANCELLED);
    exitNothingKept();
    expect(exitSay('1'))->not->toMatch('/Added|What is your name/');
})->with(function () {
    foreach (['product', 'choose_product', 'option'] as $step) {
        foreach (['cancel', 'অর্ডার করবো না', 'order korbo na', "I don't want to order", 'বাদ দাও', 'stop', "I don't want to order the t-shirt"] as $message) {
            yield "{$step}: {$message}" => [$step, $message];
        }
    }
});

it('forgets a first order\'s details when a second one starts after a cancellation', function () {
    exitReach('confirm');
    expect(exitSay('order korbo na'))->toMatch(FLOW_CANCELLED);

    foreach (['I want to buy Folding Umbrella', '1', 'no'] as $message) {
        $reply = exitSay($message);
    }

    expect($reply)->toMatch('/What is your name|নাম/iu')->not->toContain('Rahim');

    foreach (['Nila Akter', '01912345678', 'Road 2, Gulshan', 'Dhaka', 'Gulshan'] as $answer) {
        $reply = exitSay($answer);
    }

    expect($reply)->toContain('Nila Akter')->toContain('Gulshan')->not->toContain('Rahim')->not->toContain('Mirpur')->not->toContain('01712345678')->not->toContain('Smart Watch');
});
