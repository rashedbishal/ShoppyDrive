<?php

declare(strict_types=1);

use App\Enums\BundleDiscountType;
use App\Enums\OrderStatus;
use App\Exceptions\InsufficientStockException;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductBundle;
use App\Models\ProductBundleItem;
use App\Models\ProductVariant;
use App\Models\SubCategory;
use App\Models\User;
use App\Services\InventoryService;
use App\Support\ProductStockToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

/**
 * DISC-167: the "N sold" number on the product page. Every order adds its
 * quantity once the order is saved, nothing ever lowers it, and the admin may
 * set it on the product form (on edit, only when they changed it).
 */
function soldCountCheckout(User $user, array $items)
{
    Cart::query()->where('user_id', $user->id)->delete();

    return test()->actingAs($user)->post(route('checkout.store'), [
        'name' => 'Sold Count Test',
        'email' => $user->email,
        'phone' => '01700000000',
        'address_line1' => 'House 1',
        'city' => 'Dhaka',
        'state' => 'Dhaka',
        'country' => 'Bangladesh',
        'payment_method' => 'cod',
        'order_token' => (string) Str::uuid(),
        'items' => $items,
    ]);
}

function soldCountOrder(): Order
{
    return Order::create([
        'order_number' => 'ORD-SOLD-'.uniqid(), 'status' => OrderStatus::PENDING,
        'payment_status' => 'unpaid', 'payment_method' => 'cod', 'subtotal' => 100, 'shipping_cost' => 0,
        'discount' => 0, 'tax' => 0, 'total' => 100, 'shipping_address' => ['name' => 'Test', 'phone' => '01700000000'],
        'billing_address' => [],
    ]);
}

/** @return array<string, mixed> */
function soldCountProductPayload(Product $product, array $overrides = []): array
{
    return array_merge([
        'stock_token' => ProductStockToken::for($product),
        'name' => $product->name,
        'slug' => $product->slug,
        'short_description' => 'A short description.',
        'description' => '<p>A full description.</p>',
        'category_id' => $product->category_id,
        'sub_category_id' => $product->sub_category_id,
        'price' => $product->price,
        'stock_quantity' => $product->stock_quantity,
        'is_active' => true,
    ], $overrides);
}

test('a checkout order adds the ordered quantity to the sold count', function () {
    $product = Product::factory()->create(['price' => 100, 'stock_quantity' => 10, 'sold_count' => 876]);

    soldCountCheckout(User::factory()->create(), [
        ['product_id' => $product->id, 'variant_id' => null, 'quantity' => 2],
    ])->assertRedirect();

    expect($product->fresh()->sold_count)->toBe(878);
});

test('a variant order counts on its product', function () {
    $product = Product::factory()->create(['price' => 100, 'stock_quantity' => 0]);
    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'stock_quantity' => 10, 'price' => 100]);

    soldCountCheckout(User::factory()->create(), [
        ['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 3],
    ])->assertRedirect();

    expect($product->fresh()->sold_count)->toBe(3)
        ->and($variant->fresh()->stock_quantity)->toBe(7);
});

test('ordering a bundle twice adds 2 to each product in it', function () {
    $watch = Product::factory()->create(['price' => 150, 'stock_quantity' => 10]);
    $giftBox = Product::factory()->create(['price' => 50, 'stock_quantity' => 10]);
    $bundle = ProductBundle::factory()->create(['discount_type' => BundleDiscountType::FixedPrice, 'bundle_price' => 120]);
    ProductBundleItem::factory()->create(['product_bundle_id' => $bundle->id, 'product_id' => $watch->id, 'quantity' => 1]);
    ProductBundleItem::factory()->create(['product_bundle_id' => $bundle->id, 'product_id' => $giftBox->id, 'quantity' => 1]);

    soldCountCheckout(User::factory()->create(), [
        ['product_id' => $watch->id, 'variant_id' => null, 'quantity' => 2, 'bundle_id' => $bundle->id, 'bundle_unit_quantity' => 1, 'price' => 90],
        ['product_id' => $giftBox->id, 'variant_id' => null, 'quantity' => 2, 'bundle_id' => $bundle->id, 'bundle_unit_quantity' => 1, 'price' => 30],
    ])->assertRedirect();

    expect(Order::sole()->items()->whereNotNull('bundle_id')->count())->toBe(2)
        ->and($watch->fresh()->sold_count)->toBe(2)
        ->and($giftBox->fresh()->sold_count)->toBe(2);
});

