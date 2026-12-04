<?php

declare(strict_types=1);

/*
 * DISC-145: Admin › System Health from the native CMS app — the latest check
 * results and "Run checks now", through the CMS's own SystemHealthController
 * (mother only by route middleware).
 */

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
});

/** @return array<string, string> */
function appSystemHealthHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

test('the mother runs the health checks and reads the results from the app', function () {
    Notification::fake();
    $headers = appSystemHealthHeaders(createMotherAdmin());

    $this->get(route('admin.system-health.index'), $headers)->assertOk()
        ->assertJsonPath('props.lastRanAt', null)
        ->assertJsonPath('props.checks', []);

    $this->post(route('admin.system-health.run'), [], $headers)
        ->assertOk()->assertJsonPath('flash.success', 'Health checks run.');
    Storage::disk('local')->assertExists('health.json');
    Notification::assertNothingSent();

    $this->get(route('admin.system-health.index'), $headers)->assertOk()
        ->assertJsonCount(9, 'props.checks')
        ->assertJsonStructure(['props' => ['lastRanAt', 'checks' => [['name', 'label', 'status', 'summary', 'message']]]]);
});

test('other admins cannot read or run the health checks from the app', function () {
    $staff = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['orders' => ['view']]]);
    $headers = appSystemHealthHeaders($staff);

    $this->get(route('admin.system-health.index'), $headers)->assertForbidden();
    $this->post(route('admin.system-health.run'), [], $headers)->assertForbidden();
    Storage::disk('local')->assertMissing('health.json');
});
