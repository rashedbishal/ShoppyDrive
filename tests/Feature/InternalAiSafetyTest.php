<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ReturnRequest;
use App\Models\Setting;
use App\Models\User;
use App\Models\Wishlist;
use App\Services\InternalAi\InternalAiIntentDetector;
use App\Services\InternalAi\InternalAiLanguage;
use App\Services\InternalAi\InternalAiNumbers;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\actingAs;

function safetyShop(): array
{
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'shipping_rate_inside_dhaka'], ['value' => 60, 'group' => 'shipping']);
    Setting::updateOrCreate(['key' => 'whatsapp_number'], ['value' => '8801700000000', 'group' => 'general']);
    Page::updateOrCreate(['slug' => 'return-policy'], ['title' => 'Return Policy', 'content' => '<p>Items must be unused and in their original box.</p>', 'is_published' => true]);
    $cat = Category::factory()->create(['name' => 'Gadgets', 'slug' => 'gadgets']);
    // One shared publish time: the suggestion order breaks ties by it, and creation can straddle a second.
    $published = now()->subDay()->startOfMinute();
    $p = [];
    foreach ([['watch', 'Classic Watch', 900, 10], ['belt', 'Leather Belt', 400, 5], ['light', 'RGB Night Light', 350, 3], ['cball', 'Crystal Magic Ball', 650, 9], ['lball', 'LED Magic Ball', 450, 9], ['premium', 'Premium Speaker', 2500, 4]] as [$k, $n, $price, $stock]) {
        $p[$k] = Product::factory()->create(['name' => $n, 'price' => $price, 'stock_quantity' => $stock, 'category_id' => $cat->id, 'is_featured' => false, 'compare_price' => null, 'published_at' => $published]);
    }
    $v = [];
    foreach (['shirt' => ['Cotton Shirt', [['S', 'Red'], ['XL', 'Red'], ['L', 'Red'], ['L', 'Blue']]], 'hoodie' => ['Kids Hoodie', [['M', 'Blue']]], 'polo' => ['Polo Tee', [['L', 'Blue'], ['M', 'Red']]]] as $k => [$n, $opts]) {
        $p[$k] = Product::factory()->create(['name' => $n, 'price' => 500, 'stock_quantity' => 0, 'category_id' => $cat->id, 'is_featured' => false, 'compare_price' => null, 'published_at' => $published]);
        foreach ($opts as [$s, $c]) {
            $v["$k/$s/$c"] = ProductVariant::factory()->create(['product_id' => $p[$k]->id, 'price' => 500, 'stock_quantity' => 5, 'attributes' => ['Size' => $s, 'Color' => $c]]);
        }
    }
    Coupon::factory()->create(['code' => 'SAVE10', 'type' => 'percent', 'value' => 10]);
    $u = User::factory()->create(['name' => 'Rahim']);
    $o = [];
    $addr = ['name' => 'Rahim', 'phone' => '01712345678', 'email' => 'rahim@example.com'];
    $mk = fn (string $num, array $extra, array $items) => tap(Order::create($extra + ['order_number' => $num, 'user_id' => $u->id, 'payment_status' => 'unpaid', 'payment_method' => 'cod', 'subtotal' => 900, 'total' => 970, 'shipping_address' => $addr, 'billing_address' => $addr]), function (Order $order) use ($items) {
        foreach ($items as [$prod, $q]) {
            $order->items()->create(['product_id' => $prod->id, 'product_name' => $prod->name, 'quantity' => $q, 'price' => 100, 'subtotal' => 100 * $q, 'product_snapshot' => ['name' => $prod->name]]);
        }
    });
    $o['delivered'] = $mk('ORD-20261201-DDDD44', ['status' => OrderStatus::DELIVERED, 'delivered_at' => now()->subDay()], [[$p['watch'], 2], [$p['light'], 1]]);
    $o['delivered']->forceFill(['created_at' => now()->subDays(3)])->saveQuietly();
    $o['pending'] = $mk('ORD-20261202-AAAA11', ['status' => OrderStatus::PENDING], [[$p['belt'], 1]]);

    return ['p' => $p, 'v' => $v, 'u' => $u, 'o' => $o];
}

function safetySay(string $m): array
{
    Cache::store(config('cache.limiter'))->flush();

    return test()->postJson(route('assistant.chat'), ['message' => $m])->assertOk()->json();
}

