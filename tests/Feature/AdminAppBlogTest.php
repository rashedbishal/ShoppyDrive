<?php

declare(strict_types=1);

/*
 * DISC-151: Admin › Blog from the native CMS app — the list, a post's edit
 * form, adding/saving (with the featured image) and deleting a post, and the
 * bulk publish/unpublish and delete, all through the CMS's own BlogController
 * and its blog create/update/delete permissions.
 */

use App\Models\Admin;
use App\Models\Blog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appBlogHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appBlogAdmin(array $permissions): Admin
{
    return Admin::create(['name' => 'Writer', 'email' => 'writer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => $permissions]);
}

test('the app reads the blog list and a post\'s edit form', function () {
    $post = Blog::factory()->create(['title' => 'Monsoon picks', 'slug' => 'monsoon-picks']);
    Blog::factory()->create(['title' => 'Eid gifts', 'slug' => 'eid-gifts']);
    $headers = appBlogHeaders(appBlogAdmin(['blog' => ['view', 'update']]));

    $this->get(route('admin.blogs.index', ['search' => 'Monsoon']), $headers)->assertOk()
        ->assertJsonPath('component', 'admin/blogs/index')
        ->assertJsonPath('props.blogs.total', 1)
        ->assertJsonPath('props.blogs.data.0.slug', 'monsoon-picks');
    $this->get(route('admin.blogs.edit', $post), $headers)->assertOk()
        ->assertJsonPath('props.blog.slug', 'monsoon-picks')
        ->assertJsonStructure(['props' => ['blog' => ['published_at_input']]]);
});

test('the app adds a post with its featured image, saves it and returns validation errors', function () {
    Storage::fake('public');
    $headers = appBlogHeaders(appBlogAdmin(['blog' => ['view', 'create', 'update']]));

    $this->post(route('admin.blogs.store'), ['title' => '', 'slug' => '', 'content' => ''], $headers)->assertUnprocessable()
        ->assertJsonPath('errors.title.0', 'The title field is required.');

    $this->post(route('admin.blogs.store'), [
        'title' => 'Rainy Day Deals',
        'slug' => 'Rainy Day Deals',
        'content' => '<h2>Umbrellas</h2><p>Half price.</p><script>alert(1)</script>',
        'featured_image' => UploadedFile::fake()->image('cover.jpg', 1280, 720),
        'is_published' => '1',
        'published_at' => '',
    ], $headers)->assertOk()
        ->assertJsonPath('flash.success', 'Blog post created.')
        ->assertJsonPath('redirect', route('admin.blogs.index'));

    $post = Blog::where('slug', 'rainy-day-deals')->firstOrFail();
    expect($post->is_published)->toBeTrue()
        ->and($post->published_at)->not->toBeNull()
        ->and($post->featured_image)->toStartWith('/storage/blogs/');

    $this->post(route('admin.blogs.update', $post), [
        '_method' => 'PUT',
        'title' => 'Rainy Day Deals',
        'slug' => 'rainy-day-deals',
        'content' => '<p>Updated.</p>',
        'is_published' => '0',
        'published_at' => '2026-12-25T10:30',
    ], $headers)->assertOk()
        ->assertJsonPath('flash.success', 'Blog post updated.');

    $post->refresh();
    expect($post->content)->toBe('<p>Updated.</p>')
        ->and($post->is_published)->toBeFalse()
        ->and($post->featured_image)->toStartWith('/storage/blogs/');
});

test('the app\'s blog actions follow the CMS permissions, including the bulk ones', function () {
    $first = Blog::factory()->create(['is_published' => false]);
    $second = Blog::factory()->create(['is_published' => false]);
    $viewer = appBlogHeaders(appBlogAdmin(['blog' => ['view']]));

    $this->get(route('admin.blogs.edit', $first), $viewer)->assertForbidden();
    $this->post(route('admin.blogs.store'), ['title' => 'x', 'slug' => 'x', 'content' => '<p>x</p>'], $viewer)->assertForbidden();
    $this->patch(route('admin.blogs.updateStatusMany'), ['ids' => [$first->id], 'active' => true], $viewer)->assertForbidden();
    $this->delete(route('admin.blogs.destroy', $first), [], $viewer)->assertForbidden();
    $this->delete(route('admin.blogs.destroyMany'), ['ids' => [$first->id]], $viewer)->assertForbidden();
    expect(Blog::count())->toBe(2)->and($first->fresh()->is_published)->toBeFalse();

    $editor = appBlogHeaders(appBlogAdmin(['blog' => ['view', 'update', 'delete']]));
    $this->patch(route('admin.blogs.updateStatusMany'), ['ids' => [$first->id, $second->id], 'active' => true], $editor)->assertOk()
        ->assertJsonPath('flash.success', '2 blog(s) published.');
    expect($first->fresh()->is_published)->toBeTrue();

    $this->delete(route('admin.blogs.destroy', $first), [], $editor)->assertOk()
        ->assertJsonPath('flash.success', 'Blog post deleted.');
    $this->delete(route('admin.blogs.destroyMany'), ['ids' => [$second->id]], $editor)->assertOk()
        ->assertJsonPath('flash.success', '1 blog post(s) deleted.');
    expect(Blog::count())->toBe(0);
});
