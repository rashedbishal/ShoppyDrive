<?php

declare(strict_types=1);

/*
 * DISC-119: the native CMS app reads the Brands pages and creates, edits
 * (including the logo), deletes and bulk-updates brands through the CMS's
 * own controller, BrandRequest rules and brands permissions — a brand still
 * used by products stays undeletable, and the homepage Brands section is
 * kept in step exactly as when the CMS saves.
 */

use App\Models\Admin;
use App\Models\Brand;
use App\Models\HomepageSetting;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appBrandHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

/** @return array<string, mixed> */
function appBrandForm(array $overrides = []): array
{
    return [
        'name' => 'Nordic Home',
        'slug' => 'nordic-home',
        'description' => 'Scandinavian homeware',
        'meta_title' => '',
        'meta_description' => '',
        'is_active' => 1,
        ...$overrides,
    ];
}

test('the app can read the brand list and the forms', function () {
    $brand = Brand::factory()->create(['name' => 'Acme']);
    $headers = appBrandHeaders(createMotherAdmin());

    $this->get(route('admin.brands.index', ['status' => 'active']), $headers)
        ->assertOk()
        ->assertJsonPath('props.brands.data.0.name', 'Acme')
        ->assertJsonPath('props.brands.data.0.products_count', 0);

    $this->get(route('admin.brands.create'), $headers)
        ->assertOk()
        ->assertJsonPath('component', 'admin/brands/create');

    $this->get(route('admin.brands.edit', $brand), $headers)
        ->assertOk()
        ->assertJsonPath('props.brand.name', 'Acme');
});

test('creating and editing a brand from the app saves its logo and keeps the homepage Brands section in step', function () {
    Storage::fake('public');
    $section = HomepageSetting::updateOrCreate(['section_key' => 'brands'], ['section_name' => 'Brands']);
    $headers = appBrandHeaders(createMotherAdmin());

    $this->post(route('admin.brands.store'), appBrandForm([
        'logo' => UploadedFile::fake()->image('logo.png', 300, 300),
    ]), $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.message', 'Brand created.');

    $brand = Brand::where('slug', 'nordic-home')->firstOrFail();
    expect($brand->logo)->toStartWith('/storage/brands/')
        ->and($section->fresh()->metadata['brand_ids'])->toBe([$brand->id]);

    // An edit with a new logo is a multipart POST with _method=PUT, as the CMS sends it.
    $this->post(route('admin.brands.update', $brand), [
        ...appBrandForm(['name' => 'Nordic Living', 'is_active' => 0]),
        'logo' => UploadedFile::fake()->image('new.png', 300, 300),
        '_method' => 'PUT',
    ], $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.message', 'Brand updated.');

    expect($brand->fresh()->name)->toBe('Nordic Living')
        ->and($brand->fresh()->is_active)->toBeFalse()
        ->and($section->fresh()->metadata['brand_ids'])->toBe([]);
});

test('the CMS brand rules still refuse a bad brand from the app', function () {
    Brand::factory()->create(['slug' => 'nordic-home']);

    $this->post(route('admin.brands.store'), appBrandForm([
        'logo' => UploadedFile::fake()->image('huge.png')->size(2048),
    ]), appBrandHeaders(createMotherAdmin()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['slug', 'logo']);

    expect(Brand::count())->toBe(1);
});

test('a brand still used by products cannot be deleted from the app, and the blocking products are listed', function () {
    $brand = Brand::factory()->create(['name' => 'Acme']);
    $product = Product::factory()->create(['brand_id' => $brand->id, 'name' => 'Rocket Skates']);

    $this->delete(route('admin.brands.destroy', $brand), [], appBrandHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('flash.toast.type', 'error')
        ->assertJsonPath('flash.toast.products.0.id', $product->id)
        ->assertJsonPath('flash.toast.products.0.name', 'Rocket Skates');

    expect(Brand::whereKey($brand->id)->exists())->toBeTrue();
});

test('deleting and bulk actions work from the app', function () {
    $headers = appBrandHeaders(createMotherAdmin());
    [$single, $first, $second] = Brand::factory()->count(3)->create();

    $this->delete(route('admin.brands.destroy', $single), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.message', 'Brand deleted.');

    $this->patch(route('admin.brands.updateStatusMany'), ['ids' => [$first->id, $second->id], 'active' => false], $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.message', '2 brand(s) deactivated.');
    expect($first->fresh()->is_active)->toBeFalse();

    $this->delete(route('admin.brands.destroyMany'), ['ids' => [$first->id, $second->id]], $headers)
        ->assertOk()
        ->assertJsonPath('flash.toast.message', '2 brand(s) deleted.');

    expect(Brand::count())->toBe(0);
});

test('the brands permission still decides who may change brands from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['brands' => ['view']]]);
    $brand = Brand::factory()->create();
    $headers = appBrandHeaders($viewer);

    $this->get(route('admin.brands.index'), $headers)->assertOk();
    $this->post(route('admin.brands.store'), appBrandForm(), $headers)->assertForbidden();
    $this->delete(route('admin.brands.destroy', $brand), [], $headers)->assertForbidden();
    $this->patch(route('admin.brands.updateStatusMany'), ['ids' => [$brand->id], 'active' => false], $headers)->assertForbidden();

    expect(Brand::count())->toBe(1);
});
