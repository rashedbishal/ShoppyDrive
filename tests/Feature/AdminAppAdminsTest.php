<?php

declare(strict_types=1);

/*
 * DISC-142: Admin › Admins from the native CMS app — the account list, the
 * add and edit forms (permission matrix, phone logins), creating an admin,
 * saving one, deleting one and signing a phone out, all through the CMS's own
 * AdminController with its unchanged rules: only the mother admin creates or
 * manages other admins, everyone may edit their own account, nobody else
 * touches the mother's.
 */

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appAdminsHeaders(Admin $admin, string $device = 'Pixel 8'): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken($device)->plainTextToken];
}

function appAdminsStaff(array $permissions = ['orders' => ['view']]): Admin
{
    return Admin::create(['name' => 'Staff Member', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => $permissions]);
}

test('the app reads the admin list and the add and edit forms', function () {
    $mother = createMotherAdmin();
    $staff = appAdminsStaff();
    $staff->createToken('Galaxy A15');
    $headers = appAdminsHeaders($mother);

    $this->get(route('admin.admins.index'), $headers)->assertOk()->assertJsonPath('props.admins.1.id', $staff->id);
    $this->get(route('admin.admins.create'), $headers)->assertOk()
        ->assertJsonPath('component', 'admin/admins/create')
        ->assertJsonPath('props.sectionCatalog.0.sections.0.key', fn ($key) => is_string($key));
    $this->get(route('admin.admins.edit', $staff), $headers)->assertOk()
        ->assertJsonPath('props.adminUser.permissions.orders.0', 'view')
        ->assertJsonPath('props.appLogins.0.device', 'Galaxy A15');
});

test('the mother creates, saves and deletes an admin from the app', function () {
    $headers = appAdminsHeaders(createMotherAdmin());
    $password = 'Unique-App-Passw0rd!x';

    $this->post(route('admin.admins.store'), ['name' => '', 'email' => 'not-an-email', 'password' => 'x', 'password_confirmation' => 'y'], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name', 'email', 'password']);

    $this->post(route('admin.admins.store'), [
        'name' => 'New Staff',
        'email' => 'new-staff@example.com',
        'password' => $password,
        'password_confirmation' => $password,
        'permissions' => ['orders' => ['view', 'update'], 'made_up' => ['view'], 'products' => ['view', 'fly']],
    ], $headers)->assertOk()->assertJsonPath('flash.success', 'Admin account created successfully.');

    $created = Admin::where('email', 'new-staff@example.com')->firstOrFail();
    expect($created->permissions)->toEqualCanonicalizing(['orders' => ['view', 'update'], 'products' => ['view']])
        ->and($created->is_mother)->toBeFalse();

    $this->putJson(route('admin.admins.update', $created), ['name' => 'Renamed', 'email' => 'new-staff@example.com', 'password' => '', 'password_confirmation' => '', 'permissions' => ['orders' => ['view']]], $headers)
        ->assertOk()->assertJsonPath('flash.success', 'Admin account updated successfully.');
    expect($created->fresh()->name)->toBe('Renamed')->and($created->fresh()->permissions)->toBe(['orders' => ['view']]);

    $this->delete(route('admin.admins.destroy', $created), [], $headers)->assertOk()->assertJsonPath('flash.success', 'Admin account deleted successfully.');
    expect(Admin::whereKey($created->id)->exists())->toBeFalse();
});

test('a staff admin edits only their own account from the app and cannot grant themselves sections', function () {
    $mother = createMotherAdmin();
    $staff = appAdminsStaff();
    $other = appAdminsStaff();
    $headers = appAdminsHeaders($staff);

    $this->get(route('admin.admins.create'), $headers)->assertForbidden();
    $this->post(route('admin.admins.store'), ['name' => 'X', 'email' => 'x@example.com', 'password' => 'a', 'password_confirmation' => 'a'], $headers)->assertForbidden();
    $this->get(route('admin.admins.edit', $other), $headers)->assertForbidden();
    $this->get(route('admin.admins.edit', $mother), $headers)->assertForbidden();
    $this->putJson(route('admin.admins.update', $other), ['name' => 'Hijack', 'email' => $other->email], $headers)->assertForbidden();
    $this->delete(route('admin.admins.destroy', $other), [], $headers)->assertOk()->assertJsonPath('flash.error', 'Only the mother admin can delete other admin accounts.');
    expect(Admin::whereKey($other->id)->exists())->toBeTrue();

    $this->putJson(route('admin.admins.update', $staff), ['name' => 'Me', 'email' => $staff->email, 'permissions' => ['settings' => ['view', 'update']]], $headers)->assertOk();
    expect($staff->fresh()->name)->toBe('Me')->and($staff->fresh()->permissions)->toBe(['orders' => ['view']]);
});

test('changing your own password in the app needs the current one and ends every app login', function () {
    $staff = appAdminsStaff();
    $headers = appAdminsHeaders($staff);
    $staff->createToken('Tablet');
    $password = 'Unique-App-Passw0rd!y';

    $this->putJson(route('admin.admins.update', $staff), ['name' => $staff->name, 'email' => $staff->email, 'password' => $password, 'password_confirmation' => $password, 'current_password' => 'wrong'], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['current_password']);
    expect(PersonalAccessToken::count())->toBe(2);

    $this->putJson(route('admin.admins.update', $staff), ['name' => $staff->name, 'email' => $staff->email, 'password' => $password, 'password_confirmation' => $password, 'current_password' => 'password'], $headers)
        ->assertOk();
    expect(Hash::check($password, $staff->fresh()->password))->toBeTrue()
        ->and(PersonalAccessToken::count())->toBe(0);

    $this->app['auth']->forgetGuards();
    $this->get(route('admin.admins.index'), $headers)->assertUnauthorized();
});

test('the app signs a phone out with the same rule as editing the account', function () {
    $mother = createMotherAdmin();
    $staff = appAdminsStaff();
    $other = appAdminsStaff();
    $otherPhone = $other->createToken('Other phone')->accessToken;
    $motherPhone = $mother->createToken('Mother phone')->accessToken;

    $staffHeaders = appAdminsHeaders($staff);
    $this->delete(route('admin.admins.app-logins.destroy', [$other, $otherPhone->id]), [], $staffHeaders)->assertForbidden();
    $this->delete(route('admin.admins.app-logins.destroy', [$mother, $motherPhone->id]), [], $staffHeaders)->assertForbidden();

    $this->app['auth']->forgetGuards();
    $this->delete(route('admin.admins.app-logins.destroy', [$other, $otherPhone->id]), [], appAdminsHeaders($mother))
        ->assertOk()->assertJsonPath('flash.success', 'Signed out of the CMS app on Other phone.');
    expect(PersonalAccessToken::whereKey($otherPhone->id)->exists())->toBeFalse()
        ->and(PersonalAccessToken::whereKey($motherPhone->id)->exists())->toBeTrue();
});
