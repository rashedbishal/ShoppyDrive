<?php

declare(strict_types=1);

/*
 * DISC-109: the native CMS app's login (Sanctum tokens) and its read-only
 * access to the CMS's own Dashboard and Orders page data.
 */

use App\Models\Admin;
use App\Support\DatabaseBackupFormat;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Activitylog\Models\Activity;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function appStaffAdmin(array $permissions): Admin
{
    return Admin::create([
        'name' => 'Staff Member',
        'email' => 'staff-'.uniqid().'@example.com',
        'password' => bcrypt('password'),
        'permissions' => $permissions,
    ]);
}

/** @return array<string, string> */
function appTokenHeaders(Admin $admin, string $device = 'Pixel 8'): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken($device)->plainTextToken];
}

// ── Login and logout ─────────────────────────────────────────────────────────

test('an admin logs in to the app with their CMS password and gets a token named after the phone', function () {
    $admin = createMotherAdmin(['email' => 'owner@example.com']);

    $response = $this->postJson(route('api.admin.v1.login'), [
        'email' => 'owner@example.com',
        'password' => 'password',
        'device_name' => 'Pixel 8',
    ]);

    $response->assertOk()
        ->assertJsonPath('admin.id', $admin->id)
        ->assertJsonPath('admin.is_mother', true);

    expect($response->json('token'))->toContain('|sdcms_')
        ->and($admin->tokens()->pluck('name')->all())->toBe(['Pixel 8'])
        ->and(Activity::where('event', 'login')->latest('id')->value('description'))
        ->toBe('Admin Mother Admin (owner@example.com) logged in to the CMS app on Pixel 8.');
});

test('a wrong password gets the website\'s own message and no token', function () {
    $admin = createMotherAdmin(['email' => 'owner@example.com']);

    $this->postJson(route('api.admin.v1.login'), [
        'email' => 'owner@example.com',
        'password' => 'wrong-password',
        'device_name' => 'Pixel 8',
    ])->assertUnprocessable()->assertJsonValidationErrors(['email' => 'Invalid admin credentials.']);

    expect($admin->tokens()->count())->toBe(0);
});

