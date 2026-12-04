<?php

declare(strict_types=1);

/*
 * DISC-146: Admin › Storage Clean-up from the native CMS app — the report and
 * batches, moving unused uploads aside, putting a batch back and deleting a
 * 30-day-old batch, through the CMS's own StorageCleanupController (mother
 * only by route middleware). The public disk is faked by TestCase.
 */

use App\Models\Admin;
use App\Services\StorageCleanupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
});

/** @return array<string, string> */
function appStorageCleanupHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appStorageCleanupOldFile(string $path): void
{
    Storage::disk('public')->put($path, 'bytes of '.$path);
    touch(Storage::disk('public')->path($path), now()->subDays(30)->getTimestamp());
}

test('the mother moves unused files aside and puts the batch back from the app', function () {
    appStorageCleanupOldFile('brands/unused.webp');
    $headers = appStorageCleanupHeaders(createMotherAdmin());

    $this->get(route('admin.storage-cleanup.index'), $headers)->assertOk()
        ->assertJsonPath('props.report.totals.unused', 1)
        ->assertJsonPath('props.report.unused.0.path', 'brands/unused.webp')
        ->assertJsonPath('props.batches', [])
        ->assertJsonPath('props.purgeAfterDays', 30);

    $this->post(route('admin.storage-cleanup.quarantine'), [], $headers)
        ->assertUnprocessable()->assertJsonValidationErrors(['confirmed']);
    expect(Storage::disk('public')->exists('brands/unused.webp'))->toBeTrue();

    $this->post(route('admin.storage-cleanup.quarantine'), ['confirmed' => true], $headers)
        ->assertOk()->assertJsonPath('flash.success', fn (string $message) => str_starts_with($message, 'Moved 1 unused file aside'));
    expect(Storage::disk('public')->exists('brands/unused.webp'))->toBeFalse();
    $batch = app(StorageCleanupService::class)->batches()[0]['batch'];

    // A fresh batch can't be deleted yet.
    $this->delete(route('admin.storage-cleanup.destroy', $batch), [], $headers)
        ->assertOk()->assertJsonPath('flash.error', 'This batch can only be deleted once it is 30 days old.');

    $this->post(route('admin.storage-cleanup.restore', $batch), [], $headers)
        ->assertOk()->assertJsonPath('flash.success', "Put back 1 file from batch {$batch}.");
    expect(Storage::disk('public')->exists('brands/unused.webp'))->toBeTrue();
});

test('the mother deletes a 30-day-old batch from the app', function () {
    $local = Storage::disk('local');
    $directory = StorageCleanupService::QUARANTINE_DIRECTORY.'/2026-01-01_000000';
    $local->put($directory.'/brands/old.webp', 'bytes');
    $local->put($directory.'/manifest.json', json_encode(['files' => ['brands/old.webp']]));
    touch($local->path($directory.'/manifest.json'), now()->subDays(45)->getTimestamp());

    $this->delete(route('admin.storage-cleanup.destroy', '2026-01-01_000000'), [], appStorageCleanupHeaders(createMotherAdmin()))
        ->assertOk()->assertJsonPath('flash.success', 'Permanently deleted batch 2026-01-01_000000.');
    expect($local->exists($directory))->toBeFalse();
});

test('other admins cannot use storage clean-up from the app', function () {
    appStorageCleanupOldFile('brands/unused.webp');
    $staff = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['orders' => ['view']]]);
    $headers = appStorageCleanupHeaders($staff);

    $this->get(route('admin.storage-cleanup.index'), $headers)->assertForbidden();
    $this->post(route('admin.storage-cleanup.quarantine'), ['confirmed' => true], $headers)->assertForbidden();
    expect(Storage::disk('public')->exists('brands/unused.webp'))->toBeTrue();
});
