<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use App\Models\SubCategory;
use App\Support\ProductStockToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

/*
 * DISC-158: the admin crops a saved product photo in the browser; the form
 * sends the cropped file at the same position the old photo had, with the
 * same alt text and default/hover choice. The saved product shows the new
 * picture in its place, keeps those settings, and the old file is removed.
 */

beforeEach(function () {
    Storage::fake('public');
    actingAs(createAdmin(), 'admin');

    $category = Category::factory()->create();
    $subCategory = SubCategory::factory()->create(['category_id' => $category->id]);

    $this->payload = [
        'stock_password' => 'password',
        'name' => 'Crop Product',
        'slug' => 'crop-product',
        'short_description' => 'A short description.',
        'description' => '<p>A full description.</p>',
        'category_id' => $category->id,
        'sub_category_id' => $subCategory->id,
        'price' => 500,
        'stock_quantity' => 10,
        'is_active' => true,
    ];
});

test('a cropped photo replaces the saved one in place and keeps its alt text and default/hover choice', function () {
    $this->post(route('admin.products.store'), [
        ...$this->payload,
        'images' => [UploadedFile::fake()->image('front.jpg', 1200, 1200), UploadedFile::fake()->image('side.jpg', 800, 600)],
        'media_alts' => ['Front view', 'Side view'],
        'primary_image_index' => 0,
        'hover_image_index' => 1,
    ])->assertSessionHasNoErrors();

    $product = Product::query()->where('slug', 'crop-product')->firstOrFail();
    [$oldFront, $side] = $product->media()->orderBy('sort_order')->pluck('path')->all();

    $this->put(route('admin.products.update', $product), [
        ...$this->payload,
        'stock_token' => ProductStockToken::for($product->fresh()),
        'images' => [UploadedFile::fake()->image('front.jpg', 1200, 900), $side],
        'media_alts' => ['Front view', 'Side view'],
        'primary_image_index' => 0,
        'hover_image_index' => 1,
    ])->assertSessionHasNoErrors();

    $media = $product->media()->orderBy('sort_order')->get();
    [$width, $height] = getimagesize(Storage::disk('public')->path(str_replace('/storage/', '', $media[0]->path)));

    expect($media)->toHaveCount(2)
        ->and($media[0]->path)->not->toBe($oldFront)
        ->and($media[0]->path)->toStartWith('/storage/products/')
        ->and([$width, $height])->toBe([1200, 900])
        ->and($media[0]->alt)->toBe('Front view')
        ->and($media[0]->is_primary)->toBeTrue()
        ->and($media[1]->path)->toBe($side)
        ->and($media[1]->alt)->toBe('Side view')
        ->and($media[1]->is_hover)->toBeTrue();

    Storage::disk('public')->assertMissing(str_replace('/storage/', '', $oldFront));
    Storage::disk('public')->assertExists(str_replace('/storage/', '', $side));
});
