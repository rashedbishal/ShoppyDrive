<?php

declare(strict_types=1);

/*
 * DISC-139: Admin › Homepage from the native CMS app — the section list,
 * the section editor and its product/brand pickers, the save, the eye toggle
 * and the reorder, all through the CMS's own HomepageController (homepage
 * section permission).
 */

use App\Models\Admin;
use App\Models\Brand;
use App\Models\HomepageSetting;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Every field the app's section form sends.
 *
 * @return array<string, mixed>
 */
function appHomepageSection(array $overrides = []): array
{
    return array_merge(['title' => '', 'description' => '', 'eyebrow' => '', 'action_label' => '', 'action_href' => '', 'is_visible' => true, 'metadata' => [], 'featured_products' => [], 'section_products' => [], 'section_brands' => []], $overrides);
}

/** @return array<string, string> */
function appHomepageHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

beforeEach(function () {
    $this->mother = createMotherAdmin();
    $this->featured = HomepageSetting::updateOrCreate(['section_key' => 'featured_products'], ['section_name' => 'Featured Products', 'is_visible' => true, 'sort_order' => 0]);
    $this->brands = HomepageSetting::updateOrCreate(['section_key' => 'brands'], ['section_name' => 'Our Brands', 'is_visible' => true, 'sort_order' => 1]);
});

test('the app reads the section list, a section editor and the pickers', function () {
    $product = Product::factory()->create(['name' => 'Copper Kettle', 'is_featured' => true]);
    Brand::factory()->create(['name' => 'Kettlemaker']);
    $headers = appHomepageHeaders($this->mother);

    $this->get(route('admin.homepage.index'), $headers)
        ->assertOk()
        ->assertJsonPath('component', 'admin/homepage/index')
        ->assertJsonFragment(['section_key' => 'featured_products'])
        ->assertJsonStructure(['props' => ['seo', 'intro' => ['heading', 'text']]]);

    $this->get(route('admin.homepage.edit', $this->featured), $headers)
        ->assertOk()
        ->assertJsonPath('component', 'admin/homepage/edit')
        ->assertJsonPath('props.featuredProducts.0.id', $product->id);

    $this->get(route('admin.homepage.products.search', ['q' => 'Kettle']), $headers)->assertOk()->assertJsonPath('0.id', $product->id);
    $this->get(route('admin.homepage.brands.search', ['q' => 'Kettle']), $headers)->assertOk()->assertJsonPath('0.name', 'Kettlemaker');
});

test('the app saves a section, toggles visibility and reorders, with the CMS rules', function () {
    $keep = Product::factory()->create(['is_featured' => true]);
    $drop = Product::factory()->create(['is_featured' => true]);
    $headers = appHomepageHeaders($this->mother);

    $this->put(route('admin.homepage.update', $this->featured), appHomepageSection(['title' => str_repeat('a', 121)]), $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('title');

    $this->put(route('admin.homepage.update', $this->featured), appHomepageSection([
        'title' => 'Hand-picked', 'is_visible' => false, 'featured_products' => [['id' => $keep->id, 'name' => $keep->name, 'price' => $keep->price]],
    ]), $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Homepage section updated.');
    expect($this->featured->fresh())->title->toBe('Hand-picked')->is_visible->toBeFalse()
        ->and($keep->fresh()->is_featured)->toBeTrue()
        ->and($drop->fresh()->is_featured)->toBeFalse();

    $this->patch(route('admin.homepage.toggle-visibility', $this->featured), [], $headers)->assertOk()->assertJsonPath('is_visible', true);

    $this->put(route('admin.settings.update'), ['home_h1' => 'Gadgets in Dhaka', 'home_intro' => ''], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Settings saved.');
    expect(Setting::query()->whereKey('home_h1')->value('value'))->toBe('Gadgets in Dhaka');

    $ids = HomepageSetting::orderBy('sort_order')->pluck('id')->reverse()->values()->all();
    $this->post(route('admin.homepage.reorder'), ['ids' => $ids], $headers)->assertOk();
    expect(HomepageSetting::orderBy('sort_order')->pluck('id')->all())->toBe($ids);
});

test('the homepage needs the homepage permission from the app', function () {
    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer@example.com', 'password' => bcrypt('secret-pass'), 'permissions' => ['homepage' => ['view']]]);
    $outsider = Admin::create(['name' => 'Outsider', 'email' => 'outsider@example.com', 'password' => bcrypt('secret-pass'), 'permissions' => ['products' => ['view']]]);

    $this->get(route('admin.homepage.index'), appHomepageHeaders($viewer))->assertOk();
    $this->get(route('admin.homepage.edit', $this->featured), appHomepageHeaders($viewer))->assertForbidden();
    $this->put(route('admin.homepage.update', $this->featured), appHomepageSection(['title' => 'x', 'is_visible' => false]), appHomepageHeaders($viewer))->assertForbidden();
    $this->patch(route('admin.homepage.toggle-visibility', $this->featured), [], appHomepageHeaders($viewer))->assertForbidden();
    $this->get(route('admin.homepage.index'), appHomepageHeaders($outsider))->assertForbidden();

    expect($this->featured->fresh()->is_visible)->toBeTrue();
});