test('an order the admin creates counts too', function () {
    $product = Product::factory()->create(['price' => 250, 'stock_quantity' => 10]);

    actingAs(createAdmin(), 'admin')->post(route('admin.orders.store'), [
        'customer_id' => null, 'name' => 'Phone Customer', 'phone' => '01712345678',
        'email' => 'phone-customer@example.com', 'address_line1' => 'House 1, Road 2', 'address_line2' => null,
        'city' => 'Inside Dhaka City Corporation', 'state' => 'Dhaka', 'postal_code' => '1212',
        'payment_method' => 'cod', 'shipping_cost' => 60, 'discount' => 0, 'notes' => null,
        'items' => [['product_id' => $product->id, 'variant_id' => null, 'quantity' => 4, 'price' => 250]],
    ])->assertRedirect();

    expect($product->fresh()->sold_count)->toBe(4);
});

test('the count is added only once the order is saved, and not at all if it fails', function () {
    $product = Product::factory()->create(['stock_quantity' => 10]);
    $order = soldCountOrder();

    DB::transaction(function () use ($order, $product): void {
        app(InventoryService::class)->decrementForOrderItem($order, $product->id, null, 2, 100.0);

        expect(Product::whereKey($product->id)->value('sold_count'))->toBe(0);
    });

    expect($product->fresh()->sold_count)->toBe(2);

    try {
        DB::transaction(function () use ($order, $product): void {
            app(InventoryService::class)->decrementForOrderItem($order, $product->id, null, 3, 100.0);

            throw InsufficientStockException::forProduct($product->name, 0);
        });
    } catch (InsufficientStockException) {
    }

    expect($product->fresh()->sold_count)->toBe(2)
        ->and($product->fresh()->stock_quantity)->toBe(8);
});

test('an order refused for lack of stock adds nothing', function () {
    $product = Product::factory()->create(['price' => 100, 'stock_quantity' => 1, 'sold_count' => 5]);

    soldCountCheckout(User::factory()->create(), [
        ['product_id' => $product->id, 'variant_id' => null, 'quantity' => 3],
    ]);

    expect(Order::count())->toBe(0)
        ->and($product->fresh()->sold_count)->toBe(5);
});

test('cancelling an order does not lower the sold count', function () {
    $product = Product::factory()->create(['price' => 100, 'stock_quantity' => 10]);

    soldCountCheckout(User::factory()->create(), [
        ['product_id' => $product->id, 'variant_id' => null, 'quantity' => 2],
    ])->assertRedirect();
    Order::sole()->update(['status' => OrderStatus::CANCELLED]);

    expect($product->fresh()->stock_quantity)->toBe(10)
        ->and($product->fresh()->sold_count)->toBe(2);
});

test('counting an order does not change the product\'s updated time', function () {
    // A variant order changes only the variant's stock, so the product row is
    // touched by the counter alone.
    $product = Product::factory()->create(['stock_quantity' => 0]);
    $variant = ProductVariant::factory()->create(['product_id' => $product->id, 'stock_quantity' => 10, 'price' => 100]);
    Product::whereKey($product->id)->toBase()->update(['updated_at' => '2026-01-01 00:00:00']);

    DB::transaction(fn () => app(InventoryService::class)->decrementForOrderItem(soldCountOrder(), $product->id, $variant->id, 1, 100.0));

    expect($product->fresh()->sold_count)->toBe(1)
        ->and($product->fresh()->updated_at->toDateTimeString())->toBe('2026-01-01 00:00:00');
});