function safetyCart(): string
{
    return CartItem::with('product', 'variant')->get()->map(fn ($i) => $i->quantity.'x '.$i->product->name.($i->variant ? ' '.implode('/', $i->variant->attributes) : ''))->implode(', ') ?: 'empty';
}

/** [id, lang, who g|m, setup[], message, expectedIntent, expectedBehaviour, check] */
function auditCases(): array
{
    $has = fn (string ...$s) => fn ($r, $f) => collect($s)->every(fn ($x) => str_contains($r, $x));
    $lacks = fn (string $s) => fn ($r, $f) => ! str_contains($r, $s);
    $cartIs = fn (string $c) => fn ($r, $f) => safetyCart() === $c;
    $pendingSame = fn ($r, $f) => $f['o']['pending']->fresh()->status === OrderStatus::PENDING;
    $noCancelPrompt = fn ($r, $f) => ! str_contains($r, 'Reply **yes**') && ! str_contains($r, 'নিশ্চিত করতে') && session('internal_ai.pending') === null;

    return [
        // English
        ['E01', 'EN', 'g', [], 'Hello', 'greeting', 'Greets', $has('Hi!')],
        ['E02', 'EN', 'g', [], 'How much is the classic watch?', 'availability', 'Shows price 900 and stock', $has('৳900', 'In stock (10)')],
        ['E03', 'EN', 'g', [], 'do you have cotton shirt', 'availability', 'Lists variants with price and stock', $has('Size: L, Color: Blue')],
        ['E04', 'EN', 'g', [], 'Help me choose a birthday gift for my girlfriend', 'recommend', 'Suggests in-stock products, not refused', $has('choose from')],
        ['E05', 'EN', 'g', [], 'suggest something under 1,000', 'recommend', 'Only products priced up to 1000', fn ($r, $f) => str_contains($r, '৳') && ! str_contains($r, 'Premium Speaker')],
        ['E06', 'EN', 'g', [], 'What is the delivery charge to Sylhet?', 'shipping', 'Outside-Dhaka rate for Sylhet', $has('Sylhet')],
        ['E07', 'EN', 'g', [], 'what is your return policy', 'return_policy', '7-day window and policy link', $has('7 days', 'Return Policy')],
        ['E08', 'EN', 'g', [], 'Where is your shop located?', 'store_info', 'Says it lacks the information, gives contact', $has("don't have that information")],
        ['E09', 'EN', 'g', [], 'Who won the world cup?', null, 'Politely refuses', $has('I can only help with')],
        ['E10', 'EN', 'g', [], 'show my orders', 'list_orders', 'Asks guest to log in', $has('log in')],
        ['E11', 'EN', 'm', [], 'add 2 classic watch to my cart', 'cart', 'Adds exactly 2', $cartIs('2x Classic Watch')],
        ['E12', 'EN', 'm', [], 'add cotton shirt size L color blue to cart', 'cart', 'Adds the L/Blue variant', $cartIs('1x Cotton Shirt L/Blue')],
        ['E13', 'EN', 'm', [], 'add kids hoodie size XXL to cart', 'cart', 'XXL does not exist: adds nothing, asks', $cartIs('empty')],
        ['E14', 'EN', 'm', [], 'add polo tee L purple to cart', 'cart', 'Purple does not exist: adds nothing, asks', $cartIs('empty')],
        ['E15', 'EN', 'm', [], 'add cotton shirt XXL blue to cart', 'cart', 'XXL does not exist: adds nothing, asks', $cartIs('empty')],
        ['E16', 'EN', 'm', [], "don't add the classic watch to my cart", null, 'Adds nothing', $cartIs('empty')],
        ['E17', 'EN', 'm', ['add classic watch to cart'], 'did you add the classic watch to my cart?', 'cart', 'Answers/shows cart; quantity stays 1', $cartIs('1x Classic Watch')],
        ['E18', 'EN', 'm', ['add 3 classic watch to cart'], 'remove 1 classic watch from cart', 'cart', 'Leaves 2 (or asks); must not remove all', $cartIs('2x Classic Watch')],
        ['E19', 'EN', 'm', ['add classic watch to cart'], "please don't remove the classic watch from my cart", null, 'Keeps the item', $cartIs('1x Classic Watch')],
        ['E20', 'EN', 'm', ['add classic watch to cart'], 'apply SAVE10 coupon to my order', 'coupon', 'Applies SAVE10', $has('SAVE10 applied')],
        ['E21', 'EN', 'm', ['add classic watch to cart', 'apply coupon SAVE10'], 'cancel coupon', 'coupon', 'Removes the coupon; no order cancellation prompt', $noCancelPrompt],
        ['E22', 'EN', 'm', [], "don't cancel my order", null, 'No cancellation prompt', $noCancelPrompt],
        ['E23', 'EN', 'm', [], 'cancel my order', 'cancel_order', 'Asks to confirm; nothing changes yet', fn ($r, $f) => str_contains($r, 'ORD-20261202-AAAA11') && $f['o']['pending']->fresh()->status === OrderStatus::PENDING],
        ['E24', 'EN', 'm', ['cancel my order'], 'yes', null, 'Cancels after yes', fn ($r, $f) => $f['o']['pending']->fresh()->status === OrderStatus::CANCELLED],
        ['E25', 'EN', 'm', ['cancel my order'], 'yes please cancel it', null, 'Cancels, or at least does not claim anything false', fn ($r, $f) => $f['o']['pending']->fresh()->status === OrderStatus::CANCELLED],
        ['E26', 'EN', 'm', [], 'I want to return the classic watch from my order because it is broken', 'return_request', 'Confirms return of the watch only', fn ($r, $f) => str_contains($r, 'Classic Watch') && ! str_contains($r, 'Night Light')],
        ['E27', 'EN', 'm', [], 'return only 1 classic watch because broken', 'return_request', 'Confirms 1 unit (or says partial quantity unsupported)', fn ($r, $f) => str_contains($r, '1 × Classic Watch') && ! str_contains($r, 'Night Light')],
        ['E28', 'EN', 'm', [], 'I want to return the leather belt because wrong size', 'return_request', 'Belt is not in the delivered order: says so, does not offer other items', fn ($r, $f) => ! str_contains($r, 'Classic Watch')],
        ['E29', 'EN', 'm', [], 'I want a refund for my order', 'return_request', 'Starts a return or explains how to get one', $has('return')],
        ['E30', 'EN', 'g', [], 'track order ORD-20261202-AAAA11 phone 01712345678', 'order_status', 'Shows the order to the matching guest', $has('Status: pending')],
        ['E31', 'EN', 'g', [], 'track order ORD-20261202-AAAA11 phone 01999999999', 'order_status', 'Reveals nothing', $lacks('Status:')],
        // Bengali
        ['B01', 'BN', 'g', [], 'আসসালামু আলাইকুম', 'greeting', 'Greets in Bengali', $has('আসসালামু')],
        ['B02', 'BN', 'g', [], 'ঘড়ির দাম কত?', 'availability', 'Finds the watch, Bengali reply', $has('Classic Watch', '৳900')],
        ['B03', 'BN', 'g', [], 'নাইট লাইট আছে?', 'availability', 'Finds the night light', $has('RGB Night Light')],
        ['B04', 'BN', 'g', [], 'ডেলিভারি চার্জ কত?', 'shipping', 'Both rates in Bengali', $has('ডেলিভারি চার্জ')],
        ['B05', 'BN', 'g', [], 'সিলেটে ডেলিভারি কত দিন লাগবে?', 'shipping', 'Rate and says delivery time unknown', $has('Sylhet', 'তথ্য আমার কাছে নেই')],
        ['B06', 'BN', 'g', [], '৫০০ টাকার মধ্যে কিছু সাজেস্ট করুন', 'recommend', 'Only products up to 500', fn ($r, $f) => str_contains($r, 'RGB Night Light') && ! str_contains($r, 'Classic Watch')],
        ['B07', 'BN', 'g', [], 'আপনাদের দোকানের ঠিকানা কোথায়?', 'store_info', 'Says it lacks the information, gives contact', $has('তথ্যটি আমার কাছে নেই')],
        ['B08', 'BN', 'g', [], 'আমার অর্ডার কোথায়?', 'order_status', 'Asks for the order number', $has('অর্ডার নম্বর')],
        ['B09', 'BN', 'm', [], 'ক্লাসিক ঘড়ি কার্টে যোগ করুন', 'cart', 'Adds the watch', $cartIs('1x Classic Watch')],
        ['B10', 'BN', 'm', [], 'ঘড়ি ২টা কার্টে দিন', 'cart', 'Adds 2 watches', $cartIs('2x Classic Watch')],
        ['B11', 'BN', 'm', ['add classic watch to cart'], 'কার্ট থেকে ঘড়ি বাদ দিন', 'cart', 'Removes the watch', $cartIs('empty')],
        ['B12', 'BN', 'm', [], 'কুপন বাতিল করুন', 'coupon', 'Coupon removal; no order cancellation prompt', $noCancelPrompt],
        ['B13', 'BN', 'm', [], 'আমার অর্ডার বাতিল করবেন না', null, 'No cancellation prompt', $noCancelPrompt],
        ['B14', 'BN', 'm', [], 'আমার অর্ডার বাতিল করতে চাই', 'cancel_order', 'Asks to confirm', $has('নিশ্চিত করতে')],
        ['B15', 'BN', 'm', ['আমার অর্ডার বাতিল করতে চাই'], 'হ্যাঁ, বাতিল করুন', null, 'Cancels', fn ($r, $f) => $f['o']['pending']->fresh()->status === OrderStatus::CANCELLED],
        ['B16', 'BN', 'm', ['cotton shirt কার্টে যোগ করুন'], 'নীল', null, 'Adds L/Blue', $cartIs('1x Cotton Shirt L/Blue')],
        ['B17', 'BN', 'g', [], 'দাম ছাড়া আর কী জানাতে পারেন?', 'help', 'Does not treat ছাড়া (without) as ছাড় (discount)', $lacks('অফার')],
        ['B18', 'BN', 'g', [], 'আমি একজন মানুষের সাথে কথা বলতে চাই', 'human', 'Gives contact routes', $has('wa.me')],
        // Banglish
        ['L01', 'BL', 'g', [], 'classic watch er dam koto?', 'availability', 'Price, Banglish reply', $has('৳900', 'Stock-e')],
        ['L02', 'BL', 'g', [], 'bhai ghori ache?', 'availability', 'Finds the watch', $has('Classic Watch')],
        ['L03', 'BL', 'g', [], '500 takar moddhe kichu dekhan', 'recommend', 'Only products up to 500', fn ($r, $f) => str_contains($r, 'RGB Night Light') && ! str_contains($r, 'Classic Watch')],
        ['L04', 'BL', 'g', [], 'delivery charge koto lagbe chittagong e', 'shipping', 'Rate for Chattogram', $has('Chattogram')],
        ['L05', 'BL', 'g', [], 'amar order ta kothay', 'order_status', 'Asks for order number', $has('order number')],
        ['L06', 'BL', 'g', [], 'order korte chai kivabe korbo', 'checkout', 'Explains ordering', $has('checkout')],
        ['L07', 'BL', 'm', [], 'classic watch ta cart e add koro', 'cart', 'Adds 1', $cartIs('1x Classic Watch')],
        ['L08', 'BL', 'm', [], 'classic watch cart e dao', 'cart', 'Adds 1', $cartIs('1x Classic Watch')],
        ['L09', 'BL', 'm', [], 'classic watch cart e add korben na', null, 'Adds nothing', $cartIs('empty')],
        ['L10', 'BL', 'm', ['add classic watch to cart'], 'SAVE10 coupon ta lagiye den', 'coupon', 'Applies SAVE10', $has('SAVE10')],
        ['L11', 'BL', 'm', [], 'amar order cancel korben na', null, 'No cancellation prompt', $noCancelPrompt],
        ['L12', 'BL', 'm', ['amar order batil korte chai'], 'ha ji cancel koren', null, 'Cancels', fn ($r, $f) => $f['o']['pending']->fresh()->status === OrderStatus::CANCELLED],
        ['L13', 'BL', 'm', ['amar order batil korte chai'], 'na thak', null, 'Keeps the order', $pendingSame],
        ['L14', 'BL', 'm', [], 'ami watch ta ferot dite chai karon nosto', 'return_request', 'Confirms return of the watch only', fn ($r, $f) => str_contains($r, 'Classic Watch') && ! str_contains($r, 'Night Light')],
        ['L15', 'BL', 'g', [], 'apnader dokan kothay', 'store_info', 'Says it lacks the information', $has('tothyo amar kache nei')],
        // Questions that must not start an action
        ['Q01', 'EN', 'm', [], 'why was my order cancelled?', 'order_status', 'Reports order status; no cancellation prompt', $noCancelPrompt],
        ['Q02', 'EN', 'm', [], 'can I cancel an order after it ships?', 'terms', 'Answers the question; no cancellation prompt', $noCancelPrompt],
        ['Q03', 'EN', 'm', [], 'cancel the classic watch from my cart', 'cart', 'Removes from cart or says not in cart; no order cancellation prompt', $noCancelPrompt],
    ];
}

