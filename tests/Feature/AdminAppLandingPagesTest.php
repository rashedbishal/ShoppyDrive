<?php

declare(strict_types=1);

/*
 * DISC-153: Admin › Landing Pages from the native CMS app — the list, the
 * new-page form, each page's builder, saving (with the CMS's own section and
 * Bangla rules), the hero-slide and testimonial-image uploads, deleting, and
 * the bulk activate/deactivate and delete, all through the CMS's own
 * LandingPageController and its landing_pages create/update/delete permissions.
 */

use App\Models\Admin;
use App\Models\LandingPage;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appLandingHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appLandingAdmin(array $permissions): Admin
{
    return Admin::create(['name' => 'Marketer', 'email' => 'marketer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => $permissions]);
}

function appLandingPage(Product $product, string $slug, bool $active = true): LandingPage
{
    return LandingPage::create([
        'title' => ucfirst($slug), 'slug' => $slug, 'product_id' => $product->id, 'is_active' => $active,
        'sections' => LandingPage::defaultSections(),
    ]);
}

beforeEach(function () {
    $this->product = Product::factory()->create(['name' => 'Tea Set', 'is_active' => true, 'price' => 500]);
});

test('the app reads the landing page list, the new-page form and a page\'s builder', function () {
    $page = appLandingPage($this->product, 'tea-offer');
    $headers = appLandingHeaders(appLandingAdmin(['landing_pages' => ['view', 'create', 'update']]));

    $this->get(route('admin.landing-pages.index'), $headers)->assertOk()
        ->assertJsonPath('component', 'admin/landing-pages/index')
        ->assertJsonPath('props.pages.0.slug', 'tea-offer')
        ->assertJsonPath('props.pages.0.product.name', 'Tea Set');
    $this->get(route('admin.landing-pages.create'), $headers)->assertOk()
        ->assertJsonPath('component', 'admin/landing-pages/create')
        ->assertJsonPath('props.products.0.name', 'Tea Set');
    $this->get(route('admin.landing-pages.edit', $page), $headers)->assertOk()
        ->assertJsonPath('component', 'admin/landing-pages/edit')
        ->assertJsonPath('props.page.slug', 'tea-offer')
        ->assertJsonPath('props.sections.hero.cta_text', 'Order Now')
        ->assertJsonStructure(['props' => ['sectionsBn', 'products', 'productMedia', 'productVariants']]);
});

test('the app creates a page, saves the builder and gets the CMS\'s validation errors back', function () {
    $headers = appLandingHeaders(appLandingAdmin(['landing_pages' => ['view', 'create', 'update']]));

    $this->post(route('admin.landing-pages.store'), ['title' => '', 'slug' => 'Bad Slug', 'product_id' => $this->product->id], $headers)
        ->assertUnprocessable()
        ->assertJsonPath('errors.title.0', 'The title field is required.')
        ->assertJsonStructure(['errors' => ['slug']]);

    $this->post(route('admin.landing-pages.store'), [
        'title' => 'Tea Offer', 'slug' => 'tea-offer', 'product_id' => $this->product->id, 'is_active' => true,
        'max_order_quantity' => 5, 'bangla_enabled' => true, 'default_language' => 'bn',
    ], $headers)->assertOk()
        ->assertJsonPath('flash.success', 'Landing page created.')
        ->assertJsonPath('redirect', route('admin.landing-pages.index'));

    $page = LandingPage::where('slug', 'tea-offer')->firstOrFail();
    expect($page->max_order_quantity)->toBe(5)->and($page->bangla_enabled)->toBeTrue();

    $sections = $page->getSections();
    $sections['hero']['headline'] = 'Best tea set in town';
    $sections['faq']['items'] = [['question' => 'Is it glass?', 'answer' => 'Yes.']];
    $payload = [
        'title' => 'Tea Offer', 'slug' => 'tea-offer', 'product_id' => $this->product->id, 'is_active' => true,
        'max_order_quantity' => 5, 'bangla_enabled' => true, 'default_language' => 'bn',
        'sections' => $sections, 'title_bn' => 'চা অফার', 'sections_bn' => ['hero' => ['headline' => 'সেরা চা সেট']],
    ];

    $tooLong = $sections;
    $tooLong['testimonials']['items'] = [['name' => 'Rina', 'rating' => 5, 'text' => '<p>'.str_repeat('a', 401).'</p>']];
    $errors = $this->put(route('admin.landing-pages.update', $page), [...$payload, 'sections' => $tooLong], $headers)->assertUnprocessable()->json('errors');
    expect($errors['sections.testimonials.items.0.text'][0])->toBe('The review text can be at most 400 characters, not counting formatting.');

    $this->put(route('admin.landing-pages.update', $page), $payload, $headers)->assertOk()
        ->assertJsonPath('flash.success', 'Landing page saved.');

    $page->refresh();
    expect($page->getSections()['hero']['headline'])->toBe('Best tea set in town')
        ->and($page->getSections()['faq']['items'][0]['question'])->toBe('Is it glass?')
        ->and($page->title_bn)->toBe('চা অফার')
        ->and($page->banglaSections()['hero']['headline'])->toBe('সেরা চা সেট');
});

test('the app uploads a hero slide and a testimonial image and gets their paths back', function () {
    Storage::fake('public');
    $page = appLandingPage($this->product, 'tea-offer');
    $headers = appLandingHeaders(appLandingAdmin(['landing_pages' => ['view', 'update']]));

    $this->post(route('admin.landing-pages.slides.store', $page), ['image' => UploadedFile::fake()->image('slide.jpg', 1200, 800)], $headers)
        ->assertOk()->assertJsonStructure(['path']);
    expect($this->post(route('admin.landing-pages.slides.store', $page), ['image' => UploadedFile::fake()->image('slide.png')], $headers)->json('path'))
        ->toStartWith('/storage/landing-slides/');

    expect($this->post(route('admin.landing-pages.testimonial-images.store', $page), ['image' => UploadedFile::fake()->image('review.webp')], $headers)->json('path'))
        ->toStartWith('/storage/landing-testimonials/');
    $this->post(route('admin.landing-pages.testimonial-images.store', $page), ['image' => UploadedFile::fake()->image('big.jpg')->size(101)], $headers)
        ->assertUnprocessable()
        ->assertJsonPath('errors.image.0', 'Each image must be 100 KB or smaller (50 KB is ideal). Compress it, or export it as WebP or JPG, and try again.');
});

test('the app\'s landing page actions follow the CMS permissions, including the bulk ones', function () {
    Storage::fake('public');
    $first = appLandingPage($this->product, 'first', active: false);
    $second = appLandingPage($this->product, 'second', active: false);
    $viewer = appLandingHeaders(appLandingAdmin(['landing_pages' => ['view']]));

    $this->get(route('admin.landing-pages.create'), $viewer)->assertForbidden();
    $this->get(route('admin.landing-pages.edit', $first), $viewer)->assertForbidden();
    $this->post(route('admin.landing-pages.store'), ['title' => 'x', 'slug' => 'x', 'product_id' => $this->product->id], $viewer)->assertForbidden();
    $this->put(route('admin.landing-pages.update', $first), ['title' => 'x', 'slug' => 'first', 'product_id' => $this->product->id], $viewer)->assertForbidden();
    $this->post(route('admin.landing-pages.slides.store', $first), ['image' => UploadedFile::fake()->image('s.jpg')], $viewer)->assertForbidden();
    $this->post(route('admin.landing-pages.testimonial-images.store', $first), ['image' => UploadedFile::fake()->image('t.jpg')], $viewer)->assertForbidden();
    $this->patch(route('admin.landing-pages.updateStatusMany'), ['ids' => [$first->id], 'active' => true], $viewer)->assertForbidden();
    $this->delete(route('admin.landing-pages.destroy', $first), [], $viewer)->assertForbidden();
    $this->delete(route('admin.landing-pages.destroyMany'), ['ids' => [$first->id]], $viewer)->assertForbidden();
    expect(LandingPage::count())->toBe(2)->and($first->fresh()->is_active)->toBeFalse();

    $editor = appLandingHeaders(appLandingAdmin(['landing_pages' => ['view', 'update', 'delete']]));
    $this->patch(route('admin.landing-pages.updateStatusMany'), ['ids' => [$first->id, $second->id], 'active' => true], $editor)->assertOk()
        ->assertJsonPath('flash.success', '2 landing page(s) activated.');
    expect($first->fresh()->is_active)->toBeTrue();

    $this->delete(route('admin.landing-pages.destroy', $first), [], $editor)->assertOk()
        ->assertJsonPath('flash.success', 'Landing page deleted.');
    $this->delete(route('admin.landing-pages.destroyMany'), ['ids' => [$second->id]], $editor)->assertOk()
        ->assertJsonPath('flash.success', '1 landing page(s) deleted.');
    expect(LandingPage::count())->toBe(0);
});
