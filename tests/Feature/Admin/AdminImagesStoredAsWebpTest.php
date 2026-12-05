<?php

declare(strict_types=1);

use App\Models\Blog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Setting;
use App\Models\SubCategory;
use App\Services\ImageOptimizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

/**
 * DISC-159: every admin image upload (except a GIF, the site logo and the
 * favicon) is stored as WebP, even when the WebP comes out larger; a WebP
 * upload is treated exactly as before; customer uploads are unchanged.
 */

/**
 * A real image file (content-sniffed like a genuine upload), one flat colour:
 * the kind of graphic whose WebP copy comes out larger than the original, so
 * without DISC-159 it would be kept as uploaded.
 */
function flatImageUpload(string $format, string $name, int $size = 300): UploadedFile
{
    $image = imagecreate($size, $size);
    imagecolorallocate($image, 10, 120, 200);
    $path = tempnam(sys_get_temp_dir(), 'flat-image');

    match ($format) {
        'png' => imagepng($image, $path, 9),
        'bmp' => imagebmp($image, $path),
        'avif' => imagepalettetotruecolor($image) && imageavif($image, $path),
        'webp' => imagepalettetotruecolor($image) && imagewebp($image, $path, 80),
        'gif' => imagegif($image, $path),
    };

    return new UploadedFile($path, $name, null, null, true);
}

function storedPublicPath(string $url): string
{
    return str_replace('/storage/', '', $url);
}

beforeEach(function () {
    Storage::fake('public');
});

test('admin uploads store PNG and BMP as WebP even when the WebP is larger', function (string $format) {
    $upload = flatImageUpload($format, "flat.{$format}");

    $path = app(ImageOptimizer::class)->store($upload, 'products', alwaysWebp: true);

    expect($path)->toEndWith('.webp')
        ->and(getimagesize(Storage::disk('public')->path($path))[2])->toBe(IMAGETYPE_WEBP)
        ->and(getimagesize(Storage::disk('public')->path($path))[0])->toBe(300);
})->with(['png', 'bmp']);

test('admin uploads store AVIF as WebP', function () {
    if (! function_exists('imageavif') || ! function_exists('imagecreatefromavif')) {
        $this->markTestSkipped('This PHP build has no AVIF support in GD.');
    }

    $path = app(ImageOptimizer::class)->store(flatImageUpload('avif', 'photo.avif'), 'categories', alwaysWebp: true);

    expect($path)->toEndWith('.webp')
        ->and(getimagesize(Storage::disk('public')->path($path))[2])->toBe(IMAGETYPE_WEBP);
});

test('a WebP admin upload is stored exactly as it would have been before', function () {
    $disk = Storage::disk('public');
    $upload = flatImageUpload('webp', 'already.webp');

    $before = app(ImageOptimizer::class)->store($upload, 'products');
    $after = app(ImageOptimizer::class)->store($upload, 'products', alwaysWebp: true);

    expect(pathinfo($after, PATHINFO_EXTENSION))->toBe(pathinfo($before, PATHINFO_EXTENSION))
        ->and($disk->get($after) === $disk->get($before))->toBeTrue();
});

test('a GIF and an image the server cannot read are still stored as uploaded', function (Closure $makeUpload, string $extension) {
    $upload = $makeUpload();
    $originalBytes = (string) file_get_contents($upload->getRealPath());

    $path = app(ImageOptimizer::class)->store($upload, 'products', alwaysWebp: true);

    expect(pathinfo($path, PATHINFO_EXTENSION))->toBe($extension)
        ->and(Storage::disk('public')->get($path) === $originalBytes)->toBeTrue();
})->with([
    'gif' => [fn () => flatImageUpload('gif', 'animated.gif'), 'gif'],
    'corrupt jpeg' => [function () {
        $path = tempnam(sys_get_temp_dir(), 'corrupt');
        file_put_contents($path, "\xFF\xD8\xFF\xE0 not really a jpeg");

        return new UploadedFile($path, 'broken.jpg', 'image/jpeg', null, true);
    }, 'jpg'],
]);