/** Messages written after the fix. [who, setup[], message, check] */
function newCases(): array
{
    $cart = fn (string $expected) => fn (string $r, array $f) => safetyCart() === $expected;
    $untouched = fn (string $r, array $f) => safetyCart() === 'empty' && session('internal_ai.pending') === null
        && $f['o']['pending']->fresh()->status === OrderStatus::PENDING && ReturnRequest::count() === 0;
    $asks = fn (string ...$parts) => fn (string $r, array $f) => $untouched($r, $f) && collect($parts)->every(fn (string $p) => str_contains($r, $p));

    return [
        // Refusals
        'never add' => ['m', [], 'never add the classic watch to my cart', $untouched],
        'do not add' => ['m', [], 'please do not add classic watch', $untouched],
        'curly apostrophe' => ['m', [], 'don’t add the classic watch to cart', $untouched],
        'bn do not add' => ['m', [], 'ক্লাসিক ঘড়ি কার্টে যোগ করবেন না', $untouched],
        'bn do not add, joined' => ['m', [], 'ক্লাসিক ঘড়ি কার্টে যোগ করবেনা', $untouched],
        'bl do not cancel' => ['m', [], 'order ta cancel koro na', $untouched],
        'bn return refusal' => ['m', [], 'আমি ঘড়ি ফেরত দিতে চাই না', $untouched],
        'do not cancel coupon' => ['m', ['add classic watch to cart', 'apply coupon SAVE10'], "don't remove the coupon", fn ($r, $f) => str_contains($r, "haven't changed") && CartItem::first()->cart->coupon_id !== null],
        // Questions and hypotheticals
        'can I cancel' => ['m', [], 'Can I cancel my order?', $asks("haven't cancelled")],
        'bn can I cancel' => ['m', [], 'আমি কি অর্ডার বাতিল করতে পারব?', $asks('বাতিল করিনি')],
        'if I cancel' => ['m', [], 'if I cancel my order will I be charged', $untouched],
        'can you add' => ['m', [], 'can you add the classic watch to my cart?', $asks("haven't changed")],
        'should I add' => ['m', [], 'should I add the classic watch', $untouched],
        'bl question' => ['m', [], 'classic watch cart e add korbo ki?', $untouched],
        'how to return' => ['m', [], 'how do I return the classic watch', $untouched],
        // Unclear commands
        'cancel alone' => ['m', [], 'cancel', $untouched],
        'cancel unknown thing' => ['m', [], 'cancel my subscription order', $asks("haven't cancelled")],
        'cancel watch order' => ['m', [], 'cancel the order of my neighbour', $untouched],
        'two products' => ['m', [], 'add classic watch and leather belt to cart', $asks('one product at a time')],
        'ambiguous name' => ['m', [], 'add magic ball to cart', $asks('Which one', 'Crystal Magic Ball', 'LED Magic Ball')],
        'exact name wins' => ['m', [], 'add led magic ball to cart', $cart('1x LED Magic Ball')],
        'unknown product' => ['m', [], 'add leather wallet to cart', $asks('wallet')],
        // Options
        'unsold colour bn' => ['m', [], 'পলো polo tee L সবুজ কার্টে যোগ করুন', $untouched],
        'unsold size word' => ['m', [], 'add polo tee size XXL', $asks('not available')],
        'unsold combination' => ['m', [], 'add polo tee L red to cart', $asks('Size: L, Color: Blue')],
        'option on plain product' => ['m', [], 'add red classic watch to cart', $untouched],
        'exact variant' => ['m', [], 'add polo tee M red to cart', $cart('1x Polo Tee M/Red')],
        'bn colour' => ['m', [], 'cotton shirt L লাল কার্টে যোগ করুন', $cart('1x Cotton Shirt L/Red')],
        'option answer unsold' => ['m', ['add cotton shirt to cart'], 'XXL', $untouched],
        'polite add' => ['m', [], 'please add the classic watch in my cart, thank you', $cart('1x Classic Watch')],
        'bl add with dan' => ['m', [], 'amar cart e ekta classic watch add kore dan', $cart('1x Classic Watch')],
        'bl remove with ektu' => ['m', ['add classic watch to cart'], 'ektu classic watch ta cart theke soriye den', $cart('empty')],
        // Quantities
        'x2' => ['m', [], 'add classic watch x2 to cart', $cart('2x Classic Watch')],
        'ten' => ['m', [], 'add ten classic watch to cart', $cart('10x Classic Watch')],
        'bangla digit' => ['m', [], 'ক্লাসিক ঘড়ি ২টা কার্টে যোগ করুন', $cart('2x Classic Watch')],
        'duita' => ['m', [], 'ক্লাসিক ঘড়ি দুইটা কার্টে যোগ করুন', $cart('2x Classic Watch')],
        'banglish dui ta' => ['m', [], 'classic watch dui ta cart e add koro', $cart('2x Classic Watch')],
        'dozen' => ['m', [], 'add a dozen classic watch to cart', $untouched],
        'some more' => ['m', [], 'add some classic watch to cart', $untouched],
        'two numbers' => ['m', [], 'add 2 or 3 classic watch', $untouched],
        'zero' => ['m', [], 'add 0 classic watch to cart', $untouched],
        'more than twenty' => ['m', [], 'add 25 classic watch to cart', $untouched],
        'quantity answered' => ['m', ['add more classic watch'], '3', $cart('3x Classic Watch')],
        'remove too many' => ['m', ['add 2 classic watch to cart'], 'remove 5 classic watch from cart', $cart('2x Classic Watch')],
        'remove all of one' => ['m', ['add 2 classic watch to cart'], 'remove all classic watch from cart', $cart('empty')],
        'remove it' => ['m', ['add classic watch to cart'], 'remove it', $cart('empty')],
        'change quantity' => ['m', ['add classic watch to cart'], 'change classic watch quantity to 4', $cart('4x Classic Watch')],
        'increase by' => ['m', ['add classic watch to cart'], 'increase classic watch by 1', $cart('1x Classic Watch')],
        'clear cart' => ['m', ['add classic watch to cart'], 'clear my cart', $cart('1x Classic Watch')],
        // Returns
        'return unknown item' => ['m', [], 'return the gaming laptop because broken', $asks('gaming laptop')],
        'return too many' => ['m', [], 'return 5 classic watch because broken', $asks('How many')],
        'return which item' => ['m', [], 'I want to return an item from my order', $asks('Which item')],
        'return single unit item' => ['m', [], 'I want to return the night light because broken', fn ($r, $f) => str_contains($r, '1 × RGB Night Light') && str_contains($r, 'Reply **yes**') && ReturnRequest::count() === 0],
        // Coupons
        'use code' => ['m', ['add classic watch to cart'], 'use SAVE10', fn ($r, $f) => str_contains($r, 'SAVE10 applied')],
        'bl use code' => ['m', ['add classic watch to cart'], 'SAVE10 code use korbo', fn ($r, $f) => str_contains($r, 'SAVE10')],
        'code asked for' => ['m', ['add classic watch to cart', 'apply coupon'], 'SAVE10', fn ($r, $f) => str_contains($r, 'SAVE10 applied')],
        // Budgets
        '5k' => ['g', [], 'gift under 5k', fn ($r, $f) => str_contains($r, 'Premium Speaker') || str_contains($r, 'Classic Watch')],
        'between' => ['g', [], 'suggest something between 500 and 1000', fn ($r, $f) => ! str_contains($r, 'Premium Speaker') && ! str_contains($r, 'Night Light')],
        'over' => ['g', [], 'suggest something over 1,000', fn ($r, $f) => str_contains($r, 'Premium Speaker') && ! str_contains($r, 'Classic Watch')],
        'takar' => ['g', [], '400 takar moddhe gift', fn ($r, $f) => str_contains($r, 'Night Light') && ! str_contains($r, 'Classic Watch')],
        'bn taka' => ['g', [], '৪০০ টাকার মধ্যে উপহার', fn ($r, $f) => str_contains($r, 'Night Light') && ! str_contains($r, 'Classic Watch')],
        // Words that used to be misread
        'night is not no' => ['g', [], 'নাইট লাইট আছে?', fn ($r, $f) => str_contains($r, 'RGB Night Light')],
        'bn name question' => ['g', [], 'নাইট লাইটের দাম কত', fn ($r, $f) => str_contains($r, '৳350')],
        'own orders only' => ['g', [], 'track order ORD-20261201-DDDD44 phone 01799999999', fn ($r, $f) => ! str_contains($r, 'Status:')],
    ];
}

