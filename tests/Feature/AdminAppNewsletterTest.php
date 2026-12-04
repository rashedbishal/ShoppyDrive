<?php

declare(strict_types=1);

/*
 * DISC-154: Admin › Newsletter from the native CMS app — the subscriber list,
 * removing a subscriber, the compose page and queueing a custom or
 * product-promotion send, all through the CMS's own NewsletterController and
 * its newsletter view/create/delete permissions.
 */

use App\Models\Admin;
use App\Models\NewsletterSubscriber;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appNewsletterHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appNewsletterAdmin(array $permissions): Admin
{
    return Admin::create(['name' => 'Marketer', 'email' => 'marketer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => $permissions]);
}

function appNewsletterSubscriber(string $email, bool $active = true): NewsletterSubscriber
{
    return NewsletterSubscriber::create(['email' => $email, 'token' => uniqid(), 'is_active' => $active, 'subscribed_at' => now()]);
}

beforeEach(function () {
    $this->reader = appNewsletterSubscriber('reader@example.com');
    appNewsletterSubscriber('gone@example.com', false);
});

test('the app reads the subscriber list with its filters and the compose page', function () {
    Product::factory()->create(['name' => 'Tea Set', 'is_active' => true]);
    $headers = appNewsletterHeaders(appNewsletterAdmin(['newsletter' => ['view', 'create']]));

    $this->get(route('admin.newsletter.index'), $headers)->assertOk()
        ->assertJsonPath('component', 'admin/newsletter/index')
        ->assertJsonPath('props.total_active', 1)
        ->assertJsonPath('props.subscribers.total', 2);
    $this->get(route('admin.newsletter.index', ['status' => 'inactive', 'search' => 'gone']), $headers)->assertOk()
        ->assertJsonPath('props.subscribers.data.0.email', 'gone@example.com')
        ->assertJsonPath('props.subscribers.total', 1)
        ->assertJsonPath('props.filters.status', 'inactive');
    $this->get(route('admin.newsletter.compose'), $headers)->assertOk()
        ->assertJsonPath('component', 'admin/newsletter/compose')
        ->assertJsonPath('props.products.0.name', 'Tea Set')
        ->assertJsonPath('props.active_subscribers_count', 1)
        ->assertJsonPath('props.max_attachment_mb', 10)
        ->assertJsonStructure(['props' => ['max_video_attachment_mb']]);
});

test('the app queues a custom newsletter with attachments, with the CMS\'s own errors', function () {
    Bus::fake();
    Storage::fake('local');
    $headers = appNewsletterHeaders(appNewsletterAdmin(['newsletter' => ['view', 'create']]));

    $this->post(route('admin.newsletter.send'), ['type' => 'custom', 'subject' => '', 'body' => ''], $headers)
        ->assertStatus(422)
        ->assertJsonPath('errors.subject.0', 'The subject field is required.')
        ->assertJsonPath('errors.body.0', 'The body field is required.');

    $errors = $this->post(route('admin.newsletter.send'), [
        'type' => 'custom', 'subject' => 'Weekly', 'body' => '<p>Hi</p>',
        'attachments' => [UploadedFile::fake()->create('huge.pdf', 11 * 1024, 'application/pdf')],
    ], $headers)->assertStatus(422)->json('errors');
    expect($errors['attachments.0'][0])->toStartWith('Attachments must be 10 MB or smaller');
    Bus::assertNothingBatched();

    $this->post(route('admin.newsletter.send'), [
        'type' => 'custom', 'subject' => 'Weekly', 'body' => '<p>Hi</p>',
        'attachments' => [UploadedFile::fake()->create('flyer.pdf', 20, 'application/pdf'), UploadedFile::fake()->image('photo.jpg')],
    ], $headers)->assertOk()
        ->assertJsonPath('flash.success', 'Newsletter queued for 1 subscribers in 1 message(s). One goes out every 5 minutes, so this send takes about 0 minutes.');

    Bus::assertBatchCount(1);
    expect(Storage::disk('local')->allFiles('newsletter-attachments'))->toHaveCount(2);
});

test('the app queues a product promotion and gets the CMS\'s image check', function () {
    Bus::fake();
    $product = Product::factory()->create(['is_active' => true]);
    $headers = appNewsletterHeaders(appNewsletterAdmin(['newsletter' => ['view', 'create']]));

    $this->post(route('admin.newsletter.send'), ['type' => 'product_promotion', 'subject' => 'New', 'product_id' => $product->id, 'selected_image' => 'https://elsewhere.test/x.jpg'], $headers)
        ->assertStatus(422)
        ->assertJsonPath('errors.selected_image.0', "Choose one of this product's images.");
    Bus::assertNothingBatched();

    $this->post(route('admin.newsletter.send'), ['type' => 'product_promotion', 'subject' => 'New', 'product_id' => $product->id], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', fn (string $message) => str_starts_with($message, 'Newsletter queued for 1 subscribers'));
    Bus::assertBatchCount(1);
});

test('newsletter permissions hold for the app', function () {
    Bus::fake();
    $viewer = appNewsletterHeaders(appNewsletterAdmin(['newsletter' => ['view']]));

    $this->get(route('admin.newsletter.compose'), $viewer)->assertForbidden();
    $this->post(route('admin.newsletter.send'), ['type' => 'custom', 'subject' => 'Weekly', 'body' => '<p>Hi</p>'], $viewer)->assertForbidden();
    $this->delete(route('admin.newsletter.destroy', $this->reader), [], $viewer)->assertForbidden();
    Bus::assertNothingBatched();
    expect($this->reader->fresh())->not->toBeNull();

    $remover = appNewsletterHeaders(appNewsletterAdmin(['newsletter' => ['view', 'delete']]));
    $this->delete(route('admin.newsletter.destroy', $this->reader), [], $remover)->assertOk()
        ->assertJsonPath('flash.success', 'Subscriber removed.');
    expect($this->reader->fresh())->toBeNull();
});
