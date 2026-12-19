<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Address;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Blog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\FlashSale;
use App\Models\FlashSaleItem;
use App\Models\HomepageSetting;
use App\Models\Order;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductBundle;
use App\Models\ProductBundleItem;
use App\Models\ProductVariant;
use App\Models\PromotionalBanner;
use App\Models\Review;
use App\Models\Setting;
use App\Models\User;
use App\Support\LayoutCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * DISC-180: does the Internal AI follow live CMS data? Tests named "GAP:" pin a
 * verified limitation (the CMS field exists, the AI does not read it), so a future
 * fix has to change them on purpose. Nothing here changes AI behaviour.
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
});

function cmsAsk(string $message): string
{
    Cache::store(config('cache.limiter'))->flush();

    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

function cmsOrder(User $user, string $number = 'ORD-20261201-AAAA11', OrderStatus $status = OrderStatus::PENDING): Order
{
    return Order::create([
        'order_number' => $number, 'user_id' => $user->id, 'status' => $status, 'payment_status' => 'unpaid', 'payment_method' => 'cod',
        'subtotal' => 900, 'total' => 970, 'shipping_address' => ['name' => $user->name, 'phone' => '01712345678', 'email' => 'owner@example.com'], 'billing_address' => ['name' => $user->name],
    ]);
}

test('delivery charges follow the CMS rates and the free-delivery threshold', function () {
    expect(cmsAsk('delivery charge for Sylhet'))->toContain('৳120');

    Setting::updateOrCreate(['key' => 'shipping_rate_outside_dhaka'], ['value' => '150', 'group' => 'shipping']);
    Setting::updateOrCreate(['key' => 'shipping_rate_inside_dhaka'], ['value' => '70', 'group' => 'shipping']);
    LayoutCache::forget('settings');
    HomepageSetting::updateOrCreate(['section_key' => 'announcement_bar'], ['section_name' => 'Announcement', 'title' => 'Free delivery over 2000', 'is_visible' => true, 'metadata' => ['free_delivery_amount' => 2000]]);

    expect(cmsAsk('delivery charge for Sylhet'))->toContain('৳150')
        ->and(cmsAsk('delivery charge koto?'))->toContain('৳70')->toContain('৳150')
        ->and(cmsAsk('free delivery ache?'))->toContain('৳2,000');
});

test('GAP: delivery is two flat rates only; ShippingZone/ShippingMethod/ShippingRate are unwired, so a new district cannot exist', function () {
    expect(cmsAsk('delivery charge for Cumilla'))->toContain('৳120')
        ->and(cmsAsk('delivery charge for Atlantis'))->not->toContain('Atlantis costs');
});

test('FIXED in DISC-181: a product flagged free-delivery in the CMS is reported as such, with the checkout conditions', function () {
    Product::factory()->create(['name' => 'Classic Watch', 'price' => 900, 'stock_quantity' => 5, 'free_delivery' => true]);

    expect(cmsAsk('classic watch e free delivery?'))->toContain('marked free delivery')->toContain('every item');
});

test('policy pages: published text is quoted, edits and unpublishing are followed', function () {
    $page = Page::updateOrCreate(['slug' => 'refund-policy'], ['title' => 'Refund Policy', 'content' => '<p>Refunds take 5 working days.</p>', 'is_published' => true]);
    expect(cmsAsk('what is your refund policy?'))->toContain('5 working days');

    $page->update(['content' => '<p>Refunds take 9 working days.</p>']);
    expect(cmsAsk('what is your refund policy?'))->toContain('9 working days')->not->toContain('5 working');

    $page->update(['is_published' => false]);
    expect(cmsAsk('what is your refund policy?'))->not->toContain('9 working');
});

test('FIXED in DISC-181: a Return Policy page that contradicts the enforced return window is reported as needing confirmation', function () {
    Page::updateOrCreate(['slug' => 'return-policy'], ['title' => 'Return Policy', 'content' => '<p>Returns accepted within 30 days.</p>', 'is_published' => true]);

    expect(cmsAsk('what is your return policy?'))->toContain('30 days')->toContain('7 days')->toContain('do not match')->not->toContain('can be requested within');
});

test('offers: flash sale, banner, bundle and announcement follow the CMS and disappear when disabled', function () {
    $watch = Product::factory()->create(['name' => 'Classic Watch', 'price' => 900, 'stock_quantity' => 10]);
    $wallet = Product::factory()->create(['name' => 'Leather Wallet', 'price' => 500, 'stock_quantity' => 10]);
    $sale = FlashSale::factory()->create(['name' => 'Eid Flash', 'is_active' => true, 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour()]);
    FlashSaleItem::factory()->create(['flash_sale_id' => $sale->id, 'product_id' => $watch->id, 'variant_id' => null, 'sale_price' => 700, 'stock_limit' => 5, 'sold_count' => 0]);
    PromotionalBanner::create(['image' => 'x.jpg', 'title' => 'Winter Carnival 20% off jackets', 'is_active' => true, 'sort_order' => 1]);
    $bundle = ProductBundle::factory()->create(['name' => 'Gentleman Combo', 'is_active' => true]);

    foreach ([$watch, $wallet] as $product) {
        ProductBundleItem::factory()->create(['product_bundle_id' => $bundle->id, 'product_id' => $product->id, 'quantity' => 1]);
    }

    expect(cmsAsk('any offers?'))->toContain('৳700')->toContain('Winter Carnival')->toContain('Gentleman Combo')
        ->and(cmsAsk('classic watch koto?'))->toContain('৳700');

    $sale->update(['is_active' => false]);
    $bundle->update(['is_active' => false]);
    PromotionalBanner::query()->update(['is_active' => false]);

    expect(cmsAsk('any offers?'))->not->toContain('৳700')->not->toContain('Winter')->not->toContain('Gentleman')
        ->and(cmsAsk('classic watch koto?'))->toContain('৳900');
});

test('GAP: the AI cannot describe a coupon; coupon codes are only used by the (disabled) apply action', function () {
    Coupon::factory()->create(['code' => 'WELCOME25', 'type' => 'percent', 'value' => 25, 'min_order_amount' => 1000, 'is_active' => true]);

    expect(cmsAsk('do you have any coupon?'))->not->toContain('WELCOME25')
        ->and(cmsAsk('what is the code WELCOME25?'))->not->toContain('25%');
});

test('categories, brands and blog follow the CMS, including disabling', function () {
    $category = Category::factory()->create(['name' => 'Garden Tools']);
    Brand::factory()->create(['name' => 'Greenleaf']);
    Blog::factory()->create(['title' => 'How to choose a watch', 'is_published' => true, 'published_at' => now()->subDay()]);

    expect(cmsAsk('what categories do you have?'))->toContain('Garden Tools')
        ->and(cmsAsk('which brands do you have?'))->toContain('Greenleaf')
        ->and(cmsAsk('any blog about watches?'))->toContain('How to choose a watch');

    $category->update(['is_active' => false]);
    Blog::query()->update(['is_published' => false]);

    expect(cmsAsk('what categories do you have?'))->not->toContain('Garden Tools')
        ->and(cmsAsk('any blog about watches?'))->not->toContain('How to choose');
});

test('FIXED in DISC-181: contact details saved in the CMS are shared, mobile-banking numbers never are', function () {
    foreach (['contact_phone' => '01800000000', 'contact_email' => 'help@shop.test', 'contact_address' => '5 Mirpur Road', 'contact_page_support_hours' => 'Sat-Thu 10am-8pm', 'bkash_number' => '01711111111'] as $key => $value) {
        Setting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => 'contact']);
    }
    LayoutCache::forget('settings');

    $replies = implode(' ', [cmsAsk('what is your phone number?'), cmsAsk('your address?'), cmsAsk('what is your email?'), cmsAsk('what is your bkash number?'), cmsAsk('support hours?')]);

    expect($replies)->toContain('01800000000')->toContain('Mirpur')->toContain('help@shop.test')->toContain('10am')->not->toContain('01711111111');
});

