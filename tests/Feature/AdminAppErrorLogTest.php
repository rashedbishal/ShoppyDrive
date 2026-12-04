<?php

declare(strict_types=1);

/*
 * DISC-144: Admin › Error Log from the native CMS app — the log entries with
 * their file and level filters and pages, and clearing a file, through the
 * CMS's own ErrorLogController (mother only by route middleware). The file
 * download stays website-only. Every test reads its own temporary folder,
 * never the real storage/logs.
 */

use App\Models\Admin;
use App\Support\LaravelLogReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->logDirectory = sys_get_temp_dir().'/shoppydrive-app-error-log-'.uniqid();
    File::ensureDirectoryExists($this->logDirectory);
    app()->instance(LaravelLogReader::class, new LaravelLogReader($this->logDirectory));
    file_put_contents($this->logDirectory.'/laravel.log', implode("\n", [
        '[2026-11-12 10:00:00] production.INFO: Order placed ',
        '[2026-11-12 10:10:00] production.ERROR: Stock ran out ',
        '',
    ]));
});

afterEach(function () {
    File::deleteDirectory($this->logDirectory);
});

/** @return array<string, string> */
function appErrorLogHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

test('the mother reads the error log with its level filter from the app', function () {
    $headers = appErrorLogHeaders(createMotherAdmin());

    $this->get(route('admin.error-log.index'), $headers)->assertOk()
        ->assertJsonPath('props.file', 'laravel.log')
        ->assertJsonPath('props.levelCounts.error', 1)
        ->assertJsonPath('props.entries.data.0.message', 'Stock ran out');
    $this->get(route('admin.error-log.index', ['level' => 'info']), $headers)->assertOk()
        ->assertJsonPath('props.entries.total', 1)
        ->assertJsonPath('props.entries.data.0.level', 'info');
});

test('the mother clears a log file from the app, and its download stays website-only', function () {
    $headers = appErrorLogHeaders(createMotherAdmin());

    $this->delete(route('admin.error-log.clear'), ['file' => 'laravel.log'], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['confirmed']);
    expect(filesize($this->logDirectory.'/laravel.log'))->toBeGreaterThan(0);

    $this->delete(route('admin.error-log.clear'), ['confirmed' => true, 'file' => 'laravel.log'], $headers)
        ->assertOk()->assertJsonPath('flash.success', 'Cleared laravel.log.');
    clearstatcache();
    expect(filesize($this->logDirectory.'/laravel.log'))->toBe(0);

    $this->get(route('admin.error-log.download', ['file' => 'laravel.log']), $headers)
        ->assertForbidden()->assertJsonPath('message', 'This section is not available in the app yet.');
});

test('other admins cannot read or clear the error log from the app', function () {
    $staff = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['orders' => ['view']]]);
    $headers = appErrorLogHeaders($staff);

    $this->get(route('admin.error-log.index'), $headers)->assertForbidden();
    $this->delete(route('admin.error-log.clear'), ['confirmed' => true, 'file' => 'laravel.log'], $headers)->assertForbidden();
    expect(filesize($this->logDirectory.'/laravel.log'))->toBeGreaterThan(0);
});