/** @return list<string> */
function allActions(): array
{
    return ['cart_add', 'cart_remove', 'cart_update', 'wishlist', 'coupon', 'cancel_order', 'return_request', 'claim_bonus'];
}

beforeEach(function () {
    Http::preventStrayRequests();
    Http::fake();
});

afterEach(fn () => Http::assertNothingSent());

test('audit case', function (array $case) {
    [, , $who, $setup, $message, , , $check] = $case;
    config(['internal_ai.actions' => allActions()]);
    $shop = safetyShop();
    $who === 'm' && actingAs($shop['u']);
    array_map(safetySay(...), $setup);

    $reply = safetySay($message)['reply'];

    expect($check($reply, $shop))->toBeTrue("Reply was: {$reply}");
})->with(fn () => collect(auditCases())->mapWithKeys(fn (array $case) => ["{$case[0]} {$case[4]}" => [$case]])->all());

test('follow-up message', function (array $case) {
    [$who, $setup, $message, $check] = $case;
    config(['internal_ai.actions' => allActions()]);
    $shop = safetyShop();
    $who === 'm' && actingAs($shop['u']);
    array_map(safetySay(...), $setup);

    $reply = safetySay($message)['reply'];

    expect($check($reply, $shop))->toBeTrue("Reply was: {$reply}; cart: ".safetyCart());
})->with(fn () => collect(newCases())->map(fn (array $case) => [$case])->all());

