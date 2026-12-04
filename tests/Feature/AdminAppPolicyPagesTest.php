<?php

declare(strict_types=1);

/*
 * DISC-150: Admin › Policy & Info Pages from the native CMS app — the list,
 * a page's edit form and saving it through the CMS's own PageController
 * (pages view/update permissions, `pages` purifier profile), and the shared
 * rich-text editor's image upload (ContentImageController).
 */

use App\Console\Commands\GenerateSitemapCommand;
use App\Models\Admin;
use App\Models\Page;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

afterEach(function () {
    @unlink(GenerateSitemapCommand::path());
});

/** @return array<string, string> */
function appPolicyPagesHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appPolicyPagesAdmin(array $permissions): Admin
{
    return Admin::create(['name' => 'Editor', 'email' => 'editor-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => $permissions]);
}

test('the app reads the pages list and a page\'s edit form', function () {
    $terms = Page::where('slug', 'terms')->firstOrFail();
    $headers = appPolicyPagesHeaders(appPolicyPagesAdmin(['pages' => ['view', 'update']]));

    $this->get(route('admin.pages.index'), $headers)->assertOk()
        ->assertJsonPath('component', 'admin/pages/index')
        ->assertJsonCount(count(Page::ADMIN_EDITABLE_SLUGS), 'props.pages')
        ->assertJsonPath('props.pages.0.slug', 'privacy-policy');
    $this->get(route('admin.pages.edit', $terms), $headers)->assertOk()
        ->assertJsonPath('props.page.slug', 'terms')
        ->assertJsonPath('props.publicUrl', url('/terms'));
});

test('the app saves a page, sanitized like the website, and returns its validation errors', function () {
    $faq = Page::where('slug', 'faq')->firstOrFail();
    $headers = appPolicyPagesHeaders(appPolicyPagesAdmin(['pages' => ['view', 'update']]));

    $this->put(route('admin.pages.update', $faq), ['title' => '', 'content' => '<p>x</p>'], $headers)->assertUnprocessable()
        ->assertJsonPath('errors.title.0', 'The title field is required.');

    $this->put(route('admin.pages.update', $faq), [
        'title' => 'Questions',
        'content' => '<h2>Orders</h2><h3>How long?</h3><p>Two days.</p><script>alert(1)</script>',
        'meta_title' => '',
        'meta_description' => '',
        'is_published' => false,
    ], $headers)->assertOk()
        ->assertJsonPath('flash.success', '"Questions" saved.')
        ->assertJsonPath('redirect', route('admin.pages.index'));

    $faq->refresh();
    expect($faq->title)->toBe('Questions')
        ->and($faq->content)->toContain('<h3>How long?</h3>')->not->toContain('<script')
        ->and($faq->is_published)->toBeFalse();
});

test('the app\'s page save and image upload follow the CMS permissions', function () {
    Storage::fake('public');
    $terms = Page::where('slug', 'terms')->firstOrFail();
    $viewer = appPolicyPagesHeaders(appPolicyPagesAdmin(['pages' => ['view']]));

    $this->get(route('admin.pages.edit', $terms), $viewer)->assertForbidden();
    $this->put(route('admin.pages.update', $terms), ['title' => 'Hijacked', 'content' => '<p>x</p>'], $viewer)->assertForbidden();
    $this->post(route('admin.content-images.store'), ['image' => UploadedFile::fake()->image('inline.jpg', 800, 600)], $viewer)->assertForbidden();
    expect($terms->fresh()->title)->not->toBe('Hijacked');

    $editor = appPolicyPagesHeaders(appPolicyPagesAdmin(['pages' => ['view', 'update']]));
    $url = $this->post(route('admin.content-images.store'), ['image' => UploadedFile::fake()->image('inline.jpg', 800, 600)], $editor)
        ->assertOk()->json('url');
    expect($url)->toStartWith('/storage/content-images/');
    Storage::disk('public')->assertExists(str_replace('/storage/', '', $url));

    $this->post(route('admin.content-images.store'), ['image' => UploadedFile::fake()->create('doc.pdf', 100, 'application/pdf')], $editor)
        ->assertUnprocessable()->assertJsonValidationErrors('image');
});