test('without the admin option a flat PNG keeps today\'s behaviour (customer uploads)', function () {
    $path = app(ImageOptimizer::class)->store(flatImageUpload('png', 'avatar.png'), 'avatars');

    expect($path)->toEndWith('.png');
});

test('a brand logo PNG and a category BMP are saved as WebP through the admin routes', function () {
    actingAs(createAdmin(), 'admin');

    $this->post(route('admin.brands.store'), ['name' => 'Acme', 'slug' => 'acme', 'logo' => flatImageUpload('png', 'logo.png')])
        ->assertRedirect(route('admin.brands.index'));
    $this->post(route('admin.categories.store'), ['name' => 'Lamps', 'slug' => 'lamps', 'is_active' => true, 'image' => flatImageUpload('bmp', 'lamps.bmp')])
        ->assertSessionHasNoErrors();

    expect(Brand::query()->where('slug', 'acme')->value('logo'))->toEndWith('.webp')
        ->and(Category::query()->where('slug', 'lamps')->value('image'))->toEndWith('.webp');
});

test('a rich-text image and a blog featured image in BMP are accepted and saved as WebP', function () {
    actingAs(createAdmin(), 'admin');

    $url = $this->post(route('admin.content-images.store'), ['image' => flatImageUpload('bmp', 'inline.bmp')])
        ->assertOk()
        ->json('url');

    $this->post(route('admin.blogs.store'), [
        'title' => 'Guide', 'slug' => 'guide', 'content' => '<p>Body</p>', 'is_published' => false,
        'featured_image' => flatImageUpload('bmp', 'cover.bmp'),
    ])->assertSessionHasNoErrors();

    expect($url)->toEndWith('.webp')
        ->and(Blog::query()->where('slug', 'guide')->value('featured_image'))->toEndWith('.webp');
});

test('a product photo PNG and a video thumbnail BMP are saved as WebP', function () {
    $category = Category::factory()->create();
    $subCategory = SubCategory::factory()->create(['category_id' => $category->id]);
    actingAs(createAdmin(), 'admin');

    $this->post(route('admin.products.store'), [
        'stock_password' => 'password',
        'name' => 'Lamp', 'slug' => 'lamp',
        'short_description' => 'A lamp.', 'description' => '<p>A lamp.</p>',
        'category_id' => $category->id, 'sub_category_id' => $subCategory->id,
        'price' => 100, 'stock_quantity' => 0,
        'images' => [flatImageUpload('png', 'lamp.png'), fakeMp4Upload()],
        'media_posters' => [1 => flatImageUpload('bmp', 'poster.bmp')],
    ])->assertSessionHasNoErrors();

    $media = Product::query()->where('slug', 'lamp')->firstOrFail()->media()->orderBy('sort_order')->get();

    expect($media[0]->path)->toEndWith('.webp')
        ->and($media[1]->type)->toBe('video')
        ->and($media[1]->poster)->toEndWith('.webp');
});

test('the site logo is still stored in its own format, for email', function () {
    actingAs(createMotherAdmin(), 'admin');

    $this->put(route('admin.settings.update'), ['logo' => flatImageUpload('png', 'logo.png')])->assertSessionHasNoErrors();

    expect(Setting::query()->where('key', 'logo')->value('value'))->toEndWith('.png');
});

test('an SVG is still refused', function () {
    actingAs(createAdmin(), 'admin');

    $svg = tempnam(sys_get_temp_dir(), 'svg');
    file_put_contents($svg, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');

    $this->post(route('admin.content-images.store'), ['image' => new UploadedFile($svg, 'x.svg', 'image/svg+xml', null, true)])
        ->assertSessionHasErrors('image');
    $this->post(route('admin.brands.store'), ['name' => 'Bad', 'slug' => 'bad', 'logo' => new UploadedFile($svg, 'x.png', 'image/png', null, true)])
        ->assertSessionHasErrors('logo');
});
