<?php

declare(strict_types=1);

/*
 * DISC-125: the native CMS app reads and saves the Display Order settings
 * through the CMS's own DisplayOrderSettingsController and display_order
 * permissions.
 */

use App\Models\Admin;
use App\Models\Setting;
use App\Support\DisplayOrderSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appDisplayOrderHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

/** @return array<string, string> */
function appDisplayOrderValues(string $order = 'descending'): array
{
    return collect(DisplayOrderSettings::SCENARIOS)->keys()->mapWithKeys(fn (string $key): array => [$key => $order])->all();
}

test('the app can read the display order settings', function () {
    $this->get(route('admin.settings.display-order.index'), appDisplayOrderHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('props.scenarios.wishlist', 'Wishlist')
        ->assertJsonPath('props.orders', DisplayOrderSettings::ORDERS);
});

test('saving the display order works from the app, and unknown values are still refused', function () {
    $headers = appDisplayOrderHeaders(createMotherAdmin());

    $this->post(route('admin.settings.display-order.update'), ['values' => ['wishlist' => 'alphabetical'] + appDisplayOrderValues()], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['values.wishlist']);

    $this->post(route('admin.settings.display-order.update'), ['values' => ['wishlist' => 'random'] + appDisplayOrderValues()], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Display order settings saved.');

    expect(Setting::where('key', 'display_order.wishlist')->value('value'))->toBe('random')
        ->and(Setting::where('key', 'display_order.new_arrivals')->value('value'))->toBe('descending');
});

test('the display order permission still decides who may save from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['display_order' => ['view']]]);
    $headers = appDisplayOrderHeaders($viewer);

    $this->get(route('admin.settings.display-order.index'), $headers)->assertOk();
    $this->post(route('admin.settings.display-order.update'), ['values' => appDisplayOrderValues('random')], $headers)->assertForbidden();

    expect(Setting::where('key', 'display_order.wishlist')->exists())->toBeFalse();
});
