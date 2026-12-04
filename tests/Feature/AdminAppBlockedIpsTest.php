<?php

declare(strict_types=1);

/*
 * DISC-122: the native CMS app reads the Blocked IPs page and blocks and
 * unblocks addresses through the CMS's own BlockedIpController and
 * blocked_ips permissions.
 */

use App\Models\Admin;
use App\Models\BlockedIp;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appBlockedIpHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

test('the app can read the blocked IPs page with who blocked each address', function () {
    $mother = createMotherAdmin();
    BlockedIp::create(['ip_address' => '203.0.113.5', 'reason' => 'Fake COD orders', 'blocked_by' => $mother->id]);

    $this->get(route('admin.blocked-ips.index'), appBlockedIpHeaders($mother))
        ->assertOk()
        ->assertJsonPath('props.blockedIps.0.ip_address', '203.0.113.5')
        ->assertJsonPath('props.blockedIps.0.blocked_by_admin.name', $mother->name);
});

test('blocking and unblocking an address works from the app and takes effect at once', function () {
    $mother = createMotherAdmin();
    $headers = appBlockedIpHeaders($mother);

    $this->post(route('admin.blocked-ips.store'), ['ip_address' => '198.51.100.7', 'reason' => 'Spam'], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'IP address blocked.');
    $blocked = BlockedIp::firstOrFail();
    expect($blocked->blocked_by)->toBe($mother->id)
        ->and(BlockedIp::isBlocked('198.51.100.7'))->toBeTrue();

    $this->delete(route('admin.blocked-ips.destroy', $blocked), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'IP address unblocked.');
    expect(BlockedIp::count())->toBe(0)
        ->and(BlockedIp::isBlocked('198.51.100.7'))->toBeFalse();
});

test('the CMS rules still apply to addresses blocked from the app', function () {
    $headers = appBlockedIpHeaders(createMotherAdmin());
    BlockedIp::create(['ip_address' => '203.0.113.5']);

    $this->post(route('admin.blocked-ips.store'), ['ip_address' => 'not-an-ip', 'reason' => str_repeat('a', 201)], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ip_address', 'reason']);
    $this->post(route('admin.blocked-ips.store'), ['ip_address' => '203.0.113.5'], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ip_address']);

    expect(BlockedIp::count())->toBe(1);
});

test('the blocked IPs permission still decides who may block from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['blocked_ips' => ['view']]]);
    $blocked = BlockedIp::create(['ip_address' => '203.0.113.5']);
    $headers = appBlockedIpHeaders($viewer);

    $this->get(route('admin.blocked-ips.index'), $headers)->assertOk();
    $this->post(route('admin.blocked-ips.store'), ['ip_address' => '198.51.100.7'], $headers)->assertForbidden();
    $this->delete(route('admin.blocked-ips.destroy', $blocked), [], $headers)->assertForbidden();

    expect(BlockedIp::count())->toBe(1);
});
