<?php

declare(strict_types=1);

/*
 * DISC-118: the native CMS app reads the Sub-categories pages and creates,
 * edits (including the image), deletes and bulk-updates sub-categories
 * through the CMS's own controller, SubCategoryRequest rules and
 * sub_categories permissions — and one still used by products stays
 * undeletable.
 */

use App\Models\Admin;
use App\Models\Category;
use App\Models\Product;
use App\Models\SubCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appSubCategoryHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

/** @return array<string, mixed> */
function appSubCategoryForm(Category $category, array $overrides = []): array
{
    return [
        'name' => 'Table Lamps',
        'slug' => 'table-lamps',
        'category_id' => $category->id,
        'description' => 'Lamps for desks',
        'meta_title' => '',
        'meta_description' => '',
        'sort_order' => 3,
        'is_active' => 1,
        ...$overrides,
    ];
}

test('the app can read the sub-category list and the forms', function () {
    $subCategory = SubCategory::factory()->create(['name' => 'Earbuds']);
    $headers = appSubCategoryHeaders(createMotherAdmin());

    $this->get(route('admin.sub-categories.index', ['status' => 'active']), $headers)
        ->assertOk()
        ->assertJsonPath('props.subCategories.data.0.name', 'Earbuds')
        ->assertJsonPath('props.subCategories.data.0.category.id', $subCategory->category_id);

    $this->get(route('admin.sub-categories.create'), $headers)
        ->assertOk()
        ->assertJsonPath('component', 'admin/sub-categories/create');

    $this->get(route('admin.sub-categories.edit', $subCategory), $headers)
        ->assertOk()
        ->assertJsonPath('props.subCategory.name', 'Earbuds');
});

test('creating and editing a sub-category from the app saves it with its uploaded image', function () {
    Storage::fake('public');
    $category = Category::factory()->create();
    $headers = appSubCategoryHeaders(createMotherAdmin());

    $this->post(route('admin.sub-categories.store'), appSubCategoryForm($category, [
        'image' => UploadedFile::fake()->image('lamp.jpg', 400, 400),
    ]), $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Sub-category created.');

    $subCategory = SubCategory::where('slug', 'table-lamps')->firstOrFail();
    expect($subCategory->image)->toStartWith('/storage/sub-categories/')
        ->and($subCategory->category_id)->toBe($category->id)
        ->and($subCategory->sort_order)->toBe(3);

    // An edit with a new image is a multipart POST with _method=PUT, as the CMS sends it.
    $this->post(route('admin.sub-categories.update', $subCategory), [
        ...appSubCategoryForm($category, ['name' => 'Desk Lamps', 'is_active' => 0]),
        'image' => UploadedFile::fake()->image('new.jpg', 400, 400),
        '_method' => 'PUT',
    ], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Sub-category updated.');

    expect($subCategory->fresh()->name)->toBe('Desk Lamps')
        ->and($subCategory->fresh()->is_active)->toBeFalse();
});

test('the CMS sub-category rules still refuse a bad sub-category from the app', function () {
    $category = Category::factory()->create(['slug' => 'lighting']);

    $this->post(route('admin.sub-categories.store'), appSubCategoryForm($category, ['slug' => 'lighting', 'category_id' => '']), appSubCategoryHeaders(createMotherAdmin()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['slug', 'category_id']);

    expect(SubCategory::count())->toBe(0);
});

test('a sub-category still used by products cannot be deleted from the app, and the blocking products are listed', function () {
    $subCategory = SubCategory::factory()->create(['name' => 'Sneakers']);
    $product = Product::factory()->create(['category_id' => $subCategory->category_id, 'sub_category_id' => $subCategory->id, 'name' => 'Runner']);

    $this->delete(route('admin.sub-categories.destroy', $subCategory), [], appSubCategoryHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('flash.toast.type', 'error')
        ->assertJsonPath('flash.toast.products.0.id', $product->id)
        ->assertJsonPath('flash.toast.products.0.name', 'Runner');

    expect(SubCategory::whereKey($subCategory->id)->exists())->toBeTrue();
});

test('deleting and bulk actions work from the app', function () {
    $headers = appSubCategoryHeaders(createMotherAdmin());
    [$single, $first, $second] = SubCategory::factory()->count(3)->create();

    $this->delete(route('admin.sub-categories.destroy', $single), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Sub-category deleted.');

    $this->patch(route('admin.sub-categories.updateStatusMany'), ['ids' => [$first->id, $second->id], 'active' => false], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 sub-category(ies) deactivated.');
    expect($first->fresh()->is_active)->toBeFalse();

    $this->delete(route('admin.sub-categories.destroyMany'), ['ids' => [$first->id, $second->id]], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 sub-category(ies) deleted.');

    expect(SubCategory::count())->toBe(0);
});

test('the sub-categories permission still decides who may change sub-categories from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['sub_categories' => ['view']]]);
    $subCategory = SubCategory::factory()->create();
    $headers = appSubCategoryHeaders($viewer);

    $this->get(route('admin.sub-categories.index'), $headers)->assertOk();
    $this->post(route('admin.sub-categories.store'), appSubCategoryForm($subCategory->category), $headers)->assertForbidden();
    $this->delete(route('admin.sub-categories.destroy', $subCategory), [], $headers)->assertForbidden();
    $this->patch(route('admin.sub-categories.updateStatusMany'), ['ids' => [$subCategory->id], 'active' => false], $headers)->assertForbidden();

    expect(SubCategory::count())->toBe(1);
});
