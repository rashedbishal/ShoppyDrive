<?php

declare(strict_types=1);

/*
 * DISC-141: Admin › Promotional Banners from the native CMS app — the list,
 * the add and edit forms, the product picker, creating a banner (with or
 * without an image), saving one (JSON when no new image, keeping the current
 * image; linking its products) and deleting one, all through the CMS's own
 * PromotionalBannerController (homepage section permission).
 */

use App\Models\Admin;
use App\Models\Product;
use App\Models\PromotionalBanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appBannerHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

/**
 * Every field the app's banner form sends.
 *
 * @return array<string, mixed>
 */
function appBannerForm(array $overrides = []): array
{
    return array_merge(['title' => 'Winter Picks', 'description' => 'Warm and cosy', 'href' => '/products', 'badge' => 'New', 'accent' => 'linear-gradient(to right, rgba(26, 26, 46, 0.90), rgba(26, 26, 46, 0.20))', 'is_active' => true, 'sort_order' => '1'], $overrides);
}

function appBanner(): PromotionalBanner
{
    return PromotionalBanner::create(['title' => 'Old', 'image' => '/storage/promotional-banners/old.webp', 'href' => '/old', 'is_active' => true, 'sort_order' => 0]);
}

test('the app reads the banner list, the forms and the product picker', function () {
    $banner = appBanner();
    $product = Product::factory()->create(['name' => 'Wool Scarf']);
    $banner->products()->attach($product->id, ['sort_order' => 0]);
    $headers = appBannerHeaders(createMotherAdmin());

    $this->get(route('admin.promotional-banners.index'), $headers)->assertOk()->assertJsonPath('props.banners.0.title', 'Old');
    $this->get(route('admin.promotional-banners.create'), $headers)->assertOk()->assertJsonPath('component', 'admin/homepage/promotional-banners/create');
    $this->get(route('admin.promotional-banners.edit', $banner), $headers)->assertOk()->assertJsonPath('props.bannerProducts.0.id', $product->id);
    $this->get(route('admin.promotional-banners.products.search', ['q' => 'Scarf']), $headers)->assertOk()->assertJsonPath('0.id', $product->id);
});

test('the app creates, saves and deletes a banner with the CMS rules', function () {
    Storage::fake('public');
    $headers = appBannerHeaders(createMotherAdmin());

    $this->post(route('admin.promotional-banners.store'), appBannerForm(['title' => '', 'badge' => str_repeat('b', 41)]), $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['title', 'badge']);

    $this->post(route('admin.promotional-banners.store'), [...appBannerForm(), 'image' => UploadedFile::fake()->image('banner.png', 1200, 800)], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Promotional banner created.');
    expect(PromotionalBanner::firstOrFail()->image)->toStartWith('/storage/promotional-banners/');

    // No new image: the app sends JSON with the current path, which is kept; chosen products take over the link.
    $banner = appBanner();
    $product = Product::factory()->create();
    $this->put(route('admin.promotional-banners.update', $banner), appBannerForm(['title' => 'Eid Edit', 'image' => $banner->image, 'products' => [$product->id]]), $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Promotional banner updated.');
    expect($banner->fresh())->title->toBe('Eid Edit')->image->toBe('/storage/promotional-banners/old.webp')->href->toBe("/products?banner_id={$banner->id}")
        ->and($banner->products()->pluck('products.id')->all())->toBe([$product->id]);

    // The image's × sends it empty: the placeholder, as on the web.
    $this->put(route('admin.promotional-banners.update', $banner), appBannerForm(['image' => '', 'products' => []]), $headers)->assertOk();
    expect($banner->fresh()->image)->toBe('/placeholder.svg')->and($banner->products()->count())->toBe(0);

    $this->delete(route('admin.promotional-banners.destroy', $banner), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Promotional banner deleted.');
    expect(PromotionalBanner::find($banner->id))->toBeNull();
});

test('promotional banners need the homepage permission from the app', function () {
    $banner = appBanner();
    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer@example.com', 'password' => bcrypt('secret-pass'), 'permissions' => ['homepage' => ['view']]]);
    $outsider = Admin::create(['name' => 'Outsider', 'email' => 'outsider@example.com', 'password' => bcrypt('secret-pass'), 'permissions' => ['products' => ['view']]]);

    $this->get(route('admin.promotional-banners.index'), appBannerHeaders($viewer))->assertOk();
    $this->put(route('admin.promotional-banners.update', $banner), appBannerForm(['image' => $banner->image]), appBannerHeaders($viewer))->assertForbidden();
    $this->delete(route('admin.promotional-banners.destroy', $banner), [], appBannerHeaders($viewer))->assertForbidden();
    $this->get(route('admin.promotional-banners.index'), appBannerHeaders($outsider))->assertForbidden();

    expect($banner->fresh()->title)->toBe('Old');
});