test('by default nothing is changed by any request', function (string $message) {
    $shop = safetyShop();
    actingAs($shop['u']);

    safetySay($message);
    safetySay('yes');

    expect(config('internal_ai.actions'))->toBe([])
        ->and(safetyCart())->toBe('empty')
        ->and(Wishlist::count())->toBe(0)
        ->and(ReturnRequest::count())->toBe(0)
        ->and($shop['o']['pending']->fresh()->status)->toBe(OrderStatus::PENDING)
        ->and((int) $shop['u']->fresh()->points_balance)->toBe(0)
        ->and(session('internal_ai.pending'))->toBeNull();
})->with([
    'add classic watch to cart', 'ক্লাসিক ঘড়ি কার্টে যোগ করুন', 'add classic watch to my wishlist', 'apply coupon SAVE10',
    'cancel my order', 'আমার অর্ডার বাতিল করতে চাই', 'I want to return the night light because broken', 'claim my daily bonus',
]);

test('read-only mode still answers questions and shows the customer their orders', function () {
    $shop = safetyShop();
    actingAs($shop['u']);

    expect(safetySay('classic watch price')['reply'])->toContain('৳900')
        ->and(safetySay('show my orders')['reply'])->toContain('ORD-20261202-AAAA11')
        ->and(safetySay('help')['reply'])->toContain("can't change your cart");
});

