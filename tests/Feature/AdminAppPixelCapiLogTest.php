<?php

declare(strict_types=1);

/*
 * DISC-133: the native CMS app reads the Pixel & CAPI Log and clears it
 * through the CMS's MetaTrackingLogController, with its pixel_capi_log
 * view/delete permissions and its confirmation field.
 */

use App\Models\Admin;
use App\Models\MetaTrackingEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appPixelLogHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appPixelLogStaff(array $abilities): Admin
{
    return Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['pixel_capi_log' => $abilities]]);
}

function appPixelLogEvent(string $eventId): MetaTrackingEvent
{
    return MetaTrackingEvent::create([
        'event_name' => 'AddToCart',
        'event_id' => $eventId,
        'custom_data' => ['currency' => 'BDT', 'value' => 1500],
        'event_time' => now(),
    ]);
}

test('the app reads the log with its counts and delete permission', function () {
    appPixelLogEvent('evt-1');
    appPixelLogEvent('evt-2');

    $this->get(route('admin.pixel-capi-log.index'), appPixelLogHeaders(appPixelLogStaff(['view'])))
        ->assertOk()
        ->assertJsonPath('props.events.total', 2)
        ->assertJsonPath('props.events.data.0.event_id', 'evt-2')
        ->assertJsonPath('props.statusCounts.pending', 2)
        ->assertJsonPath('props.canDelete', false);
});

test('the app clears the log only with delete access and the confirmation', function () {
    appPixelLogEvent('evt-1');

    $this->deleteJson(route('admin.pixel-capi-log.destroy'), ['confirmed' => true], appPixelLogHeaders(appPixelLogStaff(['view'])))->assertForbidden();

    $headers = appPixelLogHeaders(appPixelLogStaff(['view', 'delete']));
    $this->deleteJson(route('admin.pixel-capi-log.destroy'), [], $headers)->assertUnprocessable()->assertJsonValidationErrors('confirmed');
    expect(MetaTrackingEvent::count())->toBe(1);

    $this->deleteJson(route('admin.pixel-capi-log.destroy'), ['confirmed' => true], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Deleted 1 logged event.');
    expect(MetaTrackingEvent::count())->toBe(0);
});
