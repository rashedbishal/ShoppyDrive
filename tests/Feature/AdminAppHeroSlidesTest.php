<?php

declare(strict_types=1);

/*
 * DISC-140: Admin › Hero Slides from the native CMS app — the list, the add
 * and edit forms, creating a slide (multipart, with its image), saving one
 * (JSON when no new media, keeping the current image and poster) and
 * deleting one, all through the CMS's own HeroSlideController (homepage
 * section permission).
 */

use App\Models\Admin;
use App\Models\HeroSlide;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appHeroHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

/**
 * Every field the app's slide form sends.
 *
 * @return array<string, mixed>
 */
function appHeroForm(array $overrides = []): array
{
    return array_merge(['title' => 'Monsoon Sale', 'eyebrow' => 'New', 'description' => 'Rain-ready gear', 'primary_cta_label' => 'Shop Now', 'primary_cta_href' => '/shop', 'is_active' => true, 'sort_order' => '2', 'stats' => [['label' => 'Delivery', 'value' => '24h']]], $overrides);
}

function appHeroSlide(): HeroSlide
{
    return HeroSlide::create(['title' => 'Old', 'image' => '/storage/hero-slides/old.webp', 'poster' => '/storage/hero-slides/poster.webp', 'is_active' => true, 'sort_order' => 0]);
}

test('the app reads the slide list and the add and edit forms', function () {
    $slide = appHeroSlide();
    $headers = appHeroHeaders(createMotherAdmin());

    $this->get(route('admin.hero-slides.index'), $headers)->assertOk()->assertJsonPath('props.slides.0.title', 'Old');
    $this->get(route('admin.hero-slides.create'), $headers)->assertOk()->assertJsonStructure(['props' => ['max_video_mb']]);
    $this->get(route('admin.hero-slides.edit', $slide), $headers)->assertOk()->assertJsonPath('props.slide.poster', '/storage/hero-slides/poster.webp');
});

test('the app creates, saves and deletes a slide with the CMS rules', function () {
    Storage::fake('public');
    $headers = appHeroHeaders(createMotherAdmin());

    $this->post(route('admin.hero-slides.store'), appHeroForm(['title' => '', 'stats' => [['label' => '', 'value' => 'x']]]), $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['title', 'image', 'stats.0.label']);

    $this->post(route('admin.hero-slides.store'), [...appHeroForm(), 'image' => UploadedFile::fake()->image('hero.png', 1920, 1080)], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Hero slide created.');
    $created = HeroSlide::firstOrFail();
    expect($created->image)->toStartWith('/storage/hero-slides/')->and($created->stats)->toBe([['label' => 'Delivery', 'value' => '24h']]);

    // No new media: the app sends JSON with the current paths, which are kept.
    $slide = appHeroSlide();
    $this->put(route('admin.hero-slides.update', $slide), appHeroForm(['title' => 'Eid Offers', 'is_active' => false, 'image' => $slide->image, 'poster' => $slide->poster]), $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Hero slide updated.');
    expect($slide->fresh())->title->toBe('Eid Offers')->is_active->toBeFalse()
        ->image->toBe('/storage/hero-slides/old.webp')->poster->toBe('/storage/hero-slides/poster.webp');

    // The poster's × sends it empty, which removes it.
    $this->put(route('admin.hero-slides.update', $slide), appHeroForm(['image' => $slide->image, 'poster' => null]), $headers)->assertOk();
    expect($slide->fresh()->poster)->toBeNull();

    $this->delete(route('admin.hero-slides.destroy', $slide), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Hero slide deleted.');
    expect(HeroSlide::find($slide->id))->toBeNull();
});

test('hero slides need the homepage permission from the app', function () {
    $slide = appHeroSlide();
    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer@example.com', 'password' => bcrypt('secret-pass'), 'permissions' => ['homepage' => ['view']]]);
    $outsider = Admin::create(['name' => 'Outsider', 'email' => 'outsider@example.com', 'password' => bcrypt('secret-pass'), 'permissions' => ['products' => ['view']]]);

    $this->get(route('admin.hero-slides.index'), appHeroHeaders($viewer))->assertOk();
    $this->put(route('admin.hero-slides.update', $slide), appHeroForm(['image' => $slide->image]), appHeroHeaders($viewer))->assertForbidden();
    $this->delete(route('admin.hero-slides.destroy', $slide), [], appHeroHeaders($viewer))->assertForbidden();
    $this->get(route('admin.hero-slides.index'), appHeroHeaders($outsider))->assertForbidden();

    expect($slide->fresh()->title)->toBe('Old');
});
