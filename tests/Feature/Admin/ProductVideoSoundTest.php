<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\LandingPage;
use App\Models\Product;
use App\Models\ProductMedia;
use App\Models\SubCategory;
use App\Support\ProductStockToken;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

/*
 * DISC-157: each product video has its own sound setting (`media_muted`, by
 * position like media_posters). New videos play with sound unless the admin
 * mutes them; a video with no audio track is always muted; a kept video keeps
 * its setting when the form doesn't send one; videos saved before this stay
 * muted.
 */

beforeEach(function () {
    Storage::fake('public');
    actingAs(createAdmin(), 'admin');

    $category = Category::factory()->create();
    $subCategory = SubCategory::factory()->create(['category_id' => $category->id]);

    $this->payload = [
        'stock_password' => 'password',
        'name' => 'Sound Product',
        'slug' => 'sound-product',
        'short_description' => 'A short description.',
        'description' => '<p>A full description.</p>',
        'category_id' => $category->id,
        'sub_category_id' => $subCategory->id,
        'price' => 500,
        'stock_quantity' => 10,
        'is_active' => true,
    ];
});

function soundProduct(): Product
{
    return Product::query()->where('slug', 'sound-product')->firstOrFail();
}

/** @return list<array{type: string, is_muted: bool, has_audio: bool|null}> */
function savedSound(): array
{
    return soundProduct()->media()->orderBy('sort_order')->get()
        ->map(fn (ProductMedia $media): array => ['type' => $media->type, 'is_muted' => $media->is_muted, 'has_audio' => $media->has_audio])
        ->all();
}

/** @param  array<string, mixed>  $overrides */
function createSoundProduct(array $overrides): void
{
    test()->post(route('admin.products.store'), [...test()->payload, ...$overrides])->assertSessionHasNoErrors();
}

/** @param  array<string, mixed>  $overrides */
function updateSoundProduct(array $overrides): void
{
    test()->put(route('admin.products.update', soundProduct()), [
        ...test()->payload,
        'stock_token' => ProductStockToken::for(soundProduct()->fresh()),
        ...$overrides,
    ])->assertSessionHasNoErrors();
}

test('a new video with sound plays with sound unless the admin mutes it', function (array $muted, bool $expected) {
    createSoundProduct([
        'images' => [UploadedFile::fake()->image('photo.jpg'), fakeMp4Upload(withAudio: true)],
        ...$muted,
    ]);

    expect(savedSound()[1])->toBe(['type' => 'video', 'is_muted' => $expected, 'has_audio' => true]);
})->with([
    'form sends nothing (default sound on)' => [[], false],
    'form says sound on' => [['media_muted' => [1 => '0']], false],
    'form says muted' => [['media_muted' => [1 => '1']], true],
]);

test('a video with no audio track is always saved muted', function () {
    createSoundProduct([
        'images' => [UploadedFile::fake()->image('photo.jpg'), fakeMp4Upload()],
        'media_muted' => [1 => '0'],
    ]);

    expect(savedSound()[1])->toBe(['type' => 'video', 'is_muted' => true, 'has_audio' => false]);
});

test('images ignore the sound setting', function () {
    createSoundProduct([
        'images' => [UploadedFile::fake()->image('photo.jpg')],
        'media_muted' => ['0'],
    ]);

    expect(savedSound()[0])->toBe(['type' => 'image', 'is_muted' => true, 'has_audio' => null]);
});

test('a kept video keeps its setting and audio check when the form sends none, and follows its own position when sent', function () {
    createSoundProduct([
        'images' => [UploadedFile::fake()->image('photo.jpg'), fakeMp4Upload(withAudio: true), fakeMp4Upload('second.mp4', withAudio: true)],
        'media_muted' => [1 => '1', 2 => '0'],
    ]);
    [$photo, $first, $second] = soundProduct()->media()->orderBy('sort_order')->pluck('path')->all();

    // An older app that sends no sound settings: nothing changes.
    updateSoundProduct(['images' => [$photo, $first, $second]]);

    expect(array_column(savedSound(), 'is_muted'))->toBe([true, true, false])
        ->and(array_column(savedSound(), 'has_audio'))->toBe([null, true, true]);

    // Reordered: each setting arrives at its video's new position.
    updateSoundProduct(['images' => [$photo, $second, $first], 'media_muted' => [1 => '0', 2 => '0']]);

    expect(soundProduct()->media()->orderBy('sort_order')->pluck('path')->all())->toBe([$photo, $second, $first])
        ->and(array_column(savedSound(), 'is_muted'))->toBe([true, false, false]);
});

test('a video saved before this change stays muted with its audio unknown', function () {
    createSoundProduct(['images' => [UploadedFile::fake()->image('photo.jpg')]]);
    $old = ProductMedia::query()->create([
        'product_id' => soundProduct()->id,
        'path' => '/storage/products/old.mp4',
        'type' => 'video',
        'sort_order' => 1,
    ])->fresh();

    expect($old->is_muted)->toBeTrue()
        ->and($old->has_audio)->toBeNull();

    updateSoundProduct(['images' => [soundProduct()->media()->where('type', 'image')->value('path'), '/storage/products/old.mp4']]);

    expect(savedSound()[1])->toBe(['type' => 'video', 'is_muted' => true, 'has_audio' => null]);
});

test('the sound setting must be true or false', function () {
    $this->post(route('admin.products.store'), [
        ...$this->payload,
        'images' => [UploadedFile::fake()->image('photo.jpg')],
        'media_muted' => ['loud'],
    ])->assertSessionHasErrors('media_muted.0');
});

test('the product page and a landing page tell each video whether it is muted', function () {
    createMotherAdmin();
    createSoundProduct([
        'images' => [UploadedFile::fake()->image('photo.jpg'), fakeMp4Upload(withAudio: true), fakeMp4Upload('silent.mp4')],
    ]);
    $page = LandingPage::create([
        'title' => 'Promo', 'slug' => 'sound-promo', 'product_id' => soundProduct()->id, 'is_active' => true,
        'sections' => LandingPage::defaultSections(),
    ]);
    auth('admin')->logout(); // a signed-in admin is sent to the dashboard

    $this->get(route('product.show', 'sound-product'))->assertOk()->assertInertia(fn ($inertia) => $inertia
        ->where('product.media.1.is_muted', false)
        ->where('product.media.2.is_muted', true));

    $this->get(route('lp.show', $page->slug))->assertOk()->assertInertia(fn ($inertia) => $inertia
        ->where('product.media.1.is_muted', false)
        ->where('product.media.2.is_muted', true));
});
