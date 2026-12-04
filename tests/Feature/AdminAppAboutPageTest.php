<?php

declare(strict_types=1);

/*
 * DISC-152: the native CMS app reads the About Page settings and saves them
 * through the CMS's shared SettingController::update(), which still checks
 * the about_page permission and the page's own rules (row limits, the
 * 400-character mission text counted without its HTML).
 */

use App\Models\Admin;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appAboutPageHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appAboutPageAdmin(array $permissions): Admin
{
    return Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => $permissions]);
}

test('the app reads the about page settings and nothing else', function () {
    Setting::updateOrCreate(['key' => 'about_stats'], ['value' => [['value' => '50,000+', 'label' => 'Happy Customers']], 'group' => 'about']);
    Setting::updateOrCreate(['key' => 'pathao_client_secret'], ['value' => 'top-secret', 'group' => 'courier']);

    $response = $this->get(route('admin.settings.about-page'), appAboutPageHeaders(appAboutPageAdmin(['about_page' => ['view']])))
        ->assertOk()
        ->assertJsonPath('component', 'admin/settings/about-page')
        ->assertJsonPath('props.settings.about_stats.0.label', 'Happy Customers');

    expect($response->json('props.settings'))->not->toHaveKey('pathao_client_secret');
});

test('the app saves the about page with its lists, and the CMS rules still apply', function () {
    $headers = appAboutPageHeaders(appAboutPageAdmin(['about_page' => ['view', 'update']]));

    $this->put(route('admin.settings.update'), [
        'about_mission_body' => '<p>'.str_repeat('a', 401).'</p>',
        'about_team' => [['name' => 'Rafi', 'role' => 'Founder', 'initials' => 'TOOLONG']],
    ], $headers)->assertUnprocessable()
        ->assertJsonPath('errors.about_mission_body.0', 'The mission text may not be longer than 400 characters.')
        ->assertJsonValidationErrors(['about_team.0.initials']);

    $this->put(route('admin.settings.update'), [
        'about_hero_title' => 'Shop smarter',
        'about_mission_body' => '<p><b>'.str_repeat('a', 400).'</b></p>',
        'about_stats' => [['value' => '10K+', 'label' => 'Orders']],
        'about_mission_features' => [['icon' => 'truck', 'label' => 'Nationwide Delivery']],
        'about_values' => [['icon' => 'shield-check', 'title' => 'Trust', 'description' => 'Genuine products.']],
        'about_team' => [],
    ], $headers)->assertOk();

    expect(Setting::where('key', 'about_hero_title')->value('value'))->toBe('Shop smarter')
        ->and(Setting::where('key', 'about_mission_features')->first()->value)->toBe([['icon' => 'truck', 'label' => 'Nationwide Delivery']])
        ->and(Setting::where('key', 'about_values')->first()->value[0]['title'])->toBe('Trust');
});

test('the app\'s about page save needs the about_page update permission', function () {
    $viewer = appAboutPageHeaders(appAboutPageAdmin(['about_page' => ['view']]));
    $aboutEditor = appAboutPageHeaders(appAboutPageAdmin(['about_page' => ['view', 'update']]));

    $this->put(route('admin.settings.update'), ['about_hero_title' => 'Hijacked'], $viewer)->assertForbidden();
    $this->put(route('admin.settings.update'), ['contact_phone' => '+880 1500-000000'], $aboutEditor)->assertForbidden();
    $this->get(route('admin.settings.about-page'), appAboutPageHeaders(appAboutPageAdmin(['contact_page' => ['view']])))->assertForbidden();

    expect(Setting::where('key', 'about_hero_title')->exists())->toBeFalse()
        ->and(Setting::where('key', 'contact_phone')->exists())->toBeFalse();
});
