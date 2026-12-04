<?php

declare(strict_types=1);

/*
 * DISC-155: adding and editing a product from the native CMS app — the two
 * forms, the edit form's live stock re-read, and saving (variants built from
 * attributes, media uploads, the stock password and the stale-stock guard),
 * all through the CMS's own ProductController, ProductRequest and its
 * products create/update permissions.
 */

use App\Enums\AttributeType;
use App\Models\Admin;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Models\SubCategory;
use App\Support\ProductStockToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appProductFormHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appProductFormAdmin(array $abilities): Admin
{
    return Admin::create(['name' => 'Catalog', 'email' => 'catalog-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['products' => $abilities]]);
}

/** @return array<string, mixed> */
function appProductFormPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'App Kettle',
        'slug' => 'app-kettle',
        'short_description' => 'A kettle.',
        'description' => '<p>Boils water.</p>',
        'category_id' => test()->category->id,
        'sub_category_id' => test()->subCategory->id,
        'price' => 900,
        'stock_quantity' => 4,
        'low_stock_threshold' => 2,
        'is_active' => true,
    ], $overrides);
}

beforeEach(function () {
    Storage::fake('public');
    $this->category = Category::factory()->create(['name' => 'Kitchen']);
    $this->subCategory = SubCategory::factory()->create(['category_id' => $this->category->id, 'name' => 'Kettles']);
    $this->color = Attribute::create(['name' => 'Color', 'type' => AttributeType::COLOR, 'has_images' => true]);
    $this->red = AttributeValue::create(['attribute_id' => $this->color->id, 'value' => 'Red', 'color_hex' => '#ff0000']);
    $this->blue = AttributeValue::create(['attribute_id' => $this->color->id, 'value' => 'Blue', 'color_hex' => '#0000ff']);
});

test('the app reads the add form, the edit form and the live stock', function () {
    $product = Product::factory()->create(['name' => 'Old Kettle', 'cost_price' => 300, 'stock_quantity' => 7, 'category_id' => $this->category->id]);
    $headers = appProductFormHeaders(appProductFormAdmin(['view', 'create', 'update']));

    $this->get(route('admin.products.create'), $headers)->assertOk()
        ->assertJsonPath('component', 'admin/products/create')
        ->assertJsonPath('props.categories', fn (array $categories) => collect($categories)->contains('name', 'Kitchen'))
        ->assertJsonPath('props.subCategories', fn (array $subCategories) => collect($subCategories)->contains('name', 'Kettles'))
        ->assertJsonPath('props.variantAttributes', fn (array $attributes) => collect($attributes)->firstWhere('id', $this->color->id)['values'] === [
            ['id' => $this->blue->id, 'value' => 'Blue', 'color_hex' => '#0000ff'],
            ['id' => $this->red->id, 'value' => 'Red', 'color_hex' => '#ff0000'],
        ])
        ->assertJsonStructure(['props' => ['brands', 'maxVideoMb']]);
    $this->get(route('admin.products.edit', $product), $headers)->assertOk()
        ->assertJsonPath('component', 'admin/products/edit')
        ->assertJsonPath('props.product.name', 'Old Kettle')
        ->assertJsonPath('props.product.cost_price', fn ($cost) => (float) $cost === 300.0)
        ->assertJsonPath('props.stockToken', ProductStockToken::for($product))
        ->assertJsonStructure(['props' => ['stockStateUrl', 'product' => ['media', 'variants']]]);
    $this->get(route('admin.products.stock-state', $product), $headers)->assertOk()
        ->assertJsonPath('stock_quantity', 7)
        ->assertJsonPath('token', ProductStockToken::for($product));
});