test('GAP: payment methods are a fixed sentence (COD always, bKash/Nagad by SMS-forwarder heartbeat), not a CMS toggle', function () {
    expect(cmsAsk('what payment methods do you accept?'))->toContain('cash on delivery');
});

test('reviews: only approved reviews are used', function () {
    $watch = Product::factory()->create(['name' => 'Classic Watch', 'price' => 900, 'stock_quantity' => 10]);
    $user = User::factory()->create();
    Review::create(['product_id' => $watch->id, 'user_id' => $user->id, 'reviewer_name' => 'Karim', 'rating' => 5, 'title' => 'Great', 'body' => 'Loved it', 'is_approved' => true]);
    Review::create(['product_id' => $watch->id, 'user_id' => $user->id, 'reviewer_name' => 'Spam', 'rating' => 1, 'title' => 'Terrible', 'body' => 'x', 'is_approved' => false]);

    expect(cmsAsk('classic watch review ki?'))->toContain('Great')->not->toContain('Terrible');
});

test('orders: owner sees status changes live; other customers, guests without proof, and deleted orders see nothing', function () {
    $alice = User::factory()->create(['name' => 'Alice', 'points_balance' => 120]);
    $bob = User::factory()->create(['name' => 'Bob', 'points_balance' => 5]);
    $order = cmsOrder($alice);
    Address::create(['user_id' => $alice->id, 'label' => 'Home', 'name' => 'Alice', 'phone' => '01712345678', 'address_line1' => '12 Lake Road', 'city' => 'Dhaka', 'state' => 'Dhaka', 'country' => 'Bangladesh', 'is_default' => true]);

    expect(cmsAsk('track ORD-20261201-AAAA11'))->not->toContain('Status')->not->toContain('970')
        ->and(cmsAsk('my orders'))->not->toContain('ORD-20261201');

    $this->actingAs($bob);
    expect(cmsAsk('track ORD-20261201-AAAA11'))->not->toContain('970')
        ->and(cmsAsk('my orders'))->toContain('no orders')
        ->and(cmsAsk('my addresses'))->not->toContain('Lake Road')
        ->and(cmsAsk('my points?'))->toContain('5')->not->toContain('120');

    $this->actingAs($alice);
    expect(cmsAsk('track ORD-20261201-AAAA11'))->toContain('pending')
        ->and(cmsAsk('my addresses'))->toContain('Lake Road')
        ->and(cmsAsk('my points?'))->toContain('120');

    $order->update(['status' => OrderStatus::SHIPPED]);
    expect(cmsAsk('track ORD-20261201-AAAA11'))->toContain('shipped');
    $order->update(['status' => OrderStatus::CANCELLED]);
    expect(cmsAsk('track ORD-20261201-AAAA11'))->toContain('cancelled');
    $order->delete();
    expect(cmsAsk('track ORD-20261201-AAAA11'))->not->toContain('cancelled')->and(cmsAsk('my orders'))->toContain('no orders');
});

