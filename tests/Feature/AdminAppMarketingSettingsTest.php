<?php

declare(strict_types=1);

/*
 * DISC-131: the native CMS app reads and saves Marketing & Tracking through
 * the CMS's MarketingSettingsController. Custom header/footer code stays
 * mother-only, and the Conversions API token is never sent back.
 */

use App\Models\Admin;
use App\Models\Setting;
use App\Support\FacebookConversionsApiConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appMarketingHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appMarketingEditor(): Admin
{
    return Admin::create(['name' => 'Marketer', 'email' => 'marketer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['marketing_tracking' => ['view', 'update']]]);
}

test('the app reads marketing settings without the conversions api token', function () {
    Setting::updateOrCreate(['key' => FacebookConversionsApiConfig::ACCESS_TOKEN_KEY], ['value' => 'EAAB-secret-token-987654', 'group' => 'marketing']);

    $response = $this->get(route('admin.settings.marketing.edit'), appMarketingHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('props.canEditCustomCode', true)
        ->assertJsonPath('props.settings.has_facebook_conversions_api_token', true);

    expect($response->content())->not->toContain('EAAB-secret-token-987654');

    $this->get(route('admin.settings.marketing.edit'), appMarketingHeaders(appMarketingEditor()))
        ->assertOk()
        ->assertJsonPath('props.canEditCustomCode', false);
});

test('the app saves tracking settings with the CMS rules', function () {
    $headers = appMarketingHeaders(appMarketingEditor());

    $this->put(route('admin.settings.marketing.facebook-conversions-api.update'), ['facebook_pixel_id' => 'abc', 'facebook_conversions_api_enabled' => false], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['facebook_pixel_id']);

    $this->put(route('admin.settings.marketing.facebook-conversions-api.update'), [
        'google_analytics_id' => 'G-TEST123',
        'facebook_pixel_id' => '123456789012345',
        'facebook_conversions_api_token' => '',
        'facebook_conversions_api_enabled' => true,
    ], $headers)->assertOk();

    expect(Setting::where('key', 'google_analytics_id')->value('value'))->toBe('G-TEST123')
        ->and(Setting::where('key', FacebookConversionsApiConfig::PIXEL_ID_KEY)->value('value'))->toBe('123456789012345');
});

test('only the mother admin can save custom code from the app', function () {
    $this->put(route('admin.settings.marketing.custom-code.update'), ['custom_header_code' => '<script>evil()</script>'], appMarketingHeaders(appMarketingEditor()))
        ->assertOk()
        ->assertJsonPath('flash.error', 'Only the mother admin can change custom header/footer code.');
    expect(Setting::where('key', 'custom_header_code')->exists())->toBeFalse();

    $headers = appMarketingHeaders(createMotherAdmin());
    $this->put(route('admin.settings.marketing.custom-code.update'), ['custom_header_code' => '<script>broken('], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['custom_header_code']);
    $this->put(route('admin.settings.marketing.custom-code.update'), ['custom_header_code' => '<script>gtm()</script>', 'custom_footer_code' => ''], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Custom header/footer code saved.');
    expect(Setting::where('key', 'custom_header_code')->value('value'))->toBe('<script>gtm()</script>');

    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['marketing_tracking' => ['view']]]);
    $this->put(route('admin.settings.marketing.facebook-conversions-api.update'), ['facebook_conversions_api_enabled' => true], appMarketingHeaders($viewer))->assertForbidden();
});
