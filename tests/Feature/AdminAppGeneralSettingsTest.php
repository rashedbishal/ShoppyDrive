<?php

declare(strict_types=1);

/*
 * DISC-137: the native CMS app reads Admin › Settings (General) and saves it
 * through the CMS's shared SettingController::update(), which still checks
 * each field group's permission — as JSON, or as a multipart form when a
 * logo, loading logo or favicon is chosen, exactly as the CMS sends it.
 */

use App\Models\Admin;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appGeneralSettingsHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

test('the app reads the general settings and none of the secret ones', function () {
    Setting::updateOrCreate(['key' => 'site_name'], ['value' => 'My Shop', 'group' => 'general']);
    Setting::updateOrCreate(['key' => 'pathao_client_secret'], ['value' => 'top-secret', 'group' => 'courier']);

    $response = $this->get(route('admin.settings.edit'), appGeneralSettingsHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('component', 'admin/settings/edit')
        ->assertJsonPath('props.settings.site_name', 'My Shop')
        ->assertJsonPath('props.videoUploadLimits.0.key', 'video_max_mb_products');

    expect($response->json('props.settings'))->not->toHaveKey('pathao_client_secret');
});

test('the app saves the general settings, and the CMS rules still apply', function () {
    $headers = appGeneralSettingsHeaders(createMotherAdmin());

    $this->put(route('admin.settings.update'), ['site_name' => 'Shop', 'loading_ring_size' => '100', 'loading_logo_size' => '200'], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['loading_logo_size']);
    $this->put(route('admin.settings.update'), ['video_max_mb_products' => '0'], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['video_max_mb_products']);

    $this->put(route('admin.settings.update'), [
        'site_name' => 'My Shop',
        'guest_checkout_enabled' => true,
        'review_images_enabled' => true,
        'review_images_max' => 4,
        'social_links' => ['facebook' => 'https://facebook.com/myshop', 'instagram' => '', 'twitter' => '', 'youtube' => '', 'tiktok' => ''],
        'video_max_mb_products' => '30',
    ], $headers)->assertOk()->assertJsonPath('flash.success', 'Settings saved.');

    expect(Setting::where('key', 'site_name')->value('value'))->toBe('My Shop')
        ->and(Setting::where('key', 'guest_checkout_enabled')->value('value'))->toBeTrue()
        ->and(Setting::where('key', 'review_images_max')->value('value'))->toBe(4)
        ->and(Setting::where('key', 'social_links')->value('value'))->toMatchArray(['facebook' => 'https://facebook.com/myshop'])
        ->and(Setting::where('key', 'video_max_mb_products')->value('value'))->toBe(30);
});

test('the app uploads a logo as a multipart form and removes the loading logo', function () {
    Storage::fake('public');
    Setting::updateOrCreate(['key' => 'loading_logo'], ['value' => '/storage/logos/old-loading.png', 'group' => 'general']);
    Storage::disk('public')->put('logos/old-loading.png', 'x');
    $headers = appGeneralSettingsHeaders(createMotherAdmin());

    // What the app's multipart form sends: _method, text fields, the file,
    // and an empty loading_logo (the CMS's null) to remove it.
    $this->post(route('admin.settings.update'), [
        '_method' => 'PUT',
        'site_name' => 'My Shop',
        'guest_checkout_enabled' => '1',
        'logo' => UploadedFile::fake()->image('logo.png', 600, 200),
        'loading_logo' => '',
    ], $headers)->assertOk()->assertJsonPath('flash.success', 'Settings saved.');

    $logo = Setting::where('key', 'logo')->value('value');
    expect($logo)->toStartWith('/storage/logos/')
        ->and(Storage::disk('public')->exists(substr((string) $logo, strlen('/storage/'))))->toBeTrue()
        ->and(Setting::where('key', 'loading_logo')->exists())->toBeFalse()
        ->and(Storage::disk('public')->exists('logos/old-loading.png'))->toBeFalse()
        ->and(Setting::where('key', 'guest_checkout_enabled')->value('value'))->toBeTrue();
});

test('the general settings need the settings permission from the app', function () {
    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['settings' => ['view']]]);
    $outsider = Admin::create(['name' => 'Outsider', 'email' => 'outsider-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['social_config' => ['view', 'update']]]);

    $this->get(route('admin.settings.edit'), appGeneralSettingsHeaders($viewer))->assertOk();
    $this->put(route('admin.settings.update'), ['site_name' => 'Hijacked'], appGeneralSettingsHeaders($viewer))->assertForbidden();
    $this->get(route('admin.settings.edit'), appGeneralSettingsHeaders($outsider))->assertForbidden();
    $this->put(route('admin.settings.update'), ['bkash_number' => '01999999999'], appGeneralSettingsHeaders($outsider))->assertForbidden();

    expect(Setting::whereIn('key', ['site_name', 'bkash_number'])->exists())->toBeFalse();
});
