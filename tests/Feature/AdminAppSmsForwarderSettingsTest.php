<?php

declare(strict_types=1);

/*
 * DISC-132: the native CMS app reads the SMS Forwarder settings and uses the
 * page's actions through the CMS's SmsForwarderSettingsController: the full
 * token only for admins who may update the section, the notification key
 * pair only for the mother admin.
 */

use App\Models\Admin;
use App\Support\SmsForwarderToken;
use App\Support\WebPushConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appSmsForwarderHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appSmsForwarderStaff(array $abilities): Admin
{
    return Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['sms_forwarder' => $abilities]]);
}

test('the app reads the forwarder settings, with the full token only for editors', function () {
    $token = SmsForwarderToken::regenerate();

    $this->get(route('admin.settings.sms-forwarder.index'), appSmsForwarderHeaders(appSmsForwarderStaff(['view', 'update'])))
        ->assertOk()
        ->assertJsonPath('props.fullToken', $token)
        ->assertJsonPath('props.maskedToken', str_repeat('*', 56).substr($token, -8))
        ->assertJsonPath('props.pushStatus.can_manage', false);

    $response = $this->get(route('admin.settings.sms-forwarder.index'), appSmsForwarderHeaders(appSmsForwarderStaff(['view'])))->assertOk();
    expect($response->json('props'))->not->toHaveKey('fullToken');
});

test('the app can regenerate the token and send a test push with the CMS rules', function () {
    $old = SmsForwarderToken::regenerate();
    $headers = appSmsForwarderHeaders(appSmsForwarderStaff(['view', 'update']));

    $this->post(route('admin.settings.sms-forwarder.regenerate'), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Token regenerated successfully. Copy the new token and update your Android app.');
    expect(SmsForwarderToken::current())->not->toBe($old)->toHaveLength(64);

    $this->post(route('admin.settings.sms-forwarder.push-test'), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.error', 'Notification keys are not set up yet. Generate them first.');

    $this->post(route('admin.settings.sms-forwarder.regenerate'), [], appSmsForwarderHeaders(appSmsForwarderStaff(['view'])))->assertForbidden();
});

test('only the mother admin can create the notification keys from the app', function () {
    $this->post(route('admin.settings.sms-forwarder.push-keys.generate'), [], appSmsForwarderHeaders(appSmsForwarderStaff(['view', 'update'])))->assertForbidden();
    expect(WebPushConfig::isConfigured())->toBeFalse();

    $this->post(route('admin.settings.sms-forwarder.push-keys.generate'), [], appSmsForwarderHeaders(createMotherAdmin()))->assertOk();
    expect(WebPushConfig::isConfigured())->toBeTrue();
});
