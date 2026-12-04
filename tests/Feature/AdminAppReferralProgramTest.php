<?php

declare(strict_types=1);

/*
 * DISC-129: the native CMS app reads the Referral & Loyalty Program settings
 * (with the defaults the app actually uses for unsaved ones) and saves them
 * through the CMS's shared SettingController::update().
 */

use App\Models\Admin;
use App\Models\Setting;
use App\Services\ReferralService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appReferralHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

test('the app can read the referral program settings with their defaults', function () {
    Setting::updateOrCreate(['key' => 'referral_reward_points'], ['value' => 75, 'group' => 'referral']);
    Setting::updateOrCreate(['key' => 'pathao_client_secret'], ['value' => 'top-secret', 'group' => 'courier']);

    $response = $this->get(route('admin.settings.referral'), appReferralHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('props.settings.referral_reward_points', 75)
        ->assertJsonPath('props.settings.referral_discount_type', ReferralService::SETTING_DEFAULTS['referral_discount_type']);

    expect($response->json('props.settings'))->not->toHaveKey('pathao_client_secret');
});

test('saving the referral program from the app keeps the CMS rules and permissions', function () {
    $headers = appReferralHeaders(createMotherAdmin());

    $this->put(route('admin.settings.update'), ['daily_login_cap_days' => 0], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['daily_login_cap_days']);
    $this->put(route('admin.settings.update'), ['referral_discount_type' => 'percent', 'referral_discount_value' => 150], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['referral_discount_value']);

    $this->put(route('admin.settings.update'), ['referral_enabled' => true, 'referral_discount_type' => 'fixed', 'referral_discount_value' => 150], $headers)->assertOk();
    expect((float) Setting::where('key', 'referral_discount_value')->value('value'))->toBe(150.0);

    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['referral_program' => ['view']]]);
    $outsider = Admin::create(['name' => 'Outsider', 'email' => 'outsider-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['contact_page' => ['view', 'update']]]);

    $this->get(route('admin.settings.referral'), appReferralHeaders($viewer))->assertOk();
    $this->put(route('admin.settings.update'), ['referral_reward_points' => 1], appReferralHeaders($viewer))->assertForbidden();
    $this->get(route('admin.settings.referral'), appReferralHeaders($outsider))->assertForbidden();
    $this->put(route('admin.settings.update'), ['points_redeem_max_percent' => 100], appReferralHeaders($outsider))->assertForbidden();
});
