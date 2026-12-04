<?php

declare(strict_types=1);

/*
 * DISC-149: the Admin › Products list from the native CMS app — search,
 * filters and pages, deleting a product and the crying-baby switch for all
 * products, through the CMS's own ProductController (products view, update
 * and delete permissions). Adding and editing a product stay website-only.
 */

use App\Models\Admin;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appProductsListHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appProductsListAdmin(array $abilities): Admin
{
    return Admin::create(['name' => 'Catalog', 'email' => 'catalog-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['products' => $abilities]]);
}

test('the app reads the products list with its search and filters', function () {
    $mugs = Category::factory()->create(['name' => 'Mugs']);
    Product::factory()->create(['name' => 'Red Mug', 'category_id' => $mugs->id, 'is_active' => true]);
    Product::factory()->create(['name' => 'Blue Plate', 'is_active' => false]);
    $headers = appProductsListHeaders(appProductsListAdmin(['view']));

    $this->get(route('admin.products.index'), $headers)->assertOk()
        ->assertJsonPath('props.products.total', 2)
        ->assertJsonPath('props.cryBabyEnabledCount', 0);
    $this->get(route('admin.products.index', ['search' => 'Mug']), $headers)->assertOk()
        ->assertJsonPath('props.products.total', 1)
        ->assertJsonPath('props.products.data.0.name', 'Red Mug')
        ->assertJsonPath('props.products.data.0.category.name', 'Mugs');
    $this->get(route('admin.products.index', ['status' => 'inactive']), $headers)->assertOk()
        ->assertJsonPath('props.products.total', 1)
        ->assertJsonPath('props.products.data.0.name', 'Blue Plate');
    $this->get(route('admin.products.index', ['category_id' => $mugs->id]), $headers)->assertOk()
        ->assertJsonPath('props.products.total', 1);

    // Adding and editing stay on the website.
    $product = Product::first();
    $this->get(route('admin.products.create'), $headers)->assertForbidden()
        ->assertJsonPath('message', 'This section is not available in the app yet.');
    $this->get(route('admin.products.edit', $product), $headers)->assertForbidden()
        ->assertJsonPath('message', 'This section is not available in the app yet.');
    $this->put(route('admin.products.update', $product), [], $headers)->assertForbidden()
        ->assertJsonPath('message', 'This action is not available in the app yet.');
});

test('the app deletes a product without orders and refuses one with orders', function () {
    $free = Product::factory()->create(['name' => 'Unsold Lamp']);
    $sold = Product::factory()->create(['name' => 'Sold Lamp']);
    $order = Order::create([
        'order_number' => 'ORD-APPLIST-1', 'status' => 'delivered', 'payment_status' => 'paid', 'payment_method' => 'cod',
        'subtotal' => 100, 'shipping_cost' => 0, 'discount' => 0, 'tax' => 0, 'total' => 100, 'shipping_address' => [], 'billing_address' => [],
    ]);
    $order->items()->create([
        'product_id' => $sold->id, 'variant_id' => null, 'product_name' => $sold->name, 'price' => 100, 'quantity' => 1, 'subtotal' => 100,
        'product_snapshot' => ['id' => $sold->id, 'name' => $sold->name],
    ]);
    $headers = appProductsListHeaders(appProductsListAdmin(['view', 'delete']));

    $this->delete(route('admin.products.destroy', $sold), [], $headers)->assertOk()
        ->assertJsonPath('flash.toast.message', 'This product has orders and cannot be deleted. Delete all orders containing this product first.');
    expect(Product::whereKey($sold->id)->exists())->toBeTrue();

    $this->delete(route('admin.products.destroy', $free), [], $headers)->assertOk()
        ->assertJsonPath('flash.success', 'Product permanently deleted.');
    expect(Product::whereKey($free->id)->exists())->toBeFalse();
});

test('the app turns the crying baby on and off for all products with update permission only', function () {
    Product::factory()->count(2)->create(['cry_baby_enabled' => false]);

    $this->patch(route('admin.products.cry-baby.update-all'), ['enabled' => true], appProductsListHeaders(appProductsListAdmin(['view'])))->assertForbidden();
    expect(Product::where('cry_baby_enabled', true)->count())->toBe(0);

    $headers = appProductsListHeaders(appProductsListAdmin(['view', 'update']));
    $this->patch(route('admin.products.cry-baby.update-all'), ['enabled' => true], $headers)->assertOk()
        ->assertJsonPath('flash.success', 'Cry baby easter egg turned on for all products.');
    expect(Product::where('cry_baby_enabled', true)->count())->toBe(2);

    $this->delete(route('admin.products.destroy', Product::first()), [], $headers)->assertForbidden();
});
