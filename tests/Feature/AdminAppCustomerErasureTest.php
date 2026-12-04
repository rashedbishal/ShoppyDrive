<?php

declare(strict_types=1);

/*
 * DISC-135: Security › "Permanently delete a customer" from the native CMS
 * app. The app has no browser session, so the first password step's marker
 * is kept per app login (as DISC-111 did for permanent order deletion); the
 * rules are otherwise the CMS's own (CustomerErasureService, mother only).
 */

use App\Models\Admin;
use App\Models\User;
use App\Services\CustomerErasureService;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

const APP_ERASURE_PASSWORD = 'mother-secret';

/** @return array<string, string> */
function appErasurePhone(Admin $admin, string $device = 'Phone A'): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken($device)->plainTextToken];
}

/**
 * Each request from the phone starts with an empty session, as on the real
 * server (tests otherwise share one in-memory session between requests,
 * which would hide a marker that only lived in the session).
 */
function appErasureFreshRequest(): void
{
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
}

beforeEach(function () {
    $this->mother = createMotherAdmin(['password' => bcrypt(APP_ERASURE_PASSWORD)]);
    $this->customer = User::factory()->create(['name' => 'Erase Me', 'email' => 'erase-me@example.com']);
});

test('the mother admin finds a customer and sees what would be deleted', function () {
    $phone = appErasurePhone($this->mother);

    $this->get(route('admin.settings.security.customer-erasure.search', ['q' => 'erase-me']), $phone)
        ->assertOk()
        ->assertJsonPath('customers.0.id', $this->customer->id);

    $this->get(route('admin.settings.security.customer-erasure.summary', $this->customer->id), $phone)
        ->assertOk()
        ->assertJsonPath('orders', 0)
        ->assertJsonPath('addresses', 0);
});

test('the mother admin erases a customer from the app in two password steps', function () {
    $phone = appErasurePhone($this->mother);

    appErasureFreshRequest();
    $this->post(route('admin.settings.security.customer-erasure.confirm', $this->customer->id), ['password' => APP_ERASURE_PASSWORD], $phone)
        ->assertOk()
        ->assertJsonPath('confirmed', true);

    appErasureFreshRequest();
    $this->delete(route('admin.settings.security.customer-erasure.destroy', $this->customer->id), ['password' => APP_ERASURE_PASSWORD], $phone)
        ->assertOk()
        ->assertJsonPath('flash.success', "Customer #{$this->customer->id} and all their data were permanently deleted (0 orders, 0 files).");

    expect(User::withTrashed()->find($this->customer->id))->toBeNull();
});

test('a wrong first password is refused and leaves no confirmation', function () {
    $phone = appErasurePhone($this->mother);

    $this->post(route('admin.settings.security.customer-erasure.confirm', $this->customer->id), ['password' => 'wrong'], $phone)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'The password is incorrect.');

    $this->delete(route('admin.settings.security.customer-erasure.destroy', $this->customer->id), ['password' => APP_ERASURE_PASSWORD], $phone)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirmation');
    expect(User::find($this->customer->id))->not->toBeNull();
});

test('the app confirmation is single-use', function () {
    $phone = appErasurePhone($this->mother);

    $this->post(route('admin.settings.security.customer-erasure.confirm', $this->customer->id), ['password' => APP_ERASURE_PASSWORD], $phone)->assertOk();
    $this->delete(route('admin.settings.security.customer-erasure.destroy', $this->customer->id), ['password' => 'wrong'], $phone)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('password');

    $this->delete(route('admin.settings.security.customer-erasure.destroy', $this->customer->id), ['password' => APP_ERASURE_PASSWORD], $phone)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirmation');
    expect(User::find($this->customer->id))->not->toBeNull();
});

test('a confirmation made on one phone cannot be used from another, or for another customer', function () {
    $other = User::factory()->create();
    $phoneA = appErasurePhone($this->mother, 'Phone A');

    $this->post(route('admin.settings.security.customer-erasure.confirm', $this->customer->id), ['password' => APP_ERASURE_PASSWORD], $phoneA)->assertOk();

    $this->delete(route('admin.settings.security.customer-erasure.destroy', $this->customer->id), ['password' => APP_ERASURE_PASSWORD], appErasurePhone($this->mother, 'Phone B'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirmation');

    $this->delete(route('admin.settings.security.customer-erasure.destroy', $other->id), ['password' => APP_ERASURE_PASSWORD], $phoneA)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirmation');

    expect(User::whereKey([$this->customer->id, $other->id])->count())->toBe(2);
});

test('the app confirmation expires after 5 minutes', function () {
    $phone = appErasurePhone($this->mother);

    $this->post(route('admin.settings.security.customer-erasure.confirm', $this->customer->id), ['password' => APP_ERASURE_PASSWORD], $phone)->assertOk();
    $this->travel(CustomerErasureService::MARKER_TTL_SECONDS + 1)->seconds();

    $this->delete(route('admin.settings.security.customer-erasure.destroy', $this->customer->id), ['password' => APP_ERASURE_PASSWORD], $phone)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirmation');
    expect(User::find($this->customer->id))->not->toBeNull();
});

test('a browser confirmation still works as before, and a phone cannot use it', function () {
    actingAs($this->mother, 'admin')->postJson(route('admin.settings.security.customer-erasure.confirm', $this->customer->id), ['password' => APP_ERASURE_PASSWORD])->assertOk();

    $this->delete(route('admin.settings.security.customer-erasure.destroy', $this->customer->id), ['password' => APP_ERASURE_PASSWORD], appErasurePhone($this->mother))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirmation');

    actingAs($this->mother, 'admin')->postJson(route('admin.settings.security.customer-erasure.confirm', $this->customer->id), ['password' => APP_ERASURE_PASSWORD])->assertOk();
    actingAs($this->mother, 'admin')->delete(route('admin.settings.security.customer-erasure.destroy', $this->customer->id), ['password' => APP_ERASURE_PASSWORD])
        ->assertRedirect();
    expect(User::withTrashed()->find($this->customer->id))->toBeNull();
});

test('customer erasure stays mother-only in the app', function () {
    $staff = Admin::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => bcrypt(APP_ERASURE_PASSWORD), 'permissions' => ['security' => ['view'], 'customers' => ['view', 'delete']]]);
    $phone = appErasurePhone($staff);

    $this->get(route('admin.settings.security.customer-erasure.search', ['q' => 'erase']), $phone)->assertForbidden();
    $this->post(route('admin.settings.security.customer-erasure.confirm', $this->customer->id), ['password' => APP_ERASURE_PASSWORD], $phone)->assertForbidden();
    $this->delete(route('admin.settings.security.customer-erasure.destroy', $this->customer->id), ['password' => APP_ERASURE_PASSWORD], $phone)->assertForbidden();
    expect(User::find($this->customer->id))->not->toBeNull();
});
