<?php

declare(strict_types=1);

use App\Models\ProductVariant;
use App\Models\Setting;
use App\Services\InternalAi\InternalAiBengali;
use App\Services\InternalAi\InternalAiEnglishWords;
use App\Services\InternalAi\InternalAiLanguage;
use App\Services\InternalAi\InternalAiUnderstanding;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;

require_once __DIR__.'/InternalAiStressCatalogue.php';

/*
 * Real-world typing mistakes (US QWERTY slips, held keys, run-together words, abbreviations, Banglish
 * and Bengali spelling) must still reach the right answer, and a correction must never change what the
 * customer said: no budget, variant, location or negation is rewritten, a real word is never "corrected",
 * and a typo never turns a question into a change request.
 */

function kbShop(): void
{
    Http::fake();
    test()->withoutMiddleware(ThrottleRequests::class);
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    $base = ['stock_quantity' => 10, 'description' => null, 'short_description' => null];
    stressProduct('Classic Watch', 'Watches', null, ['price' => 900] + $base);
    stressProduct('Smart Watch', 'Watches', 'Xiaomi', ['price' => 2500, 'specifications' => [['key' => 'Battery life', 'value' => '7 days'], ['key' => 'Water resistance', 'value' => 'IP68']]] + $base);
    stressProduct('Nova Earbuds', 'Audio', 'Nova', ['price' => 1800, 'short_description' => 'Wireless Bluetooth earbuds', 'specifications' => [['key' => 'Battery life', 'value' => '20 hours']]] + $base);
    stressProduct('Nova Earbuds Pro', 'Audio', 'Nova', ['price' => 3200, 'specifications' => [['key' => 'Battery life', 'value' => '30 hours'], ['key' => 'Noise cancelling', 'value' => 'Yes']]] + $base);
    $shoes = stressProduct('Running Shoes', 'Shoes', null, ['price' => 2200] + $base);
    foreach (['40', '41', '42'] as $size) {
        foreach (['Black', 'White'] as $color) {
            ProductVariant::factory()->create(['product_id' => $shoes->id, 'price' => 2200, 'stock_quantity' => 3, 'attributes' => ['Size' => $size, 'Color' => $color]]);
        }
    }
    $tee = stressProduct('Cotton T-Shirt', 'Clothing', null, ['price' => 600] + $base);
    foreach (['Red', 'Blue'] as $color) {
        foreach (['M', 'L', 'XL'] as $size) {
            ProductVariant::factory()->create(['product_id' => $tee->id, 'price' => 600, 'stock_quantity' => 3, 'attributes' => ['Color' => $color, 'Size' => $size]]);
        }
    }
    stressProduct('Folding Umbrella', 'Accessories', null, ['price' => 450] + $base);
    stressProduct('Leather Wallet', 'Accessories', null, ['price' => 750] + $base);
    stressProduct('Bluetooth Speaker', 'Audio', null, ['price' => 2800] + $base);
    stressProduct('Water Bottle', 'Home', null, ['price' => 350] + $base);
    stressProduct('Backpack', 'Bags', null, ['price' => 1600] + $base);
    stressProduct('Wireless Mouse', 'Electronics', null, ['price' => 800] + $base);
}

