<?php

declare(strict_types=1);

/*
 * Admin › Settings › Video Upload Size Limits: the largest video, in whole MB,
 * for product galleries (at most 100), homepage hero slides (at most 100) and
 * newsletter attachments (at most 18). Until saved, each keeps the limit that
 * applied before the setting existed (10, 2 and 10 MB).
 */

use App\Models\Admin;
use App\Models\Category;
use App\Models\HeroSlide;
use App\Models\NewsletterSubscriber;
use App\Models\Product;
use App\Models\Setting;
use App\Models\SubCategory;
use App\Rules\WebVideo;
use App\Support\VideoUploadLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function setVideoLimit(string $key, int $megabytes): void
{
    Setting::updateOrCreate(['key' => $key], ['value' => $megabytes, 'group' => 'uploads']);
}

/** @return array<string, mixed> */
function videoLimitProductPayload(string $slug, UploadedFile $video): array
{
    $category = Category::factory()->create();
    $subCategory = SubCategory::factory()->create(['category_id' => $category->id]);

    return [
        'stock_password' => 'x',
        'name' => 'Video Product', 'slug' => $slug,
        'short_description' => 'A short description.',
        'description' => '<p>A full description.</p>',
        'category_id' => $category->id, 'sub_category_id' => $subCategory->id,
        'price' => 100, 'stock_quantity' => 10,
        'images' => [$video],
    ];
}

/** @return array<string, mixed> */
function videoLimitHeroPayload(string $title, UploadedFile $media): array
{
    return ['title' => $title, 'image' => $media, 'is_active' => '1', 'sort_order' => '1'];
}

function sendNewsletterWithAttachment(UploadedFile $file): TestResponse
{
    return test()->post(route('admin.newsletter.send'), [
        'type' => 'custom',
        'subject' => 'Spring catalogue',
        'body' => '<p>New season</p>',
        'attachments' => [$file],
    ]);
}

beforeEach(function () {
    $this->admin = createAdmin(['password' => bcrypt('x')]);
});

// ── Settings page ────────────────────────────────────────────────────────────

test('the settings page shows the earlier limits as defaults until they are changed', function () {
    actingAs($this->admin, 'admin')->get(route('admin.settings.edit'))
        ->assertInertia(fn ($page) => $page
            ->where('videoUploadLimits.0.key', VideoUploadLimits::PRODUCTS_KEY)
            ->where('videoUploadLimits.0.value', 10)
            ->where('videoUploadLimits.0.max', 100)
            ->where('videoUploadLimits.1.key', VideoUploadLimits::HERO_SLIDES_KEY)
            ->where('videoUploadLimits.1.value', 2)
            ->where('videoUploadLimits.1.max', 100)
            ->where('videoUploadLimits.2.key', VideoUploadLimits::NEWSLETTER_KEY)
            ->where('videoUploadLimits.2.value', 10)
            ->where('videoUploadLimits.2.max', 18));
});

test('an admin can save each limit up to its ceiling, and the page shows what was saved', function () {
    actingAs($this->admin, 'admin')
        ->put(route('admin.settings.update'), [
            VideoUploadLimits::PRODUCTS_KEY => '100',
            VideoUploadLimits::HERO_SLIDES_KEY => '100',
            VideoUploadLimits::NEWSLETTER_KEY => '18',
        ])
        ->assertSessionHasNoErrors();

    expect(VideoUploadLimits::products())->toBe(100)
        ->and(VideoUploadLimits::heroSlides())->toBe(100)
        ->and(VideoUploadLimits::newsletter())->toBe(18)
        ->and(Setting::where('key', VideoUploadLimits::PRODUCTS_KEY)->value('value'))->toBe(100);

    $this->get(route('admin.settings.edit'))
        ->assertInertia(fn ($page) => $page
            ->where('videoUploadLimits.0.value', 100)
            ->where('videoUploadLimits.1.value', 100)
            ->where('videoUploadLimits.2.value', 18));
});

