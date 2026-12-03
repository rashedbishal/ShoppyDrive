<?php

declare(strict_types=1);

/*
 * DISC-117: the native CMS app reads the Categories pages and creates, edits
 * (including the image), deletes, bulk-updates and reorders categories
 * through the CMS's own controller, CategoryRequest rules and categories
 * permissions — and a category still used by products stays undeletable.
 */

use App\Models\Admin;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appCategoryHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

/** @return array<string, mixed> */
function appCategoryForm(array $overrides = []): array
{
    return [
        'name' => 'Home Decor',
        'slug' => 'home-decor',
        'description' => 'For the home',
        'meta_title' => '',
        'meta_description' => '',
        'icon' => 'lamp',
        'color' => 'teal',
        'is_active' => 1,
        ...$overrides,
    ];
}

test('the app can read the category list and the forms', function () {
    $category = Category::factory()->create(['name' => 'Gadgets']);
    $headers = appCategoryHeaders(createMotherAdmin());

    $this->get(route('admin.categories.index'), $headers)
        ->assertOk()
        ->assertJsonPath('props.categories.0.name', 'Gadgets');

    $this->get(route('admin.categories.create'), $headers)
        ->assertOk()
        ->assertJsonPath('component', 'admin/categories/create');

    $this->get(route('admin.categories.edit', $category), $headers)
        ->assertOk()
        ->assertJsonPath('props.category.name', 'Gadgets');
});

test('creating and editing a category from the app saves it with its uploaded image', function () {
    Storage::fake('public');
    $headers = appCategoryHeaders(createMotherAdmin());

    $this->post(route('admin.categories.store'), appCategoryForm([
        'image' => UploadedFile::fake()->image('banner.jpg', 1600, 400),
    ]), $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Category created.');

    $category = Category::where('slug', 'home-decor')->firstOrFail();
    expect($category->image)->toStartWith('/storage/categories/')
        ->and($category->icon)->toBe('lamp')
        ->and($category->color)->toBe('teal');

    // An edit with a new image is a multipart POST with _method=PUT, as the CMS sends it.
    $this->post(route('admin.categories.update', $category), [
        ...appCategoryForm(['name' => 'Home & Living', 'color' => '#336699']),
        'image' => UploadedFile::fake()->image('new.jpg', 1600, 400),
        '_method' => 'PUT',
    ], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Category updated.');

    expect($category->fresh()->name)->toBe('Home & Living')
        ->and($category->fresh()->color)->toBe('#336699');
});

test('the CMS category rules still refuse a bad category from the app', function () {
    Category::factory()->create(['slug' => 'home-decor']);

    $this->post(route('admin.categories.store'), appCategoryForm(['color' => 'not-a-colour']), appCategoryHeaders(createMotherAdmin()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['slug', 'color']);

    expect(Category::count())->toBe(1);
});

test('a category still used by products cannot be deleted from the app, and the blocking products are listed', function () {
    $category = Category::factory()->create(['name' => 'Shoes']);
    $product = Product::factory()->create(['category_id' => $category->id, 'name' => 'Loafer']);

    $this->delete(route('admin.categories.destroy', $category), [], appCategoryHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('flash.toast.type', 'error')
        ->assertJsonPath('flash.toast.products.0.id', $product->id)
        ->assertJsonPath('flash.toast.products.0.name', 'Loafer');

    expect(Category::whereKey($category->id)->exists())->toBeTrue();
});

test('deleting, bulk actions and reordering work from the app', function () {
    $headers = appCategoryHeaders(createMotherAdmin());
    [$single, $first, $second] = Category::factory()->count(3)->create();

    $this->delete(route('admin.categories.destroy', $single), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Category deleted.');

    $this->post(route('admin.categories.reorder'), ['ids' => [$second->id, $first->id]], $headers)->assertOk();
    expect($second->fresh()->sort_order)->toBe(0)
        ->and($first->fresh()->sort_order)->toBe(1);

    $this->patch(route('admin.categories.updateStatusMany'), ['ids' => [$first->id, $second->id], 'active' => false], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 category(ies) deactivated.');
    expect($first->fresh()->is_active)->toBeFalse();

    $this->delete(route('admin.categories.destroyMany'), ['ids' => [$first->id, $second->id]], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 category(ies) deleted.');

    expect(Category::count())->toBe(0);
});

test('the categories permission still decides who may change categories from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['categories' => ['view']]]);
    $category = Category::factory()->create();
    $headers = appCategoryHeaders($viewer);

    $this->get(route('admin.categories.index'), $headers)->assertOk();
    $this->post(route('admin.categories.store'), appCategoryForm(), $headers)->assertForbidden();
    $this->delete(route('admin.categories.destroy', $category), [], $headers)->assertForbidden();
    $this->post(route('admin.categories.reorder'), ['ids' => [$category->id]], $headers)->assertForbidden();

    expect(Category::count())->toBe(1);
});