/** @param  list<string>  $messages */
function kbSay(array $messages): string
{
    $reply = '';

    foreach ($messages as $message) {
        $reply = (string) preg_replace('/\(http\S+?\)/', '', (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply'));
    }

    return $reply;
}

function kbCheck(array $messages, string $expect, ?string $forbid): void
{
    kbShop();
    $reply = kbSay($messages);

    expect(preg_match($expect, $reply))->toBe(1, 'expected '.$expect.' in: '.$reply);

    if ($forbid !== null) {
        expect(preg_match($forbid, $reply))->toBe(0, 'must not match '.$forbid.' in: '.$reply);
    }
}

dataset('kb_adjacent_keys', [
    'adjacent_keys 1: prcie of smart watch' => [['prcie of smart watch'], '/Smart Watch.{0,20}2,500/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'adjacent_keys 2: price of smaft watch' => [['price of smaft watch'], '/Smart Watch.{0,20}2,500/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'adjacent_keys 3: prive of wallet' => [['prive of wallet'], '/Wallet.{0,20}750/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'adjacent_keys 4: umbrella avaikable' => [['umbrella avaikable'], '/Folding Umbrella/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'adjacent_keys 5: delivery charge oitside dhaka' => [['delivery charge oitside dhaka'], '/outside Dhaka City.{0,10}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'adjacent_keys 6: delivery cbarge inside dhaka' => [['delivery cbarge inside dhaka'], '/inside Dhaka City.{0,10}60/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'adjacent_keys 7: show me wirelwss earbuds' => [['show me wirelwss earbuds'], '/Nova Earbuds/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'adjacent_keys 8: bluetooth spwaker price' => [['bluetooth spwaker price'], '/Bluetooth Speaker.{0,20}2,800/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'adjacent_keys 9: racking my order' => [['racking my order'], '/order number|ORD-|haven\'t|sign in/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'adjacent_keys 10: cancek noise earbuds' => [['cancek noise earbuds'], '/Nova Earbuds Pro/isu', '/can\'t make that change|didn\'t understand that/isu'],
]);

dataset('kb_missing_letters', [
    'missing_letters 1: prce of backpack' => [['prce of backpack'], '/Backpack.{0,20}1,600/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_letters 2: delvery charge outside dhaka' => [['delvery charge outside dhaka'], '/outside Dhaka City.{0,10}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_letters 3: earbds under 2000' => [['earbds under 2000'], '/Nova Earbuds/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_letters 4: batery life of smart watch' => [['batery life of smart watch'], '/7 days/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_letters 5: shiping charge' => [['shiping charge'], '/60.{0,40}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_letters 6: retrn polcy' => [['retrn polcy'], '/Returns/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_letters 7: avalable umbrella' => [['avalable umbrella'], '/Folding Umbrella/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_letters 8: wireles mouse' => [['wireles mouse'], '/Wireless Mouse/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_letters 9: leathr walet price' => [['leathr walet price'], '/Leather Wallet.{0,20}750/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_letters 10: runing shoes' => [['runing shoes'], '/Running Shoes/isu', '/can\'t make that change|didn\'t understand that/isu'],
]);

dataset('kb_extra_letters', [
    'extra_letters 1: priice of backpack' => [['priice of backpack'], '/Backpack.{0,20}1,600/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'extra_letters 2: deliverry charge' => [['deliverry charge'], '/60.{0,40}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'extra_letters 3: avaailable umbrella' => [['avaailable umbrella'], '/Folding Umbrella/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'extra_letters 4: smaart watch price' => [['smaart watch price'], '/Smart Watch.{0,20}2,500/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'extra_letters 5: wallett price' => [['wallett price'], '/Wallet.{0,20}750/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'extra_letters 6: bluetoothh speaker' => [['bluetoothh speaker'], '/Bluetooth Speaker/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'extra_letters 7: backpackk price' => [['backpackk price'], '/Backpack.{0,20}1,600/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'extra_letters 8: tracck my orderr' => [['tracck my orderr'], '/order number|ORD-|haven\'t|sign in/isu', '/can\'t make that change|didn\'t understand that/isu'],
]);

dataset('kb_transposed', [
    'transposed 1: pirce of backpack' => [['pirce of backpack'], '/Backpack.{0,20}1,600/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'transposed 2: odrer status' => [['odrer status'], '/order number|ORD-|haven\'t|sign in/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'transposed 3: wirelses mouse' => [['wirelses mouse'], '/Wireless Mouse/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'transposed 4: deilvery charge' => [['deilvery charge'], '/60.{0,40}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'transposed 5: earbusd price' => [['earbusd price'], '/Nova Earbuds/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'transposed 6: bakcpack price' => [['bakcpack price'], '/Backpack.{0,20}1,600/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'transposed 7: retrun policy' => [['retrun policy'], '/Returns/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'transposed 8: smrat watch price' => [['smrat watch price'], '/Smart Watch.{0,20}2,500/isu', '/can\'t make that change|didn\'t understand that/isu'],
]);

dataset('kb_held_keys', [
    'held_keys 1: helloo' => [['helloo'], '/Hi!/isu', '/can\'t make that change/isu'],
    'held_keys 2: priiice of backpack' => [['priiice of backpack'], '/Backpack.{0,20}1,600/isu', '/can\'t make that change/isu'],
    'held_keys 3: delivvvery charge' => [['delivvvery charge'], '/60.{0,40}120/isu', '/can\'t make that change/isu'],
    'held_keys 4: waaatch price' => [['waaatch price'], '/Watch/isu', '/can\'t make that change/isu'],
    'held_keys 5: traaack my orrrder' => [['traaack my orrrder'], '/order number|ORD-|haven\'t|sign in/isu', '/can\'t make that change/isu'],
    'held_keys 6: earbudsss under 2000' => [['earbudsss under 2000'], '/Nova Earbuds/isu', '/can\'t make that change/isu'],
    'held_keys 7: pleeease show umbrella' => [['pleeease show umbrella'], '/Folding Umbrella/isu', '/can\'t make that change/isu'],
]);

dataset('kb_missing_spaces', [
    'missing_spaces 1: showmeproducts' => [['showmeproducts'], '/products/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_spaces 2: trackmyorder' => [['trackmyorder'], '/order number|ORD-|haven\'t|sign in/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_spaces 3: deliverycharge' => [['deliverycharge'], '/60.{0,40}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_spaces 4: priceofsmartwatch' => [['priceofsmartwatch'], '/Smart Watch.{0,20}2,500/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_spaces 5: paymentmethods' => [['paymentmethods'], '/payment|cash|bKash/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_spaces 6: earbudsunder2000' => [['earbudsunder2000'], '/Nova Earbuds/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_spaces 7: giftformymotherunder1000' => [['giftformymotherunder1000'], '/gift options|within ৳1000/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_spaces 8: deliverychargeoutsidedhaka' => [['deliverychargeoutsidedhaka'], '/outside Dhaka City.{0,10}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'missing_spaces 9: whatisthebatterylifeofnovaearbuds' => [['whatisthebatterylifeofnovaearbuds'], '/Nova Earbuds|20 hours|30 hours/isu', '/can\'t make that change|didn\'t understand that/isu'],
]);

dataset('kb_spacing_punctuation', [
    'spacing_punctuation 1:    price   of   smart   watch   ' => [['   price   of   smart   watch   '], '/Smart Watch.{0,20}2,500/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'spacing_punctuation 2: price,of,smart,watch' => [['price,of,smart,watch'], '/Smart Watch.{0,20}2,500/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'spacing_punctuation 3: price of smart watch!!!???' => [['price of smart watch!!!???'], '/Smart Watch.{0,20}2,500/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'spacing_punctuation 4: price.of.wallet' => [['price.of.wallet'], '/Wallet.{0,20}750/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'spacing_punctuation 5: earbuds under2000' => [['earbuds under2000'], '/Nova Earbuds/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'spacing_punctuation 6:   delivery   charge   outside   dhaka  ??' => [['  delivery   charge   outside   dhaka  ??'], '/outside Dhaka City.{0,10}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
]);

dataset('kb_abbreviations', [
    'abbreviations 1: pls show smart watch price' => [['pls show smart watch price'], '/Smart Watch.{0,20}2,500/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'abbreviations 2: plz delivery charge' => [['plz delivery charge'], '/60.{0,40}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'abbreviations 3: wat is price of wallet' => [['wat is price of wallet'], '/Wallet.{0,20}750/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'abbreviations 4: wht is the delivery charge outside dhaka' => [['wht is the delivery charge outside dhaka'], '/outside Dhaka City.{0,10}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'abbreviations 5: u hv umbrella?' => [['u hv umbrella?'], '/Folding Umbrella/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'abbreviations 6: hv u earbuds' => [['hv u earbuds'], '/Nova Earbuds/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'abbreviations 7: btw price of bag' => [['btw price of bag'], '/Backpack/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'abbreviations 8: asap delivery charge' => [['asap delivery charge'], '/60.{0,40}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'abbreviations 9: bcz i need gift for my mom under 1000 pls' => [['bcz i need gift for my mom under 1000 pls'], '/gift options|within ৳1000/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'abbreviations 10: ur return policy?' => [['ur return policy?'], '/Returns/isu', '/can\'t make that change|didn\'t understand that/isu'],
]);

dataset('kb_banglish_spelling', [
    'banglish_spelling 1: smart watch er daam koto' => [['smart watch er daam koto'], '/Smart Watch.{0,20}2,500/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'banglish_spelling 2: smart watch er damm kotu' => [['smart watch er damm kotu'], '/Smart Watch.{0,20}2,500/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'banglish_spelling 3: umbrela lagbeee' => [['umbrela lagbeee'], '/Umbrella/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'banglish_spelling 4: ghori cay' => [['ghori cay'], '/Watch/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'banglish_spelling 5: bag kimbo' => [['bag kimbo'], '/Backpack/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'banglish_spelling 6: delivary charge koto' => [['delivary charge koto'], '/60.{0,40}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'banglish_spelling 7: delivary charge dhaka er baire koto' => [['delivary charge dhaka er baire koto'], '/baire.{0,30}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'banglish_spelling 8: dhakar bahire delivery koto' => [['dhakar bahire delivery koto'], '/120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'banglish_spelling 9: wallet acy' => [['wallet acy'], '/Wallet/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'banglish_spelling 10: earbds ase' => [['earbds ase'], '/Earbuds/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'banglish_spelling 11: watar botle er dam' => [['watar botle er dam'], '/Water Bottle.{0,20}350/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'banglish_spelling 12: odar track korbo' => [['odar track korbo'], '/order|number/isu', '/can\'t make that change|didn\'t understand that/isu'],
]);

dataset('kb_bengali_spelling', [
    'bengali_spelling 1: ঘড়ির দাম কত' => [['ঘড়ির দাম কত'], '/Watch/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'bengali_spelling 2: ঘরির দাম কত' => [['ঘরির দাম কত'], '/Watch/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'bengali_spelling 3: ছাতা আসে' => [['ছাতা আসে'], '/Umbrella/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'bengali_spelling 4: ডেলিভারি চার্জ ঢাকার বাইরে' => [['ডেলিভারি চার্জ ঢাকার বাইরে'], '/120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'bengali_spelling 5: রিটার্ন পলিসি' => [['রিটার্ন পলিসি'], '/ফেরত|রিটার্ন|দিনের/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'bengali_spelling 6: ছাতার দাম কত' => [['ছাতার দাম কত'], '/Folding Umbrella/isu', '/can\'t make that change|didn\'t understand that/isu'],
]);

dataset('kb_combined_errors', [
    'combined_errors 1: shwo me wirelss earbds undr 2000' => [['shwo me wirelss earbds undr 2000'], '/Nova Earbuds/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'combined_errors 2: delvery chrge outsid dhaka' => [['delvery chrge outsid dhaka'], '/outside Dhaka City.{0,10}120/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'combined_errors 3: trck my odrer' => [['trck my odrer'], '/order number|ORD-|haven\'t|sign in/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'combined_errors 4: prcie of blutooth spekar' => [['prcie of blutooth spekar'], '/2,800/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'combined_errors 5: cheapst waterr bottle' => [['cheapst waterr bottle'], '/Water Bottle/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'combined_errors 6: retun polcy' => [['retun polcy'], '/Returns/isu', '/can\'t make that change|didn\'t understand that/isu'],
    'combined_errors 7: wat is d delivry charge insid dhaka' => [['wat is d delivry charge insid dhaka'], '/inside Dhaka City.{0,10}60/isu', '/can\'t make that change|didn\'t understand that/isu'],
]);

dataset('kb_context', [
    'price of the pro after nova earbuds' => [['show nova earbuds', 'prcie of the pro'], '/Pro.{0,40}3,200/isu', null],
    'black one then price' => [['running shoes', 'size 41', 'blak one', 'price'], '/Running Shoes|2,200/isu', '/not found|didn\'t understand/isu'],
    'battery lyfe follow-up' => [['smart watch', 'battery lyfe'], '/7 days/isu', null],
    'water resistnce follow-up' => [['smart watch', 'wather resistnce'], '/IP68/isu', null],
    'budget change with typo' => [['earbuds under 2000', 'no undr 1000'], '/1000|No product|Nothing/isu', null],
    'shirt variant typos' => [['show cotton tshirt', 'rd one', 'siez XL'], '/Red|XL/isu', null],
    'two typo\'d requests' => [['umbrela', 'dlivery charge'], '/60|120/isu', null],
]);

dataset('kb_false_positives', [
    'cancel noise is not cancel order' => [['cancel noise'], '/./isu', '/can\'t make that change|cancelled|Only pending/isu'],
    'what is the price does not become watch' => [['what is the price'], '/Which product|name/isu', '/Classic Watch|Smart Watch.{0,20}2,500/isu'],
    'price of what asks' => [['price of what'], '/Which product|name/isu', '/Smart Watch.{0,20}2,500/isu'],
    'classic stays classic' => [['clasic watch price'], '/Classic Watch.{0,20}900/isu', '/2,500/isu'],
    'pro stays pro' => [['nova earbuds pro price'], '/3,200/isu', '/1,800/isu'],
    'negation kept' => [['i dont want a bag'], '/./isu', '/1\\. \\[Backpack/isu'],
    'inside stays inside' => [['delivery insid dhaka'], '/inside Dhaka City.{0,10}60/isu', '/120/isu'],
    'another person\'s orders refused' => [['track order of my friend'], '/can\'t share/isu', '/ORD-/isu'],
    'budget is not widened' => [['earbuds under 1000'], '/No product|Nothing|none/isu', '/Nova Earbuds Pro|3,200/isu'],
    'return policy typo is not a return' => [['return polify'], '/Returns/isu', '/can\'t make that change/isu'],
    'return typo with held key' => [['return policccy'], '/Returns/isu', '/can\'t make that change/isu'],
    'a real word is not corrected into a shop word' => [['I want to start'], '/./isu', '/ Smart Watch/isu'],
    'prize is not price' => [['prize of smart watch'], '/./isu', '/ 2,500/isu'],
    'waterproof is not cut into words' => [['is the backpack waterproof'], '/Backpack/isu', '/water pro/isu'],
    'outside Dhaka rate never quoted for inside' => [['delivery charge inside dhka'], '/inside Dhaka City.{0,10}60|60.{0,40}120/isu', '/outside Dhaka City.{0,10}120$/isu'],
]);

foreach ([
    'kb_adjacent_keys' => 'understands a neighbouring-key slip',
    'kb_missing_letters' => 'understands a missing letter',
    'kb_extra_letters' => 'understands an extra letter',
    'kb_transposed' => 'understands swapped letters',
    'kb_held_keys' => 'understands a held key',
    'kb_missing_spaces' => 'understands run-together words',
    'kb_spacing_punctuation' => 'understands odd spacing and punctuation',
    'kb_abbreviations' => 'understands informal abbreviations',
    'kb_banglish_spelling' => 'understands Banglish spelling variants',
    'kb_bengali_spelling' => 'understands Bengali spelling variants',
    'kb_combined_errors' => 'understands several mistakes in one message',
    'kb_context' => 'understands typed follow-ups in context',
    'kb_false_positives' => 'never lets a correction change what the customer said',
] as $dataset => $title) {
    it($title, function (array $messages, string $expect, ?string $forbid) {
        kbCheck($messages, $expect, $forbid);
    })->with($dataset);
}

it('does not read a word that is a real English word as a typo of a shop word', function (string $word) {
    expect(InternalAiEnglishWords::has($word))->toBeTrue();

    kbShop();
    $rewritten = app(InternalAiUnderstanding::class)->rewrite(app(InternalAiLanguage::class)->normalize($word));

    expect($rewritten['text'])->toBe($word)->and($rewritten['corrected'])->toBe([]);
})->with(['start', 'prize', 'fresh', 'waterproof', 'friend']);

it('does not turn a Bengali word into a shop word that differs by a consonant', function (string $word) {
    kbShop();
    $rewritten = app(InternalAiUnderstanding::class)->rewrite($word);

    expect($rewritten['text'])->not->toContain('umbrella')->not->toContain('clothing')->not->toContain('price');
})->with(['ছাত্র', 'গান', 'দরজা']);

it('splits only whole known words and leaves real or unknown long words alone', function (string $token, string $expected) {
    kbShop();

    expect(app(InternalAiUnderstanding::class)->rewrite($token)['text'])->toBe($expected);
})->with([
    ['trackmyorder', 'track my order'],
    ['showmeproducts', 'show me products'],
    ['waterproof', 'waterproof'],
    ['motherboard', 'motherboard'],
    ['xqzvbnmklpqwerty', 'xqzvbnmklpqwerty'],
]);

it('answers a very long run-together token without delay or error', function () {
    kbShop();
    $started = microtime(true);
    $reply = kbSay([str_repeat('trackmyorder', 5)]);

    expect($reply)->not->toBe('')->and(microtime(true) - $started)->toBeLessThan(3.0);
});

it('asks which product instead of guessing when autocorrect swaps in a different word', function (string $message) {
    kbShop();

    expect(kbSay([$message]))->toMatch('/Which product|name|didn.t understand/isu')->not->toContain('Smart Watch');
})->with(['what is the price', 'price of what']);

it('still refuses another person\'s orders when the request is misspelt', function (string $message) {
    kbShop();

    expect(kbSay([$message]))->toMatch("/can't share other people's details/iu")->not->toContain('ORD-');
})->with(['track order of my frend', 'orders of my brothr', 'show the ordrs of my mothr', 'status of my sistr order', 'my freind order status']);

dataset('kb_round2', [
    // 1. A command verb and a price word both misspelt around a product that is typed correctly.
    'misspelt show and price around a named product' => [['pls shw Leather Wallet prce'], '/Leather Wallet.{0,20}750/isu', null],
    'misspelt show only' => [['shw Leather Wallet'], '/Leather Wallet.{0,20}750/isu', null],
    'two slips and a misspelt product are still asked about' => [['pls shw wlt prce'], '/./su', '/Leather Wallet.{0,20}750/isu'],
    // 2. An option typed short is read only as an option of what is on screen.
    'short colour read as the colour on screen' => [['show cotton tshirt', 'rd one'], '/red only/isu', '/blue/isu'],
    'colour with a swapped letter' => [['show cotton tshirt', 'bule one'], '/blue only/isu', '/Red:/isu'],
    'colour the product does not come in is not guessed' => [['show cotton tshirt', 'gren one'], '/didn.t understand|could not find/isu', '/green only/isu'],
    'a real word is not turned into a colour' => [['show cotton tshirt', 'rod one'], '/didn.t understand|could not find/isu', '/red only/isu'],
    'no product on screen means no colour is assumed' => [['rd one'], '/didn.t understand|could not find|Which/isu', '/red only|T-Shirt/isu'],
    'product without that option' => [['show leather wallet', 'rd one'], '/didn.t understand|could not find|Which/isu', '/red only/isu'],
    // 4. A question word where a product name belongs is asked about, never answered with the product on screen.
    'price of what asks which product' => [['smart watch', 'price of what'], '/Which product/isu', '/Smart Watch.{0,20}2,500/isu'],
    'stock of which asks which product' => [['smart watch', 'stock of which'], '/Which product/isu', '/Smart Watch.{0,20}2,500/isu'],
    'what is the price after a product is the product shown' => [['smart watch', 'what is the price'], '/Smart Watch.{0,20}2,500/isu', null],
    'what is the price with nothing shown asks' => [['what is the price'], '/Which product/isu', '/2,500/isu'],
    // 5. A product the shop does not sell is not answered with the category from the last list.
    'unknown product after a list keeps no old category' => [['show folding umbrella', 'laptop under 2000'], '/could not find/isu', '/umbrella options/isu'],
    'another unknown product word after a list' => [['show folding umbrella', 'drone under 2000'], '/could not find/isu', '/umbrella options/isu'],
    'a real narrowing keeps the category' => [['show watches', 'under 1000'], '/Classic Watch/isu', '/Smart Watch.{0,20}2,500/isu'],
    'a filler word does not stop a narrowing' => [['show watches', 'actually under 1000'], '/Classic Watch/isu', '/Smart Watch.{0,20}2,500/isu'],
    // 3. Bengali spelling slips: one vowel sign or letter dropped, added, doubled or swapped.
    'Bengali watch with a dropped vowel sign' => [['ঘড়র দাম কত'], '/Watch/isu', '/could not find|পাইনি/isu'],
    'Bengali watch without the nukta' => [['ঘডির দাম কত'], '/Watch/isu', '/পাইনি/isu'],
    'Bengali umbrella with a dropped vowel sign' => [['ছতা দেখান'], '/Umbrella/isu', '/পাইনি/isu'],
    'Bengali umbrella with a doubled letter' => [['একটা ছছাতা দেখান'], '/Umbrella/isu', '/পাইনি/isu'],
    'Bengali delivery with a dropped vowel sign' => [['ডেলিভরি চার্জ কত'], '/৳60|৳120/isu', '/পাইনি/isu'],
    'Bengali delivery with a dropped consonant' => [['ডেিভারি চার্জ কত'], '/৳60|৳120/isu', '/পাইনি/isu'],
    'Bengali smart watch is not turned into a skirt' => [['স্মার্ট ঘড়ির ব্যাটারি কত'], '/7 days|৭|Smart Watch/isu', '/clothing|skirt|স্কার্ট/isu'],
    'Bengali T-shirt' => [['টি-শার্ট আছে'], '/T-Shirt/isu', '/পাইনি/isu'],
]);

it('handles the round-two typing cases without guessing', function (array $messages, string $expect, ?string $forbid) {
    kbCheck($messages, $expect, $forbid);
})->with('kb_round2');

it('reads a Bengali spelling slip only as the single known word it is one edit from', function (string $typed, ?string $expected) {
    $prepared = InternalAiBengali::prepare(['ঘড়ি', 'ছাতা', 'ডেলিভারি', 'ডেলিভারী', 'স্কার্ট', 'বোতল', 'স্টক']);

    expect(InternalAiBengali::nearest($typed, $prepared))->toBe($expected);
})->with([
    'dropped vowel sign' => ['ঘড়র', 'ঘড়ি'],
    'dropped nukta' => ['ঘডি', 'ঘড়ি'],
    'dropped vowel' => ['ছতা', 'ছাতা'],
    'doubled letter' => ['ছছাতা', 'ছাতা'],
    'two listed spellings are one word' => ['ডেলিভরি', 'ডেলিভারি'],
    'a different consonant is a different word' => ['স্মার্ট', null],
    'a short real word is not made into a longer one' => ['বোল', null],
    'two letters is too little to go on' => ['ছা', null],
    'an unrelated word' => ['কলম', null],
    'a listed word with a case ending is already right' => ['স্টকে', null],
    'the listed word itself is already right' => ['ছাতা', null],
]);

it('does not let a question word borrow the product on screen but still answers a follow-up', function () {
    kbShop();

    expect(kbSay(['cotton tshirt', 'price of what']))->toContain('Which product')
        ->and(kbSay(['price of the pro']))->not->toContain('Which product');
});

it('finds a product the shop sells when the question about it is in Bengali', function (string $message, string $expect) {
    kbCheck([$message], $expect, '/পাইনি|could not find/isu');
})->with([
    'English product name with Bengali availability' => ['backpack আছে', '/Backpack/isu'],
    'wallet' => ['wallet আছে', '/Leather Wallet/isu'],
    'hyphenated product' => ['t-shirt আছে', '/T-Shirt/isu'],
    'full product name' => ['Cotton T-Shirt আছে', '/T-Shirt/isu'],
    'Bengali spelling of the hyphenated product' => ['টি-শার্ট আছে', '/T-Shirt/isu'],
]);