test('a new product starts at 0 when the field is left blank, or at the number given', function () {
    $category = Category::factory()->create();
    $subCategory = SubCategory::factory()->create();
    $payload = fn (string $slug, array $extra) => array_merge([
        'stock_password' => 'password', 'name' => ucfirst($slug), 'slug' => $slug,
        'short_description' => 'A short description.', 'description' => '<p>A full description.</p>',
        'images' => [UploadedFile::fake()->image('product.jpg', 400, 400)],
        'category_id' => $category->id, 'sub_category_id' => $subCategory->id,
        'price' => 500, 'stock_quantity' => 10, 'is_active' => true,
    ], $extra);
    actingAs(createAdmin(['password' => bcrypt('password')]), 'admin');

    $this->post(route('admin.products.store'), $payload('blank-sold', ['sold_count' => '']))->assertSessionHasNoErrors();
    $this->post(route('admin.products.store'), $payload('given-sold', ['sold_count' => '876']))->assertSessionHasNoErrors();

    expect(Product::where('slug', 'blank-sold')->value('sold_count'))->toBe(0)
        ->and(Product::where('slug', 'given-sold')->value('sold_count'))->toBe(876);
});

test('the sold count accepts only whole numbers from 0 to 10,000,000', function (mixed $value) {
    $product = Product::factory()->create(['sold_count' => 50]);

    actingAs(createAdmin(), 'admin')
        ->put(route('admin.products.update', $product), soldCountProductPayload($product, ['sold_count' => $value]))
        ->assertSessionHasErrors('sold_count');

    expect($product->fresh()->sold_count)->toBe(50);
})->with([
    'negative' => '-1',
    'decimal' => '2.5',
    'letters' => 'many',
    'too large' => '10000001',
]);

test('editing sets the sold count only when the admin sends it', function () {
    $product = Product::factory()->create(['sold_count' => 876, 'stock_quantity' => 10]);
    actingAs(createAdmin(), 'admin');

    // An order came in after the page was opened; the form didn't change the field.
    Product::whereKey($product->id)->toBase()->update(['sold_count' => 878]);
    $this->put(route('admin.products.update', $product), soldCountProductPayload($product, ['price' => 999]))
        ->assertSessionHasNoErrors();
    expect($product->fresh()->sold_count)->toBe(878)
        ->and((float) $product->fresh()->price)->toBe(999.0);

    $this->put(route('admin.products.update', $product), soldCountProductPayload($product->fresh(), ['sold_count' => '10000000']))
        ->assertSessionHasNoErrors();
    expect($product->fresh()->sold_count)->toBe(10000000);

    $this->put(route('admin.products.update', $product), soldCountProductPayload($product->fresh(), ['sold_count' => '']))
        ->assertSessionHasNoErrors();
    expect($product->fresh()->sold_count)->toBe(0);
});

test('the product page receives the sold count', function () {
    $product = Product::factory()->create(['sold_count' => 1234, 'is_active' => true, 'published_at' => now()->subDay()]);

    $this->get(route('product.show', $product->slug))
        ->assertInertia(fn (Assert $page) => $page->where('product.sold_count', 1234));
});

test('the migration fills existing products from their past orders, cancelled included, trashed excluded', function () {
    $sold = Product::factory()->create();
    $untouched = Product::factory()->create();
    $line = fn (Order $order, Product $product, int $quantity) => OrderItem::create([
        'order_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name, 'sku' => $product->sku,
        'price' => 100, 'quantity' => $quantity, 'subtotal' => 100 * $quantity, 'product_snapshot' => [],
    ]);

    $line(soldCountOrder(), $sold, 2);
    $cancelled = soldCountOrder();
    $cancelled->forceFill(['status' => OrderStatus::CANCELLED])->saveQuietly();
    $line($cancelled, $sold, 3);
    $trashed = soldCountOrder();
    $trashed->forceFill(['status' => OrderStatus::CANCELLED])->saveQuietly();
    $line($trashed, $sold, 40);
    $trashed->delete();

    $migration = require database_path('migrations/2026_12_06_192923_add_sold_count_to_products_table.php');
    $migration->down();
    $migration->up();

    expect(Product::whereKey($sold->id)->value('sold_count'))->toBe(5)
        ->and(Product::whereKey($untouched->id)->value('sold_count'))->toBe(0);
});
