<?php

declare(strict_types=1);

/*
 * DISC-138: Admin › Stock Management from the native CMS app — the list and
 * the password-confirmed manual add/remove, through the CMS's own
 * StockController (stock section permission, MotherPasswordGate check).
 */

use App\Models\Admin;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appStockHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

beforeEach(function () {
    $this->mother = createMotherAdmin(['password' => bcrypt('mother-secret')]);
});

test('the app reads the stock list', function () {
    $product = Product::factory()->create(['name' => 'Alpha Kettle', 'stock_quantity' => 8]);
    ProductVariant::factory()->create(['product_id' => Product::factory()->create(['name' => 'Beta Shirt'])->id, 'stock_quantity' => 3, 'attributes' => ['Color' => 'Red']]);

    $this->get(route('admin.stock.index', ['search' => 'Alpha']), appStockHeaders($this->mother))
        ->assertOk()
        ->assertJsonPath('component', 'admin/stock/index')
        ->assertJsonPath('props.products.data.0.id', $product->id)
        ->assertJsonPath('props.products.total', 1)
        ->assertJsonPath('props.canAdjust', true);
});

test('the app adds and removes stock with the password, and the CMS rules still apply', function () {
    $product = Product::factory()->create(['stock_quantity' => 5]);
    $variant = ProductVariant::factory()->create(['product_id' => Product::factory()->create()->id, 'stock_quantity' => 2]);
    $headers = appStockHeaders($this->mother);

    $this->post(route('admin.stock.adjust'), ['product_id' => $product->id, 'direction' => 'add', 'quantity' => 3, 'password' => 'wrong'], $headers)
        ->assertUnprocessable()
        ->assertJsonPath('errors.password', 'Incorrect password.');
    expect($product->fresh()->stock_quantity)->toBe(5);

    $this->post(route('admin.stock.adjust'), ['product_id' => $product->id, 'direction' => 'add', 'quantity' => 3, 'reason' => 'New shipment', 'password' => 'mother-secret'], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Stock updated: 5 → 8.');
    expect($product->fresh()->stock_quantity)->toBe(8);

    $this->post(route('admin.stock.adjust'), ['product_id' => $variant->product_id, 'variant_id' => $variant->id, 'direction' => 'remove', 'quantity' => 5, 'password' => 'mother-secret'], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('quantity');
    $this->post(route('admin.stock.adjust'), ['product_id' => $variant->product_id, 'variant_id' => $variant->id, 'direction' => 'remove', 'quantity' => 2, 'password' => 'mother-secret'], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Stock updated: 2 → 0.');
    expect($variant->fresh()->stock_quantity)->toBe(0);
});

test('stock needs the stock permission from the app', function () {
    $product = Product::factory()->create(['stock_quantity' => 5]);
    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer@example.com', 'password' => bcrypt('viewer-secret'), 'permissions' => ['stock' => ['view']]]);
    $outsider = Admin::create(['name' => 'Outsider', 'email' => 'outsider@example.com', 'password' => bcrypt('outsider-secret'), 'permissions' => ['products' => ['view', 'update']]]);

    $this->get(route('admin.stock.index'), appStockHeaders($viewer))->assertOk()->assertJsonPath('props.canAdjust', false);
    $this->post(route('admin.stock.adjust'), ['product_id' => $product->id, 'direction' => 'add', 'quantity' => 1, 'password' => 'viewer-secret'], appStockHeaders($viewer))->assertForbidden();
    $this->get(route('admin.stock.index'), appStockHeaders($outsider))->assertForbidden();

    expect($product->fresh()->stock_quantity)->toBe(5);
});
