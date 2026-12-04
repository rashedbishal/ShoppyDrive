<?php

declare(strict_types=1);

/*
 * DISC-147: Admin › System Monitor from the native CMS app — cron and queue
 * status and the parked jobs, through the CMS's own SystemMonitorController
 * (failed_jobs view permission), and deleting parked jobs (mother only, with
 * her password through MotherPasswordGate).
 */

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appSystemMonitorHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appSystemMonitorParkedJob(): int
{
    return DB::table('jobs')->insertGetId([
        'queue' => 'held-backlog',
        'payload' => json_encode(['displayName' => 'App\\Mail\\OrderPlacedMail', 'data' => ['command' => 'secret-customer@example.com']]),
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => now()->getTimestamp(),
        'created_at' => now()->subDays(3)->getTimestamp(),
    ]);
}

test('the mother reads the monitor and deletes parked jobs with her password from the app', function () {
    $id = appSystemMonitorParkedJob();
    $mother = createMotherAdmin();
    $headers = appSystemMonitorHeaders($mother);

    $this->get(route('admin.monitor.index'), $headers)->assertOk()
        ->assertJsonPath('props.monitor.parked_jobs', 1)
        ->assertJsonPath('props.parkedJobs.0.id', $id)
        ->assertJsonPath('props.parkedJobs.0.name', 'OrderPlacedMail')
        ->assertJsonPath('props.canDeleteParkedJobs', true);

    $this->delete(route('admin.monitor.parked-jobs.destroy'), ['password' => 'wrong-password', 'ids' => [$id]], $headers)
        ->assertUnprocessable()->assertJsonPath('errors.password', 'Incorrect password.');
    expect(DB::table('jobs')->where('id', $id)->exists())->toBeTrue();
    RateLimiter::clear('mother-password-failures:'.$mother->id);

    $this->delete(route('admin.monitor.parked-jobs.destroy'), ['password' => 'password', 'ids' => [$id]], $headers)
        ->assertOk()->assertJsonPath('flash.success', 'Deleted 1 parked job.');
    expect(DB::table('jobs')->where('id', $id)->exists())->toBeFalse();
});

test('a failed_jobs viewer reads the monitor from the app but cannot delete parked jobs', function () {
    $id = appSystemMonitorParkedJob();
    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['failed_jobs' => ['view']]]);
    $headers = appSystemMonitorHeaders($viewer);

    $this->get(route('admin.monitor.index'), $headers)->assertOk()
        ->assertJsonPath('props.canDeleteParkedJobs', false)
        ->assertJsonPath('props.parkedJobs.0.summary', null);
    $this->delete(route('admin.monitor.parked-jobs.destroy'), ['password' => 'password', 'ids' => [$id]], $headers)->assertForbidden();
    expect(DB::table('jobs')->where('id', $id)->exists())->toBeTrue();
});

test('an admin without the failed_jobs section cannot read the monitor from the app', function () {
    $staff = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['orders' => ['view']]]);

    $this->get(route('admin.monitor.index'), appSystemMonitorHeaders($staff))->assertForbidden();
});
