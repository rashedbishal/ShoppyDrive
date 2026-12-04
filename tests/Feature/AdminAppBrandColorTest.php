<?php

declare(strict_types=1);

/*
 * DISC-136: Admin › Brand Colour from the native CMS app. Mother only, as in
 * the CMS (route middleware admin.mother); BrandColorController unchanged.
 */

use App\Models\Admin;
use App\Support\BrandColor;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function brandColorPhone(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

test('the mother admin reads the brand colour page from the app', function () {
    $this->get(route('admin.settings.brand-color.edit'), brandColorPhone(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('component', 'admin/settings/brand-color')
        ->assertJsonPath('props.brandColor', BrandColor::DEFAULT)
        ->assertJsonPath('props.defaultColor', BrandColor::DEFAULT);
});

test('the mother admin saves and resets the brand colour from the app', function () {
    $phone = brandColorPhone(createMotherAdmin());

    $this->put(route('admin.settings.brand-color.update'), ['brand_color' => 'nope'], $phone)
        ->assertUnprocessable()
        ->assertJsonPath('errors.brand_color.0', 'Choose a colour, or enter a hex code like #1d4ed8.');
    expect(BrandColor::hex())->toBe(BrandColor::DEFAULT);

    $this->put(route('admin.settings.brand-color.update'), ['brand_color' => '#1D4ED8'], $phone)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Brand colour saved.');
    expect(BrandColor::hex())->toBe('#1d4ed8');

    $this->delete(route('admin.settings.brand-color.destroy'), [], $phone)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Brand colour reset to the default red.');
    expect(BrandColor::hex())->toBe(BrandColor::DEFAULT);
});

test('brand colour stays mother-only in the app', function () {
    $staff = Admin::create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => bcrypt('secret-password'), 'permissions' => ['settings' => ['view', 'update']]]);
    $phone = brandColorPhone($staff);

    $this->get(route('admin.settings.brand-color.edit'), $phone)->assertForbidden();
    $this->put(route('admin.settings.brand-color.update'), ['brand_color' => '#1d4ed8'], $phone)->assertForbidden();
    $this->delete(route('admin.settings.brand-color.destroy'), [], $phone)->assertForbidden();
    expect(BrandColor::hex())->toBe(BrandColor::DEFAULT);
});