test('a limit must be a whole number of MB from 1 to its ceiling', function (string $key, string $value, string $label, int $ceiling) {
    actingAs($this->admin, 'admin')
        ->put(route('admin.settings.update'), [$key => $value])
        ->assertSessionHasErrors([$key => "Enter a whole number of megabytes from 1 to {$ceiling} for {$label}."]);

    expect(Setting::where('key', $key)->exists())->toBeFalse();
})->with([
    'products: zero' => [VideoUploadLimits::PRODUCTS_KEY, '0', 'Product videos', 100],
    'products: empty' => [VideoUploadLimits::PRODUCTS_KEY, '', 'Product videos', 100],
    'products: over 100' => [VideoUploadLimits::PRODUCTS_KEY, '101', 'Product videos', 100],
    'products: decimal' => [VideoUploadLimits::PRODUCTS_KEY, '10.5', 'Product videos', 100],
    'products: negative' => [VideoUploadLimits::PRODUCTS_KEY, '-5', 'Product videos', 100],
    'products: plus sign' => [VideoUploadLimits::PRODUCTS_KEY, '+5', 'Product videos', 100],
    'products: with unit' => [VideoUploadLimits::PRODUCTS_KEY, '10MB', 'Product videos', 100],
    'products: exponent' => [VideoUploadLimits::PRODUCTS_KEY, '1e2', 'Product videos', 100],
    'products: leading zero' => [VideoUploadLimits::PRODUCTS_KEY, '010', 'Product videos', 100],
    'products: text' => [VideoUploadLimits::PRODUCTS_KEY, 'ten', 'Product videos', 100],
    'hero slides: zero' => [VideoUploadLimits::HERO_SLIDES_KEY, '0', 'Homepage hero slide videos', 100],
    'hero slides: over 100' => [VideoUploadLimits::HERO_SLIDES_KEY, '101', 'Homepage hero slide videos', 100],
    'newsletter: zero' => [VideoUploadLimits::NEWSLETTER_KEY, '0', 'Newsletter video attachments', 18],
    'newsletter: over 18' => [VideoUploadLimits::NEWSLETTER_KEY, '19', 'Newsletter video attachments', 18],
]);

test('saving another settings field leaves the video limits alone', function () {
    setVideoLimit(VideoUploadLimits::PRODUCTS_KEY, 40);

    actingAs($this->admin, 'admin')
        ->put(route('admin.settings.update'), ['site_name' => 'ShoppyDrive'])
        ->assertSessionHasNoErrors();

    expect(VideoUploadLimits::products())->toBe(40);
});

test('an admin without the settings permission cannot change a limit', function () {
    $staff = Admin::create(['name' => 'Limited', 'email' => 'limited-video@example.com', 'password' => 'password', 'permissions' => ['products' => ['view', 'create', 'update']]]);

    actingAs($staff, 'admin')
        ->put(route('admin.settings.update'), [VideoUploadLimits::PRODUCTS_KEY => '50'])
        ->assertForbidden();

    expect(VideoUploadLimits::products())->toBe(10);
});

test('a stored value outside the allowed range is never used as is', function (mixed $stored, int $expected) {
    setVideoLimit(VideoUploadLimits::NEWSLETTER_KEY, 0);
    Setting::where('key', VideoUploadLimits::NEWSLETTER_KEY)->update(['value' => json_encode($stored)]);

    expect(VideoUploadLimits::newsletter())->toBe($expected);
})->with([
    'above the ceiling' => [500, 18],
    'zero' => [0, 10],
    'negative' => [-3, 10],
    'text' => ['lots', 10],
]);

// ── Product videos ───────────────────────────────────────────────────────────

test('a product video follows the saved limit instead of the old 10 MB', function () {
    setVideoLimit(VideoUploadLimits::PRODUCTS_KEY, 12);
    actingAs($this->admin, 'admin');

    $this->post(route('admin.products.store'), videoLimitProductPayload('within-limit', fakeMp4Upload(totalBytes: 12 * 1024 * 1024)))
        ->assertSessionHasNoErrors();

    $this->post(route('admin.products.store'), videoLimitProductPayload('over-limit', fakeMp4Upload(totalBytes: 12 * 1024 * 1024 + 1)))
        ->assertSessionHasErrors(['images.0' => 'Videos must be 12 MB or smaller. '.WebVideo::HOW_TO_FIX.' If it is still too big, shorten the clip.']);

    expect(Product::where('slug', 'within-limit')->exists())->toBeTrue()
        ->and(Product::where('slug', 'over-limit')->exists())->toBeFalse();
});

test('the product form is given the saved limit', function () {
    setVideoLimit(VideoUploadLimits::PRODUCTS_KEY, 25);

    actingAs($this->admin, 'admin')->get(route('admin.products.create'))
        ->assertInertia(fn ($page) => $page->where('maxVideoMb', 25));
});

// ── Hero slide videos ────────────────────────────────────────────────────────

