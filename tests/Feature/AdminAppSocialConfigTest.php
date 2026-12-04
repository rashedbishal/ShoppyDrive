<?php

declare(strict_types=1);

/*
 * DISC-127: the native CMS app reads the Social Config settings (Google and
 * Facebook login) and saves them through the CMS's shared
 * SettingController::update(), which still checks each field group.
 */

use App\Models\Admin;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appSocialConfigHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

test('the app can read the social login settings and nothing else', function () {
    Setting::updateOrCreate(['key' => 'google_client_id'], ['value' => 'abc.apps.googleusercontent.com', 'group' => 'social_login']);
    Setting::updateOrCreate(['key' => 'pathao_client_secret'], ['value' => 'top-secret', 'group' => 'courier']);

    $response = $this->get(route('admin.settings.social'), appSocialConfigHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('props.settings.google_client_id', 'abc.apps.googleusercontent.com');

    expect($response->json('props.settings'))->not->toHaveKey('pathao_client_secret');
});

test('saving social login settings works from the app, and the CMS rules still apply', function () {
    $headers = appSocialConfigHeaders(createMotherAdmin());

    $this->put(route('admin.settings.update'), ['facebook_redirect_uri' => str_repeat('a', 301)], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['facebook_redirect_uri']);

    $this->put(route('admin.settings.update'), [
        'facebook_client_id' => '1234567890123456',
        'facebook_client_secret' => 'fb-secret',
        'facebook_redirect_uri' => 'https://example.com/auth/facebook/callback',
    ], $headers)->assertOk();

    expect(Setting::where('key', 'facebook_client_id')->value('value'))->toBe('1234567890123456')
        ->and(Setting::where('key', 'facebook_client_secret')->value('value'))->toBe('fb-secret');
});

test('social login settings need the social config permission from the app', function () {
    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['social_config' => ['view']]]);
    $outsider = Admin::create(['name' => 'Outsider', 'email' => 'outsider-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['contact_page' => ['view', 'update']]]);

    $this->get(route('admin.settings.social'), appSocialConfigHeaders($viewer))->assertOk();
    $this->put(route('admin.settings.update'), ['google_client_id' => 'x'], appSocialConfigHeaders($viewer))->assertForbidden();
    $this->get(route('admin.settings.social'), appSocialConfigHeaders($outsider))->assertForbidden();
    $this->put(route('admin.settings.update'), ['google_client_secret' => 'stolen'], appSocialConfigHeaders($outsider))->assertForbidden();

    expect(Setting::whereIn('key', ['google_client_id', 'google_client_secret'])->exists())->toBeFalse();
});