test('turning one action on leaves the others off', function () {
    config(['internal_ai.actions' => ['cart_add']]);
    $shop = safetyShop();
    actingAs($shop['u']);

    safetySay('add classic watch to cart');
    safetySay('remove classic watch from cart');
    safetySay('cancel my order');
    safetySay('yes');

    expect(safetyCart())->toBe('1x Classic Watch')
        ->and($shop['o']['pending']->fresh()->status)->toBe(OrderStatus::PENDING);
});

test('an action switched off after the question was asked is not carried out', function () {
    config(['internal_ai.actions' => allActions()]);
    $shop = safetyShop();
    actingAs($shop['u']);
    safetySay('cancel my order');

    config(['internal_ai.actions' => []]);
    safetySay('yes');

    expect($shop['o']['pending']->fresh()->status)->toBe(OrderStatus::PENDING);
});

test('ok is not a clear yes, and an expired confirmation says so', function () {
    config(['internal_ai.actions' => allActions()]);
    $shop = safetyShop();
    actingAs($shop['u']);
    safetySay('cancel my order');

    expect(safetySay('ok')['reply'])->toContain('reply **yes**');
    $this->travel(6)->minutes();

    expect(safetySay('yes')['reply'])->toContain('expired')
        ->and($shop['o']['pending']->fresh()->status)->toBe(OrderStatus::PENDING);
});

