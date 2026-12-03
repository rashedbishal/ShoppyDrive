<?php

declare(strict_types=1);

/*
 * DISC-113: the native CMS app reads the Customers, Reviews and Contact
 * Messages pages and performs their CMS actions through the CMS's own
 * controllers, permissions and mother-password checks.
 */

use App\Mail\ReviewApprovedMail;
use App\Models\Admin;
use App\Models\ContactMessage;
use App\Models\Product;
use App\Models\Review;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appSectionHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appSectionStaff(array $permissions): Admin
{
    return Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => $permissions]);
}

function appPendingReview(): Review
{
    return Review::create([
        'product_id' => Product::factory()->create()->id,
        'user_id' => User::factory()->create()->id,
        'rating' => 4,
        'body' => 'A review waiting for approval.',
        'is_approved' => false,
    ]);
}

function appContactMessage(): ContactMessage
{
    return ContactMessage::create(['name' => 'Visitor', 'email' => 'visitor@example.com', 'subject' => 'Hello', 'message' => 'Hi']);
}

// ── Customers ──

test('the app can read the customer list and a customer page', function () {
    $customer = User::factory()->create(['name' => 'Rahim Uddin']);
    $headers = appSectionHeaders(createMotherAdmin());

    $this->get(route('admin.customers.index'), $headers)
        ->assertOk()
        ->assertJsonPath('component', 'admin/customers/index');

    $this->get(route('admin.customers.show', $customer), $headers)
        ->assertOk()
        ->assertJsonPath('component', 'admin/customers/show')
        ->assertJsonPath('props.customer.name', 'Rahim Uddin');
});

test('anonymizing and restoring a customer from the app needs the mother password', function () {
    $mother = createMotherAdmin(['password' => bcrypt('mother-secret')]);
    $customer = User::factory()->create(['name' => 'Real Name']);
    $headers = appSectionHeaders($mother);

    $this->delete(route('admin.customers.destroy', $customer), ['mother_password' => 'wrong'], $headers)
        ->assertUnprocessable()
        ->assertJsonPath('errors.mother_password', 'Incorrect mother admin password.');
    expect($customer->fresh()->anonymized_at)->toBeNull();

    $this->delete(route('admin.customers.destroy', $customer), ['mother_password' => 'mother-secret'], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Customer anonymized successfully. Their order and payment history has been preserved.');
    expect($customer->fresh()->anonymized_at)->not->toBeNull();

    $this->post(route('admin.customers.restore', $customer), ['mother_password' => 'mother-secret'], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Customer restored successfully.');
    expect($customer->fresh()->name)->toBe('Real Name');
});

test('the customers delete permission still decides who may anonymize from the app', function () {
    createMotherAdmin(['password' => bcrypt('mother-secret')]);
    $customer = User::factory()->create();
    $headers = appSectionHeaders(appSectionStaff(['customers' => ['view']]));

    $this->get(route('admin.customers.show', $customer), $headers)->assertOk();
    $this->delete(route('admin.customers.destroy', $customer), ['mother_password' => 'mother-secret'], $headers)->assertForbidden();

    expect($customer->fresh()->anonymized_at)->toBeNull();
});

// ── Reviews ──

test('the app can read reviews and approve one, emailing the customer', function () {
    Mail::fake();
    $review = appPendingReview();
    $headers = appSectionHeaders(createMotherAdmin());

    $this->get(route('admin.reviews.index'), $headers)
        ->assertOk()
        ->assertJsonPath('props.reviews.data.0.id', $review->id);

    $this->patch(route('admin.reviews.approve', $review), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Review approved.');

    expect($review->fresh()->is_approved)->toBeTrue();
    Mail::assertQueued(ReviewApprovedMail::class);
});

test('the app can reject and delete reviews', function () {
    $headers = appSectionHeaders(createMotherAdmin());
    $rejected = appPendingReview();
    $deleted = appPendingReview();

    $this->patch(route('admin.reviews.reject', $rejected), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Review rejected.');

    $this->delete(route('admin.reviews.destroy', $deleted), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Review deleted.');

    expect(Review::find($deleted->id))->toBeNull();
});

test('the reviews permission still decides who may act from the app', function () {
    $review = appPendingReview();
    $headers = appSectionHeaders(appSectionStaff(['reviews' => ['view']]));

    $this->get(route('admin.reviews.index'), $headers)->assertOk();
    $this->patch(route('admin.reviews.approve', $review), [], $headers)->assertForbidden();
    $this->delete(route('admin.reviews.destroy', $review), [], $headers)->assertForbidden();

    expect($review->fresh()->is_approved)->toBeFalse();
});

// ── Contact messages ──

test('the app can read contact messages, delete one and clear all', function () {
    $headers = appSectionHeaders(createMotherAdmin());
    $first = appContactMessage();
    appContactMessage();
    appContactMessage();

    $this->get(route('admin.contact-messages.index'), $headers)
        ->assertOk()
        ->assertJsonPath('component', 'admin/contact-messages/index');

    $this->delete(route('admin.contact-messages.destroy', $first), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Message deleted.');
    expect(ContactMessage::count())->toBe(2);

    $this->delete(route('admin.contact-messages.clear'), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'All messages cleared.');
    expect(ContactMessage::count())->toBe(0);
});

test('the contact messages permission still decides who may delete from the app', function () {
    $message = appContactMessage();
    $headers = appSectionHeaders(appSectionStaff(['contact_messages' => ['view']]));

    $this->get(route('admin.contact-messages.index'), $headers)->assertOk();
    $this->delete(route('admin.contact-messages.destroy', $message), [], $headers)->assertForbidden();
    $this->delete(route('admin.contact-messages.clear'), [], $headers)->assertForbidden();

    expect(ContactMessage::count())->toBe(1);
});
