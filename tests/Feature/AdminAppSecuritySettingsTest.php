<?php

declare(strict_types=1);

/*
 * DISC-134: the native CMS app reads Admin > Security and saves its rate
 * limits and cron monitoring URL through SecuritySettingsController, whose
 * saves stay mother-only and whose ping URL only the mother admin is sent.
 */

use App\Models\Admin;
use App\Support\HeartbeatPing;
use App\Support\SecurityRateLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appSecurityHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appSecurityStaff(): Admin
{
    return Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['security' => ['view']]]);
}

/** @return array<string, int> */
function appSecurityDefaults(): array
{
    return array_map(fn (array $bounds): int => $bounds['default'], SecurityRateLimits::FIELDS);
}

test('the app reads the page, with the ping url only for the mother admin', function () {
    HeartbeatPing::save('https://hc-ping.com/secret-id');

    $this->get(route('admin.settings.security.edit'), appSecurityHeaders(appSecurityStaff()))
        ->assertOk()
        ->assertJsonPath('props.canEdit', false)
        ->assertJsonPath('props.heartbeatPingUrl', null)
        ->assertJsonPath('props.heartbeatConfigured', true)
        ->assertJsonPath('props.limits.orders_per_phone_times', 5);

    $this->get(route('admin.settings.security.edit'), appSecurityHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('props.canEdit', true)
        ->assertJsonPath('props.heartbeatPingUrl', 'https://hc-ping.com/secret-id');
});

test('the mother admin saves the limits from the app with the CMS validation', function () {
    $headers = appSecurityHeaders(createMotherAdmin());

    $this->put(route('admin.settings.security.update'), [...appSecurityDefaults(), 'orders_per_phone_times' => 1], $headers)
        ->assertUnprocessable()
        ->assertJsonPath('errors.orders_per_phone_times.0', 'This number is too low — it must be at least 2.');

    $this->put(route('admin.settings.security.update'), [...appSecurityDefaults(), 'orders_per_phone_times' => 7], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Security settings saved.');
    expect(SecurityRateLimits::all()['orders_per_phone_times'])->toBe(7);
});

test('other admins cannot save either form from the app', function () {
    $headers = appSecurityHeaders(appSecurityStaff());

    $this->put(route('admin.settings.security.update'), [...appSecurityDefaults(), 'orders_per_phone_times' => 7], $headers)
        ->assertOk()
        ->assertJsonPath('flash.error', 'Only the mother admin can change security settings.');
    expect(SecurityRateLimits::all()['orders_per_phone_times'])->toBe(5);

    $this->put(route('admin.settings.security.heartbeat.update'), ['heartbeat_ping_url' => 'https://hc-ping.com/x'], $headers)
        ->assertOk()
        ->assertJsonPath('flash.error', 'Only the mother admin can change the cron monitoring URL.');
    expect(HeartbeatPing::url())->toBeNull();
});

test('the mother admin saves and clears the ping url from the app', function () {
    $headers = appSecurityHeaders(createMotherAdmin());

    $this->put(route('admin.settings.security.heartbeat.update'), ['heartbeat_ping_url' => 'not a url'], $headers)
        ->assertUnprocessable()
        ->assertJsonPath('errors.heartbeat_ping_url.0', 'Enter the full ping URL from your monitoring service, starting with https://');

    $this->put(route('admin.settings.security.heartbeat.update'), ['heartbeat_ping_url' => 'https://hc-ping.com/abc'], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Cron monitoring ping saved.');
    expect(HeartbeatPing::url())->toBe('https://hc-ping.com/abc');

    $this->put(route('admin.settings.security.heartbeat.update'), ['heartbeat_ping_url' => ''], $headers)->assertOk();
    expect(HeartbeatPing::url())->toBeNull();
});