test('the phone name is required, so every login can be recognised on Admin › Admins', function () {
    createMotherAdmin(['email' => 'owner@example.com']);

    $this->postJson(route('api.admin.v1.login'), ['email' => 'owner@example.com', 'password' => 'password'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('device_name');
});

test('app login shares the website admin login\'s rate limit', function () {
    createMotherAdmin(['email' => 'owner@example.com']);

    foreach (range(1, 5) as $attempt) {
        $this->postJson(route('api.admin.v1.login'), ['email' => 'owner@example.com', 'password' => 'nope', 'device_name' => 'Pixel 8'])
            ->assertUnprocessable();
    }

    $this->postJson(route('api.admin.v1.login'), ['email' => 'owner@example.com', 'password' => 'password', 'device_name' => 'Pixel 8'])
        ->assertTooManyRequests();
});

test('logging out ends that phone\'s login and is recorded', function () {
    $admin = createMotherAdmin();
    $headers = appTokenHeaders($admin);

    $this->postJson(route('api.admin.v1.logout'), [], $headers)->assertNoContent();

    expect($admin->tokens()->count())->toBe(0)
        ->and(Activity::where('event', 'logout')->latest('id')->value('description'))->toContain('logged out of the CMS app');
});

test('"who am I" gives the sections and abilities this admin actually holds', function () {
    $staff = appStaffAdmin(['orders' => ['view', 'update']]);

    $this->getJson(route('api.admin.v1.me'), appTokenHeaders($staff))
        ->assertOk()
        ->assertJsonPath('admin.is_mother', false)
        ->assertJsonPath('sections.orders.abilities', ['view', 'update'])
        ->assertJsonPath('sections.products.abilities', [])
        ->assertJsonStructure(['brand_color']);
});

test('the app endpoints refuse a missing or ended login', function () {
    $this->getJson(route('api.admin.v1.me'))->assertUnauthorized();
    $this->getJson(route('api.admin.v1.me'), ['Authorization' => 'Bearer 1|not-a-real-token'])->assertUnauthorized();
});

// ── CMS page data with the app token ─────────────────────────────────────────

test('the app reads the Orders and Dashboard pages as the CMS\'s own page data', function (string $url, string $component) {
    $this->get($url, appTokenHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('component', $component);
})->with([
    'orders' => ['/admin/orders', 'admin/orders/index'],
    'trashed orders' => ['/admin/orders/trashed', 'admin/orders/trashed'],
    'dashboard' => ['/admin/dashboard', 'admin/dashboard'],
]);

test('the CMS\'s own section permissions still apply to the app', function () {
    $this->get('/admin/orders', appTokenHeaders(appStaffAdmin(['products' => ['view']])))
        ->assertForbidden();
});

test('only Dashboard and Orders, and approved actions, are open to the app', function () {
    $headers = appTokenHeaders(createMotherAdmin());

    // DISC-149 and DISC-155 opened Products; Database Backup stays on the website (owner decision 2026-12-04).
    $this->get('/admin/database-backup', $headers)
        ->assertForbidden()
        ->assertJsonPath('message', 'This section is not available in the app yet.');

    // DISC-110 opened the approved actions; anything outside that list is still refused.
    $this->post(route('admin.database-backup.download'), [], $headers)
        ->assertForbidden()
        ->assertJsonPath('message', 'This action is not available in the app yet.');
});

test('a wrong token never falls back to a browser login', function () {
    $admin = createMotherAdmin();

    actingAs($admin, 'admin')
        ->get('/admin/orders', ['Authorization' => 'Bearer 1|not-a-real-token'])
        ->assertUnauthorized()
        ->assertJsonPath('message', 'Your app login has ended. Please log in again.');
});

test('an app request never signs the browser login in or sets a remember-me cookie', function () {
    Event::fake([Login::class]);

    $response = $this->get('/admin/orders', appTokenHeaders(createMotherAdmin()))->assertOk();

    Event::assertNotDispatched(Login::class);
    expect(collect($response->headers->getCookies())->map->getName()->filter(fn (string $name): bool => str_starts_with($name, 'remember_'))->all())->toBe([]);
});

// ── Ending app logins ────────────────────────────────────────────────────────

test('changing an admin\'s password signs out their app on every phone', function () {
    $mother = createMotherAdmin();
    $staff = appStaffAdmin(['orders' => ['view']]);
    $staff->createToken('Phone A');
    $staff->createToken('Phone B');

    actingAs($mother, 'admin')
        ->put(route('admin.admins.update', $staff), [
            'name' => $staff->name,
            'email' => $staff->email,
            'password' => 'N3w-Strong-Passw0rd!',
            'password_confirmation' => 'N3w-Strong-Passw0rd!',
            'permissions' => ['orders' => ['view']],
        ])
        ->assertSessionHasNoErrors();

    expect($staff->tokens()->count())->toBe(0);
});

test('deleting an admin removes their app logins', function () {
    $staff = appStaffAdmin(['orders' => ['view']]);
    $staff->createToken('Phone A');

    actingAs(createMotherAdmin(), 'admin')->delete(route('admin.admins.destroy', $staff));

    expect(PersonalAccessToken::count())->toBe(0);
});

test('the admin edit page lists that admin\'s app logins', function () {
    $staff = appStaffAdmin(['orders' => ['view']]);
    $staff->createToken('Galaxy A15');

    actingAs(createMotherAdmin(), 'admin')
        ->get(route('admin.admins.edit', $staff))
        ->assertInertia(fn ($page) => $page->where('appLogins.0.device', 'Galaxy A15'));
});

test('signing out a phone follows the same rule as editing the account', function () {
    $mother = createMotherAdmin();
    $staff = appStaffAdmin(['orders' => ['view']]);
    $other = appStaffAdmin(['orders' => ['view']]);
    $motherPhone = $mother->createToken('Mother phone')->accessToken;
    $staffPhone = $staff->createToken('Staff phone')->accessToken;
    $otherPhone = $other->createToken('Other phone')->accessToken;

    // Someone else's phone, or the mother's: refused for a non-mother admin.
    actingAs($staff, 'admin')->delete(route('admin.admins.app-logins.destroy', [$other, $otherPhone->id]))->assertForbidden();
    actingAs($staff, 'admin')->delete(route('admin.admins.app-logins.destroy', [$mother, $motherPhone->id]))->assertForbidden();

    // Their own phone: allowed. Anyone's: allowed for the mother.
    actingAs($staff, 'admin')->delete(route('admin.admins.app-logins.destroy', [$staff, $staffPhone->id]))->assertRedirect();
    actingAs($mother, 'admin')->delete(route('admin.admins.app-logins.destroy', [$other, $otherPhone->id]))->assertRedirect();

    expect(PersonalAccessToken::pluck('name')->all())->toBe(['Mother phone'])
        ->and(Activity::where('event', 'app_logout')->count())->toBe(2);
});

test('a token can only be signed out through the admin it belongs to', function () {
    $mother = createMotherAdmin();
    $staff = appStaffAdmin(['orders' => ['view']]);
    $other = appStaffAdmin(['orders' => ['view']]);
    $otherPhone = $other->createToken('Other phone')->accessToken;

    actingAs($mother, 'admin')->delete(route('admin.admins.app-logins.destroy', [$staff, $otherPhone->id]))->assertNotFound();

    expect(PersonalAccessToken::count())->toBe(1);
});

test('database backups leave out app logins, like browser sessions', function () {
    expect(DatabaseBackupFormat::tables())->not->toContain('personal_access_tokens')->toContain('admins');
});
