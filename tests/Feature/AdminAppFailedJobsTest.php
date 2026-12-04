<?php

declare(strict_types=1);

/*
 * DISC-148: Admin › Failed Jobs from the native CMS app — the list, retrying
 * one or every failed job and deleting a record, through the CMS's own
 * FailedJobController (failed_jobs view, update and delete permissions).
 */

use App\Jobs\AbandonedCartReminderJob;
use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appFailedJobsHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appFailedJobsAdmin(array $abilities): Admin
{
    return Admin::create(['name' => 'Jobs Admin', 'email' => 'jobs-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['failed_jobs' => $abilities]]);
}

function appFailedJobRow(string $displayName = AbandonedCartReminderJob::class): string
{
    $uuid = (string) Str::uuid();

    DB::table('failed_jobs')->insert([
        'uuid' => $uuid,
        'connection' => 'database',
        'queue' => 'default',
        'payload' => json_encode([
            'uuid' => $uuid,
            'displayName' => $displayName,
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'maxTries' => 3,
            'data' => ['commandName' => $displayName, 'command' => serialize(new AbandonedCartReminderJob(1))],
        ]),
        'exception' => "RuntimeException: Connection refused\n#0 /app/x.php(1)",
        'failed_at' => now(),
    ]);

    return $uuid;
}

test('staff with every ability read, retry, retry all and delete failed jobs from the app', function () {
    $first = appFailedJobRow();
    $second = appFailedJobRow();
    appFailedJobRow();
    $headers = appFailedJobsHeaders(appFailedJobsAdmin(['view', 'update', 'delete']));

    $this->get(route('admin.failed-jobs.index'), $headers)->assertOk()
        ->assertJsonPath('props.failedJobs.total', 3)
        ->assertJsonPath('props.failedJobs.data.0.error', 'Connection refused')
        ->assertJsonPath('props.canRetry', true)
        ->assertJsonPath('props.canDelete', true);

    $this->post(route('admin.failed-jobs.retry', $first), [], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['confirmed']);
    $this->post(route('admin.failed-jobs.retry', $first), ['confirmed' => true], $headers)
        ->assertOk()->assertJsonPath('flash.success', 'Job queued to run again.');

    $this->delete(route('admin.failed-jobs.destroy', $second), ['confirmed' => true], $headers)
        ->assertOk()->assertJsonPath('flash.success', 'Failed job record deleted.');

    $this->post(route('admin.failed-jobs.retryAll'), ['confirmed' => true], $headers)
        ->assertOk()->assertJsonPath('flash.success', '1 job(s) queued to run again.');

    expect(DB::table('failed_jobs')->count())->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(2);
});

test('view-only staff read failed jobs from the app but cannot retry or delete', function () {
    $uuid = appFailedJobRow();
    $headers = appFailedJobsHeaders(appFailedJobsAdmin(['view']));

    $this->get(route('admin.failed-jobs.index'), $headers)->assertOk()
        ->assertJsonPath('props.canRetry', false)
        ->assertJsonPath('props.canDelete', false);
    $this->post(route('admin.failed-jobs.retry', $uuid), ['confirmed' => true], $headers)->assertForbidden();
    $this->post(route('admin.failed-jobs.retryAll'), ['confirmed' => true], $headers)->assertForbidden();
    $this->delete(route('admin.failed-jobs.destroy', $uuid), ['confirmed' => true], $headers)->assertForbidden();
    expect(DB::table('failed_jobs')->count())->toBe(1);
});

test('an admin without the section cannot read failed jobs from the app', function () {
    $staff = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['orders' => ['view']]]);

    $this->get(route('admin.failed-jobs.index'), appFailedJobsHeaders($staff))->assertForbidden();
});
