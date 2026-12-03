<?php

declare(strict_types=1);

/*
 * DISC-115: the native CMS app reads the Flash Sales pages and creates,
 * edits, deletes and bulk-updates flash sales through the CMS's own
 * controller, FlashSaleRequest rules and flash_sales section permissions.
 */

use App\Models\Admin;
use App\Models\FlashSale;
use App\Models\FlashSaleItem;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appFlashSaleHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appFlashSale(array $overrides = []): FlashSale
{
    return FlashSale::create([
        'name' => 'App sale '.uniqid(),
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDay(),
        'is_active' => true,
        ...$overrides,
    ]);
}

/** @return array<string, mixed> */
function appFlashSaleForm(Product $product, array $overrides = []): array
{
    return [
        'name' => 'Weekend Sale',
        'starts_at' => '2026-12-10T10:00',
        'ends_at' => '2026-12-12T22:00',
        'is_active' => true,
        'items' => [['product_id' => $product->id, 'variant_id' => null, 'sale_price' => 450]],
        ...$overrides,
    ];
}

test('the app can read the flash sale list, the forms and the product search', function () {
    $sale = appFlashSale(['name' => 'Eid Sale']);
    Product::factory()->create(['name' => 'Panjabi Classic']);
    $headers = appFlashSaleHeaders(createMotherAdmin());

    $this->get(route('admin.flash-sales.index'), $headers)
        ->assertOk()
        ->assertJsonPath('props.flashSales.data.0.name', 'Eid Sale');

    $this->get(route('admin.flash-sales.create'), $headers)
        ->assertOk()
        ->assertJsonPath('component', 'admin/flash-sales/create');

    $this->get(route('admin.flash-sales.edit', $sale), $headers)
        ->assertOk()
        ->assertJsonPath('props.flashSale.name', 'Eid Sale');

    $this->get(route('admin.flash-sales.products.search', ['q' => 'Panjabi']), $headers)
        ->assertOk()
        ->assertJsonPath('0.name', 'Panjabi Classic');
});

test('creating and editing a flash sale from the app saves it with its products', function () {
    $product = Product::factory()->create(['price' => 500]);
    $headers = appFlashSaleHeaders(createMotherAdmin());

    $this->post(route('admin.flash-sales.store'), appFlashSaleForm($product), $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Flash sale created.');

    $sale = FlashSale::where('name', 'Weekend Sale')->firstOrFail();
    expect((float) $sale->items()->sole()->sale_price)->toBe(450.0);

    $this->put(route('admin.flash-sales.update', $sale), appFlashSaleForm($product, [
        'name' => 'Long Weekend Sale',
        'items' => [['product_id' => $product->id, 'variant_id' => null, 'sale_price' => 400]],
    ]), $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Flash sale updated.');

    expect($sale->fresh()->name)->toBe('Long Weekend Sale')
        ->and((float) FlashSaleItem::where('flash_sale_id', $sale->id)->sole()->sale_price)->toBe(400.0);
});

test('the CMS flash sale rules still refuse a bad flash sale from the app', function () {
    $product = Product::factory()->create();

    $this->post(route('admin.flash-sales.store'), appFlashSaleForm($product, [
        'ends_at' => '2026-12-09T10:00',
        'items' => [['product_id' => $product->id, 'variant_id' => null, 'sale_price' => 0]],
    ]), appFlashSaleHeaders(createMotherAdmin()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ends_at', 'items.0.sale_price']);

    expect(FlashSale::count())->toBe(0);
});

test('deleting one flash sale and bulk actions work from the app', function () {
    $headers = appFlashSaleHeaders(createMotherAdmin());
    $single = appFlashSale();
    $first = appFlashSale();
    $second = appFlashSale();

    $this->delete(route('admin.flash-sales.destroy', $single), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Flash sale deleted.');

    $this->patch(route('admin.flash-sales.updateStatusMany'), ['ids' => [$first->id, $second->id], 'active' => false], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 flash sale(s) deactivated.');
    expect($first->fresh()->is_active)->toBeFalse();

    $this->delete(route('admin.flash-sales.destroyMany'), ['ids' => [$first->id, $second->id]], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 flash sale(s) deleted.');

    expect(FlashSale::count())->toBe(0);
});

test('the flash sales permission still decides who may change flash sales from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['flash_sales' => ['view']]]);
    $sale = appFlashSale();
    $headers = appFlashSaleHeaders($viewer);

    $this->get(route('admin.flash-sales.index'), $headers)->assertOk();
    $this->post(route('admin.flash-sales.store'), appFlashSaleForm(Product::factory()->create()), $headers)->assertForbidden();
    $this->delete(route('admin.flash-sales.destroy', $sale), [], $headers)->assertForbidden();

    expect(FlashSale::count())->toBe(1);
});