test('a guest needs the order\'s own mobile number to track it (DISC-189: the email is no longer accepted)', function () {
    cmsOrder(User::factory()->create());

    expect(cmsAsk('track ORD-20261201-AAAA11 owner@example.com'))->not->toContain('970')
        ->and(cmsAsk('track ORD-20261201-AAAA11 01999999999'))->not->toContain('970')
        ->and(cmsAsk('track ORD-20261201-AAAA11 01712345678'))->toContain('970');
});

test('GAP: there is no read tool for return-request status; the question is treated as a refused action', function () {
    $user = User::factory()->create();
    cmsOrder($user, 'ORD-20261201-RRRR11', OrderStatus::DELIVERED);
    $this->actingAs($user);

    expect(cmsAsk('my return request'))->toContain("can't make that change");
});

test('customer-changing actions stay off by default for every module', function () {
    $user = User::factory()->create();
    Product::factory()->create(['name' => 'Classic Watch', 'price' => 900, 'stock_quantity' => 10]);
    $this->actingAs($user);

    foreach (['add classic watch to cart', 'add classic watch to wishlist', 'daily bonus claim'] as $message) {
        expect(cmsAsk($message))->toMatch("/can't make that change|nothing was changed|kichui bodlayni/u");
    }

    expect(config('internal_ai.actions'))->toBe([]);
});

test('a new attribute and variant value is understood with no vocabulary change', function () {
    $watch = Product::factory()->create(['name' => 'Classic Watch', 'price' => 900, 'stock_quantity' => 10]);
    $attribute = Attribute::create(['name' => 'Strap', 'type' => 'select']);
    AttributeValue::create(['attribute_id' => $attribute->id, 'value' => 'Leather']);
    ProductVariant::factory()->create(['product_id' => $watch->id, 'price' => 950, 'stock_quantity' => 2, 'attributes' => ['Strap' => 'Leather']]);

    expect(cmsAsk('classic watch leather strap ache?'))->toContain('Strap: Leather')->toContain('৳950');
});