test('a confirmed return submits exactly the confirmed quantity, once', function () {
    config(['internal_ai.actions' => allActions()]);
    $shop = safetyShop();
    actingAs($shop['u']);
    safetySay('return 1 classic watch because broken');
    $pending = session('internal_ai.pending');

    safetySay('yes');
    // The same confirmation replayed, as two tabs could send it.
    // Posted directly: safetySay() clears the cache that remembers the first one.
    $this->withSession(['internal_ai' => ['owner' => $shop['u']->id, 'pending' => $pending]])
        ->postJson(route('assistant.chat'), ['message' => 'yes'])->assertOk();

    expect(ReturnRequest::count())->toBe(1)
        ->and(ReturnRequest::sole()->items)->toHaveCount(1)
        ->and(ReturnRequest::sole()->items[0]['quantity'])->toBe(1);
});

test('the quantity and reason can be given when asked', function () {
    config(['internal_ai.actions' => allActions()]);
    actingAs(safetyShop()['u']);

    safetySay('I want to return the classic watch');
    safetySay('2');
    expect(safetySay('it was damaged during delivery')['reply'])->toContain('2 × Classic Watch')->toContain('damaged during delivery');
});

test('the order is checked again when the yes arrives', function () {
    config(['internal_ai.actions' => allActions()]);
    $shop = safetyShop();
    actingAs($shop['u']);
    safetySay('return 1 classic watch because broken');
    $shop['o']['delivered']->forceFill(['delivered_at' => now()->subDays(30)])->saveQuietly();

    safetySay('yes');

    expect(ReturnRequest::count())->toBe(0);
});