test('the app adds a product with variants and media, with the CMS\'s own checks', function () {
    $headers = appProductFormHeaders(appProductFormAdmin(['view', 'create']));

    $errors = $this->post(route('admin.products.store'), ['name' => ''], $headers)->assertStatus(422)->json('errors');
    expect($errors)->toHaveKeys(['name', 'category_id', 'images']);

    $payload = appProductFormPayload([
        'variant_attribute_ids' => [$this->color->id],
        'variants' => [
            ['value_ids' => [$this->red->id], 'sku' => 'KET-RED', 'price' => 950, 'stock_quantity' => 3, 'is_default' => true],
            ['value_ids' => [$this->blue->id], 'sku' => 'KET-BLUE', 'price' => 990, 'stock_quantity' => 0, 'is_default' => false],
        ],
        'images' => [UploadedFile::fake()->image('red.jpg', 400, 400), UploadedFile::fake()->image('front.jpg', 400, 400)],
        'media_tags' => ["value:{$this->red->id}", ''],
        'media_alts' => ['Red kettle', ''],
        'primary_image_index' => 1,
    ]);

    // A new product that starts with stock needs the admin's password.
    $this->post(route('admin.products.store'), $payload, $headers)->assertStatus(422)
        ->assertJsonPath('errors.stock_password', 'Enter your password to change stock.');
    expect(Product::where('slug', 'app-kettle')->exists())->toBeFalse();

    $this->post(route('admin.products.store'), $payload + ['stock_password' => 'password', 'stock_reason' => 'First delivery'], $headers)->assertOk()
        ->assertJsonPath('flash.success', 'Product created.');

    $product = Product::where('slug', 'app-kettle')->with(['variants', 'media'])->sole();
    expect($product->variants)->toHaveCount(2)
        ->and($product->variants->firstWhere('is_default', true)->sku)->toBe('KET-RED')
        ->and($product->media)->toHaveCount(2)
        ->and($product->media->firstWhere('is_primary', true)->path)->toContain('/storage/products/')
        ->and($product->media->firstWhere('attribute_value_id', $this->red->id)->alt)->toBe('Red kettle');
});

test('the app edits a product, keeping media, with the stock password and the stale-stock guard', function () {
    $headers = appProductFormHeaders(appProductFormAdmin(['view', 'create', 'update']));
    $this->post(route('admin.products.store'), appProductFormPayload([
        'images' => [UploadedFile::fake()->image('front.jpg', 400, 400)], 'stock_password' => 'password',
    ]), $headers)->assertOk();
    $product = Product::where('slug', 'app-kettle')->with('media')->sole();
    $kept = $product->media->first()->path;
    $token = ProductStockToken::for($product);

    // A stock change needs the password.
    $this->put(route('admin.products.update', $product), appProductFormPayload(['stock_token' => $token, 'stock_quantity' => 9, 'images' => [$kept]]), $headers)
        ->assertStatus(422)->assertJsonStructure(['errors' => ['stock_password']]);

    $this->put(route('admin.products.update', $product), appProductFormPayload([
        'stock_token' => $token, 'name' => 'App Kettle Pro', 'stock_quantity' => 9, 'stock_password' => 'password',
        'images' => [$kept], 'media_alts' => ['Steel kettle'], 'specifications' => [['key' => 'Volume', 'value' => '1.7 L']],
    ]), $headers)->assertOk()
        ->assertJsonPath('flash.success', 'Product updated.');

    $product->refresh();
    expect($product->name)->toBe('App Kettle Pro')
        ->and($product->stock_quantity)->toBe(9)
        ->and($product->specifications)->toBe([['key' => 'Volume', 'value' => '1.7 L']])
        ->and($product->media()->sole()->only(['path', 'alt']))->toBe(['path' => $kept, 'alt' => 'Steel kettle']);

    // The token from before the stock changed is now stale.
    $this->put(route('admin.products.update', $product), appProductFormPayload(['stock_token' => $token, 'stock_quantity' => 9, 'images' => [$kept]]), $headers)
        ->assertStatus(422)->assertJsonStructure(['errors' => ['stock_token']]);
});

test('product form permissions hold for the app', function () {
    $product = Product::factory()->create();
    $viewer = appProductFormHeaders(appProductFormAdmin(['view']));

    $this->get(route('admin.products.create'), $viewer)->assertForbidden();
    $this->get(route('admin.products.edit', $product), $viewer)->assertForbidden();
    $this->post(route('admin.products.store'), appProductFormPayload(), $viewer)->assertForbidden();
    $this->put(route('admin.products.update', $product), appProductFormPayload(), $viewer)->assertForbidden();

    $creator = appProductFormHeaders(appProductFormAdmin(['view', 'create']));
    $this->get(route('admin.products.edit', $product), $creator)->assertForbidden();
    $this->put(route('admin.products.update', $product), appProductFormPayload(), $creator)->assertForbidden();
    expect(Product::where('slug', 'app-kettle')->exists())->toBeFalse();
});
