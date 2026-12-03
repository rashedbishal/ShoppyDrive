<?php

declare(strict_types=1);

/*
 * DISC-116: the native CMS app reads the Bundles pages and creates, edits
 * (including the bundle image), deletes and bulk-updates bundles through the
 * CMS's own controller, ProductBundleRequest rules and bundles permissions.
 */

use App\Models\Admin;
use App\Models\Product;
use App\Models\ProductBundle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appBundleHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

/** @return array<string, mixed> */
function appBundleForm(Product $first, Product $second, array $overrides = []): array
{
    return [
        'name' => 'Winter Combo',
        'description' => 'Two together',
        'discount_type' => 'fixed_price',
        'bundle_price' => 900,
        'is_active' => 1,
        'items' => [
            ['product_id' => $first->id, 'variant_id' => null, 'quantity' => 1],
            ['product_id' => $second->id, 'variant_id' => null, 'quantity' => 2],
        ],
        ...$overrides,
    ];
}

test('the app can read the bundle list, the forms and the product search', function () {
    $bundle = ProductBundle::factory()->create(['name' => 'Eid Combo']);
    Product::factory()->create(['name' => 'Panjabi Classic']);
    $headers = appBundleHeaders(createMotherAdmin());

    $this->get(route('admin.product-bundles.index'), $headers)
        ->assertOk()
        ->assertJsonPath('props.bundles.data.0.name', 'Eid Combo');

    $this->get(route('admin.product-bundles.create'), $headers)
        ->assertOk()
        ->assertJsonPath('component', 'admin/product-bundles/create');

    $this->get(route('admin.product-bundles.edit', $bundle), $headers)
        ->assertOk()
        ->assertJsonPath('props.bundle.name', 'Eid Combo');

    $this->get(route('admin.product-bundles.products.search', ['q' => 'Panjabi']), $headers)
        ->assertOk()
        ->assertJsonPath('0.name', 'Panjabi Classic');
});

test('creating and editing a bundle from the app saves its products and uploaded image', function () {
    Storage::fake('public');
    $first = Product::factory()->create(['stock_quantity' => 10]);
    $second = Product::factory()->create(['stock_quantity' => 10]);
    $headers = appBundleHeaders(createMotherAdmin());

    $this->post(route('admin.product-bundles.store'), appBundleForm($first, $second, [
        'image' => UploadedFile::fake()->image('combo.jpg', 800, 800),
    ]), $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Bundle created.');

    $bundle = ProductBundle::where('name', 'Winter Combo')->firstOrFail();
    expect($bundle->image)->toStartWith('/storage/product-bundles/')
        ->and($bundle->items()->count())->toBe(2);

    // The app sends an edit as a multipart POST with _method=PUT, as the CMS does.
    $this->post(route('admin.product-bundles.update', $bundle), [
        ...appBundleForm($first, $second, ['name' => 'Big Winter Combo', 'discount_type' => 'free_delivery', 'bundle_price' => null]),
        '_method' => 'PUT',
    ], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Bundle updated.');

    $bundle->refresh();
    expect($bundle->name)->toBe('Big Winter Combo')
        ->and($bundle->bundle_price)->toBeNull()
        ->and($bundle->image)->toStartWith('/storage/product-bundles/');
});

test('the CMS bundle rules still refuse a bad bundle from the app', function () {
    $first = Product::factory()->create(['stock_quantity' => 1]);

    $this->post(route('admin.product-bundles.store'), appBundleForm($first, $first, [
        'items' => [['product_id' => $first->id, 'variant_id' => null, 'quantity' => 3]],
    ]), appBundleHeaders(createMotherAdmin()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items', 'items.0.quantity']);

    expect(ProductBundle::count())->toBe(0);
});

test('deleting one bundle and bulk actions work from the app', function () {
    $headers = appBundleHeaders(createMotherAdmin());
    [$single, $first, $second] = ProductBundle::factory()->count(3)->create();

    $this->delete(route('admin.product-bundles.destroy', $single), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Bundle deleted.');

    $this->patch(route('admin.product-bundles.updateStatusMany'), ['ids' => [$first->id, $second->id], 'active' => false], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 bundle(s) deactivated.');
    expect($first->fresh()->is_active)->toBeFalse();

    $this->delete(route('admin.product-bundles.destroyMany'), ['ids' => [$first->id, $second->id]], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 bundle(s) deleted.');

    expect(ProductBundle::count())->toBe(0);
});

test('the bundles permission still decides who may change bundles from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['bundles' => ['view']]]);
    $bundle = ProductBundle::factory()->create();
    $headers = appBundleHeaders($viewer);

    $this->get(route('admin.product-bundles.index'), $headers)->assertOk();
    $this->post(route('admin.product-bundles.store'), appBundleForm(Product::factory()->create(), Product::factory()->create()), $headers)->assertForbidden();
    $this->delete(route('admin.product-bundles.destroy', $bundle), [], $headers)->assertForbidden();

    expect(ProductBundle::count())->toBe(1);
});
