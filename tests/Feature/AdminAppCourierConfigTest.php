<?php

declare(strict_types=1);

/*
 * DISC-128: the native CMS app reads Courier Config, uses its Pathao
 * "Load Stores" and Steadfast "Check Balance" lookups, and saves through the
 * CMS's shared SettingController::update().
 */

use App\Models\Admin;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appCourierConfigHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

test('the app can read courier config and nothing else', function () {
    Setting::updateOrCreate(['key' => 'pathao_environment'], ['value' => 'production', 'group' => 'courier']);
    Setting::updateOrCreate(['key' => 'google_client_secret'], ['value' => 'top-secret', 'group' => 'social_login']);

    $response = $this->get(route('admin.settings.courier'), appCourierConfigHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('props.settings.pathao_environment', 'production');

    expect($response->json('props.settings'))->not->toHaveKey('google_client_secret');
});

test('the app can load pathao stores and check the steadfast balance', function () {
    Setting::insert([
        ['key' => 'pathao_environment', 'value' => json_encode('sandbox'), 'group' => 'courier'],
        ['key' => 'pathao_client_id', 'value' => json_encode('client-id'), 'group' => 'courier'],
        ['key' => 'pathao_client_secret', 'value' => json_encode('client-secret'), 'group' => 'courier'],
        ['key' => 'pathao_username', 'value' => json_encode('merchant@example.com'), 'group' => 'courier'],
        ['key' => 'pathao_password', 'value' => json_encode('secret'), 'group' => 'courier'],
        ['key' => 'steadfast_api_key', 'value' => json_encode('api-key'), 'group' => 'courier'],
        ['key' => 'steadfast_secret_key', 'value' => json_encode('secret-key'), 'group' => 'courier'],
    ]);
    Http::fake([
        '*/aladdin/api/v1/issue-token' => Http::response(['access_token' => 'tok', 'refresh_token' => 'ref', 'expires_in' => 432000]),
        '*/aladdin/api/v1/stores' => Http::response(['type' => 'success', 'data' => ['data' => [
            ['store_id' => 111, 'store_name' => 'Main Store', 'store_address' => 'Dhaka', 'is_default_store' => true],
        ]]]),
        '*/get_balance' => Http::response(['status' => 200, 'current_balance' => 2500]),
    ]);
    $headers = appCourierConfigHeaders(createMotherAdmin());

    $this->get(route('admin.settings.pathao.stores'), $headers)->assertOk()->assertJsonPath('stores.0.store_name', 'Main Store');
    $this->get(route('admin.settings.steadfast.balance'), $headers)->assertOk()->assertJsonPath('current_balance', 2500);
});

test('saving courier config from the app keeps the CMS rules and permissions', function () {
    $headers = appCourierConfigHeaders(createMotherAdmin());

    $this->put(route('admin.settings.update'), ['shipping_rate_inside_dhaka' => '-5'], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['shipping_rate_inside_dhaka']);
    $this->put(route('admin.settings.update'), ['shipping_rate_inside_dhaka' => '70'], $headers)->assertOk();
    expect((string) Setting::where('key', 'shipping_rate_inside_dhaka')->value('value'))->toBe('70');

    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['courier_config' => ['view']]]);
    $outsider = Admin::create(['name' => 'Outsider', 'email' => 'outsider-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['contact_page' => ['view', 'update']]]);

    $this->get(route('admin.settings.courier'), appCourierConfigHeaders($viewer))->assertOk();
    $this->put(route('admin.settings.update'), ['pathao_client_id' => 'x'], appCourierConfigHeaders($viewer))->assertForbidden();
    $this->get(route('admin.settings.courier'), appCourierConfigHeaders($outsider))->assertForbidden();
    $this->get(route('admin.settings.pathao.stores'), appCourierConfigHeaders($outsider))->assertForbidden();
    $this->get(route('admin.settings.steadfast.balance'), appCourierConfigHeaders($outsider))->assertForbidden();
});
