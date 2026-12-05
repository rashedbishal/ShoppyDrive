<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductMedia;
use App\Models\SubCategory;
use App\Support\ImageVariants;
use App\Support\ProductStockToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

/*
 * DISC-107: a product video can carry a thumbnail (media_posters, by position
 * like media_alts), uploaded by the admin or captured from the video by the
 * admin's browser, so the storefront never has to load the video to show it.
 */

beforeEach(function () {
    Storage::fake('public');
    actingAs(createAdmin(), 'admin');

    $this->category = Category::factory()->create();
    $this->subCategory = SubCategory::factory()->create(['category_id' => $this->category->id]);
});

/**
 * A product with a photo first and a video second.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function posterProductPayload(array $overrides = []): array
{
    return array_merge([
        'stock_password' => 'password',
        'name' => 'Poster Product',
        'slug' => 'poster-product',
        'short_description' => 'A short description.',
        'description' => '<p>A full description.</p>',
        'category_id' => test()->category->id,
        'sub_category_id' => test()->subCategory->id,
        'price' => 500,
        'stock_quantity' => 10,
        'is_active' => true,
        'images' => [UploadedFile::fake()->image('front.jpg'), fakeMp4Upload()],
    ], $overrides);
}

function posterProduct(string $slug = 'poster-product'): Product
{
    return Product::where('slug', $slug)->firstOrFail();
}

function posterVideo(): ProductMedia
{
    return posterProduct()->media()->where('type', 'video')->sole();
}

/** @return list<string> the product's media paths in gallery order, as the edit form sends them back */
function posterMediaPaths(): array
{
    return posterProduct()->media()->orderBy('sort_order')->pluck('path')->all();
}

/** @param  array<string, mixed>  $overrides */
function updatePosterProduct(array $overrides): TestResponse
{
    return test()->put(route('admin.products.update', posterProduct()), posterProductPayload([
        'stock_token' => ProductStockToken::for(posterProduct()->fresh()),
        'images' => posterMediaPaths(),
        ...$overrides,
    ]));
}

function posterDiskPath(string $url): string
{
    return substr($url, strlen('/storage/'));
}

test('a video thumbnail is stored on the video as optimised WebP with smaller copies', function () {
    $this->post(route('admin.products.store'), posterProductPayload([
        'media_posters' => [null, UploadedFile::fake()->image('still.jpg', 1280, 720)],
    ]))->assertSessionHasNoErrors();

    $video = posterVideo();

    expect($video->poster)->toStartWith('/storage/products/')->toEndWith('.webp')
        ->and($video->toArray()['poster_srcset'])->toContain('-400w.webp 400w')
        ->and(posterProduct()->media()->where('type', 'image')->sole()->poster)->toBeNull();
    Storage::disk('public')->assertExists(posterDiskPath($video->poster));
    Storage::disk('public')->assertExists(ImageVariants::variantPath(posterDiskPath($video->poster), 400));
})->skip(fn () => ! function_exists('imagewebp'), 'GD without WebP');

test('a thumbnail sent for a photo is ignored and never stored', function () {
    $this->post(route('admin.products.store'), posterProductPayload())->assertSessionHasNoErrors();
    $filesWithoutThumbnail = count(Storage::disk('public')->allFiles('products'));

    $this->post(route('admin.products.store'), posterProductPayload([
        'name' => 'Second Product',
        'slug' => 'second-product',
        'media_posters' => [UploadedFile::fake()->image('still.jpg', 1280, 720), null],
    ]))->assertSessionHasNoErrors();

    expect(posterProduct('second-product')->media()->whereNotNull('poster')->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles('products'))->toHaveCount($filesWithoutThumbnail * 2);
});

test('a thumbnail is kept, replaced or removed by later saves, and a dropped one leaves the disk', function () {
    $this->post(route('admin.products.store'), posterProductPayload([
        'media_posters' => [null, UploadedFile::fake()->image('first.jpg', 1280, 720)],
    ]))->assertSessionHasNoErrors();
    $first = posterVideo()->poster;

    updatePosterProduct(['media_posters' => ['', $first]])->assertSessionHasNoErrors();

    expect(posterVideo()->poster)->toBe($first);

    updatePosterProduct(['media_posters' => ['', UploadedFile::fake()->image('second.jpg', 1280, 720)]])->assertSessionHasNoErrors();
    $second = posterVideo()->poster;

    expect($second)->not->toBe($first)->toStartWith('/storage/products/');
    Storage::disk('public')->assertExists(posterDiskPath($second));
    Storage::disk('public')->assertMissing(posterDiskPath($first));

    updatePosterProduct(['media_posters' => ['', '']])->assertSessionHasNoErrors();

    expect(posterVideo()->poster)->toBeNull();
    Storage::disk('public')->assertMissing(posterDiskPath($second));
});

test('a form that sends no thumbnails keeps every video\'s thumbnail', function () {
    $this->post(route('admin.products.store'), posterProductPayload([
        'media_posters' => [null, UploadedFile::fake()->image('still.jpg', 1280, 720)],
    ]))->assertSessionHasNoErrors();
    $poster = posterVideo()->poster;

    updatePosterProduct([])->assertSessionHasNoErrors();

    expect(posterVideo()->poster)->toBe($poster);
});

test('a kept thumbnail comes from the video itself, never from a path the form sends', function () {
    $this->post(route('admin.products.store'), posterProductPayload())->assertSessionHasNoErrors();
    Storage::disk('public')->put('products/someone-else.webp', 'other');

    updatePosterProduct(['media_posters' => ['', '/storage/products/someone-else.webp']])->assertSessionHasNoErrors();

    expect(posterVideo()->poster)->toBeNull();
});

test('changing only a video thumbnail moves the product\'s last-modified time', function () {
    $this->post(route('admin.products.store'), posterProductPayload())->assertSessionHasNoErrors();
    $before = posterProduct()->updated_at;
    $this->travel(1)->hours();

    updatePosterProduct(['media_posters' => ['', UploadedFile::fake()->image('still.jpg', 1280, 720)]])->assertSessionHasNoErrors();

    expect(posterProduct()->updated_at->greaterThan($before))->toBeTrue();
});

test('an invalid video thumbnail is refused and nothing is saved', function (Closure $poster, string $message) {
    $this->post(route('admin.products.store'), posterProductPayload([
        'media_posters' => [null, $poster()],
    ]))->assertSessionHasErrors(['media_posters.1' => $message]);

    expect(Product::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'not an image' => [fn () => UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf'), 'The video thumbnail must be a JPEG, PNG, WebP, AVIF or BMP image.'],
    'a GIF' => [fn () => UploadedFile::fake()->image('still.gif'), 'The video thumbnail must be a JPEG, PNG, WebP, AVIF or BMP image.'],
    'over 5MB' => [fn () => UploadedFile::fake()->image('still.jpg')->size(5 * 1024 + 1), 'Video thumbnails must be 5MB or smaller.'],
]);

test('a failed save removes the thumbnail it stored', function () {
    $this->withoutExceptionHandling();
    ProductMedia::creating(fn () => throw new RuntimeException('Simulated failure.'));

    expect(fn () => $this->post(route('admin.products.store'), posterProductPayload([
        'media_posters' => [null, UploadedFile::fake()->image('still.jpg', 1280, 720)],
    ])))->toThrow(RuntimeException::class, 'Simulated failure.');

    expect(Storage::disk('public')->allFiles())->toBe([]);
});
