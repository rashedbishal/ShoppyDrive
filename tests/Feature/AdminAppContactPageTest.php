<?php

declare(strict_types=1);

/*
 * DISC-126: the native CMS app reads the Contact Page settings and saves
 * them through the CMS's shared SettingController::update(), which still
 * checks the permission of every field group submitted.
 */

use App\Models\Admin;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appContactPageHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

test('the app can read the contact page settings and nothing else', function () {
    Setting::updateOrCreate(['key' => 'contact_phone'], ['value' => '+880 1700-000000', 'group' => 'general']);
    Setting::updateOrCreate(['key' => 'pathao_client_secret'], ['value' => 'top-secret', 'group' => 'courier']);

    $response = $this->get(route('admin.settings.contact-page'), appContactPageHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('props.settings.contact_phone', '+880 1700-000000');

    expect($response->json('props.settings'))->not->toHaveKey('pathao_client_secret');
});

test('saving the contact page works from the app, and the CMS rules still apply', function () {
    $headers = appContactPageHeaders(createMotherAdmin());

    $this->put(route('admin.settings.update'), ['contact_email' => 'not-an-email', 'contact_page_meta_title' => str_repeat('a', 71)], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['contact_email', 'contact_page_meta_title']);

    $this->put(route('admin.settings.update'), [
        'contact_page_hero_title' => 'We are here to',
        'contact_phone' => '+880 1800-000000',
        'contact_email' => 'help@example.com',
        'trade_licence_number' => 'TRAD/1',
    ], $headers)->assertOk();

    expect(Setting::where('key', 'contact_email')->value('value'))->toBe('help@example.com')
        ->and(Setting::where('key', 'trade_licence_number')->value('value'))->toBe('TRAD/1');
});

test('each settings field group still needs its own permission from the app', function () {
    $contactEditor = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['contact_page' => ['view', 'update']]]);
    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['contact_page' => ['view']]]);

    $this->put(route('admin.settings.update'), ['contact_phone' => '+880 1900-000000'], appContactPageHeaders($contactEditor))->assertOk();
    $this->put(route('admin.settings.update'), ['pathao_client_secret' => 'stolen'], appContactPageHeaders($contactEditor))->assertForbidden();
    $this->put(route('admin.settings.update'), ['site_name' => 'Hijacked'], appContactPageHeaders($contactEditor))->assertForbidden();

    $this->get(route('admin.settings.contact-page'), appContactPageHeaders($viewer))->assertOk();
    $this->put(route('admin.settings.update'), ['contact_phone' => '+880 1500-000000'], appContactPageHeaders($viewer))->assertForbidden();

    expect(Setting::where('key', 'contact_phone')->value('value'))->toBe('+880 1900-000000')
        ->and(Setting::where('key', 'pathao_client_secret')->exists())->toBeFalse()
        ->and(Setting::where('key', 'site_name')->value('value'))->not->toBe('Hijacked');
});