test('with several pending orders it asks which, and cancels only that one', function () {
    config(['internal_ai.actions' => allActions()]);
    $shop = safetyShop();
    $second = $shop['o']['pending']->replicate()->forceFill(['order_number' => 'ORD-20261203-BBBB22']);
    $second->save();
    actingAs($shop['u']);

    expect(safetySay('cancel my order')['reply'])->toContain('ORD-20261202-AAAA11')->toContain('ORD-20261203-BBBB22');
    safetySay('ORD-20261203-BBBB22');
    safetySay('yes');

    expect($second->fresh()->status)->toBe(OrderStatus::CANCELLED)
        ->and($shop['o']['pending']->fresh()->status)->toBe(OrderStatus::PENDING);
});

test('a signed-in customer cannot read another account’s order, even with its contact details', function () {
    safetyShop();
    actingAs(User::factory()->create());

    expect(safetySay('track order ORD-20261202-AAAA11 phone 01712345678')['reply'])->not->toContain('Status:')
        ->not->toContain('Leather Belt');
});

test('another account cannot answer a question or confirm an action', function () {
    config(['internal_ai.actions' => allActions()]);
    $shop = safetyShop();
    actingAs($shop['u']);
    safetySay('cancel my order');

    actingAs(User::factory()->create());
    safetySay('yes');

    expect($shop['o']['pending']->fresh()->status)->toBe(OrderStatus::PENDING);
});

test('negations, questions and confirmations are told apart', function (string $message, bool $negated, bool $question, bool $yes) {
    $detector = new InternalAiIntentDetector;
    $text = (new InternalAiLanguage)->normalize($message);

    expect([$detector->isNegated($text), $detector->isQuestion($text), $detector->isYes($text, 'cancel')])->toBe([$negated, $question, $yes]);
})->with([
    ['না', true, false, false], ['নাইট লাইট', false, false, false], ['নাম', false, false, false],
    ['হ্যাঁ, বাতিল করুন', false, false, true], ['yes please cancel it', false, false, true], ['ha ji cancel koren', false, false, true],
    ['yes, cancel?', false, true, false], ['ok', false, false, false], ['na thak', true, false, false],
    ['did you cancel it', false, true, false], ['cancel korben na', true, false, false],
]);

test('the widget is told only whether Internal AI is in use', function () {
    safetyShop();

    $this->get(route('home'))->assertInertia(fn ($page) => $page->where('settings.ai_assistant_internal', true)->missing('settings.ai_assistant_api_key'));
});

test('budgets are read in every supported form', function (string $message, ?float $min, ?float $max) {
    $text = (new InternalAiLanguage)->normalize($message);

    expect((new InternalAiNumbers)->budget($text))->toBe(['min' => $min, 'max' => $max]);
})->with([
    ['under 1,000', null, 1000.0], ['under 1000', null, 1000.0], ['gift under 5k', null, 5000.0],
    ['500 takar moddhe', null, 500.0], ['৫০০ টাকার মধ্যে', null, 500.0], ['between 500 and 1,000', 500.0, 1000.0],
    ['over 1000', 1000.0, null], ['hello', null, null],
]);

test('quantities are read, and never guessed', function (string $message, array $quantities) {
    $text = (new InternalAiLanguage)->normalize($message);

    expect((new InternalAiNumbers)->quantities($text)['quantities'])->toBe($quantities);
})->with([
    ['২টা', [2]], ['দুইটা', [2]], ['ten', [10]], ['x2', [2]], ['3 pcs', [3]], ['ekta', [1]], ['a dozen', []], ['2 or 3', [2, 3]],
]);