test('a hero slide video follows the saved limit, including above the 15 MB image limit', function () {
    Storage::fake('public');
    setVideoLimit(VideoUploadLimits::HERO_SLIDES_KEY, 20);
    actingAs($this->admin, 'admin');

    $this->post(route('admin.hero-slides.store'), videoLimitHeroPayload('Within', UploadedFile::fake()->create('clip.webm', 20 * 1024, 'video/webm')))
        ->assertSessionHasNoErrors();

    $this->post(route('admin.hero-slides.store'), videoLimitHeroPayload('Over', UploadedFile::fake()->create('clip.webm', 20 * 1024 + 1, 'video/webm')))
        ->assertSessionHasErrors(['image' => 'Videos must be 20 MB or smaller. '.WebVideo::HOW_TO_FIX.' If it is still too big, shorten the clip.']);

    expect(HeroSlide::where('title', 'Within')->exists())->toBeTrue()
        ->and(HeroSlide::where('title', 'Over')->exists())->toBeFalse();
});

test('a hero slide image stays limited to 15 MB whatever the video limit is', function () {
    Storage::fake('public');
    setVideoLimit(VideoUploadLimits::HERO_SLIDES_KEY, 100);
    actingAs($this->admin, 'admin');

    $this->post(route('admin.hero-slides.store'), videoLimitHeroPayload('Big Image', UploadedFile::fake()->image('hero.jpg', 1920, 1080)->size(15 * 1024 + 1)))
        ->assertSessionHasErrors(['image' => 'Images must be 15 MB or smaller.']);

    expect(HeroSlide::where('title', 'Big Image')->exists())->toBeFalse();
});

test('the hero slide forms are given the saved limit', function () {
    setVideoLimit(VideoUploadLimits::HERO_SLIDES_KEY, 6);
    $slide = HeroSlide::create(['title' => 'Existing', 'image' => '/storage/hero-slides/a.jpg', 'is_active' => true, 'sort_order' => 1]);

    actingAs($this->admin, 'admin');

    $this->get(route('admin.hero-slides.create'))->assertInertia(fn ($page) => $page->where('max_video_mb', 6));
    $this->get(route('admin.hero-slides.edit', $slide))->assertInertia(fn ($page) => $page->where('max_video_mb', 6));
});

// ── Newsletter attachments ───────────────────────────────────────────────────

test('a newsletter video attachment follows the saved limit', function () {
    Mail::fake();
    Storage::fake('local');
    NewsletterSubscriber::create(['email' => 'reader@example.com', 'token' => 'reader-token', 'is_active' => true, 'subscribed_at' => now()]);
    setVideoLimit(VideoUploadLimits::NEWSLETTER_KEY, 18);
    actingAs($this->admin, 'admin');

    sendNewsletterWithAttachment(UploadedFile::fake()->create('clip.mp4', 18 * 1024, 'video/mp4'))
        ->assertSessionHasNoErrors();

    sendNewsletterWithAttachment(UploadedFile::fake()->create('clip.mp4', 18 * 1024 + 1, 'video/mp4'))
        ->assertSessionHasErrors(['attachments.0' => 'Video attachments must be 18 MB or smaller.']);
});

test('other newsletter attachments stay limited to 10 MB', function () {
    Mail::fake();
    Storage::fake('local');
    NewsletterSubscriber::create(['email' => 'reader@example.com', 'token' => 'reader-token', 'is_active' => true, 'subscribed_at' => now()]);
    setVideoLimit(VideoUploadLimits::NEWSLETTER_KEY, 18);
    actingAs($this->admin, 'admin');

    sendNewsletterWithAttachment(UploadedFile::fake()->create('catalogue.pdf', 10 * 1024, 'application/pdf'))
        ->assertSessionHasNoErrors();

    sendNewsletterWithAttachment(UploadedFile::fake()->create('catalogue.pdf', 10 * 1024 + 1, 'application/pdf'))
        ->assertSessionHasErrors(['attachments.0' => 'Attachments must be 10 MB or smaller (videos: up to 18 MB).']);
});

test('the newsletter compose page is given both attachment limits', function () {
    setVideoLimit(VideoUploadLimits::NEWSLETTER_KEY, 15);

    actingAs($this->admin, 'admin')->get(route('admin.newsletter.compose'))
        ->assertInertia(fn ($page) => $page->where('max_attachment_mb', 10)->where('max_video_attachment_mb', 15));
});
