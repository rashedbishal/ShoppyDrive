<?php

declare(strict_types=1);

/*
 * DISC-114: the native CMS app reads the Coupons pages and creates, edits,
 * deletes and bulk-updates coupons through the CMS's own controller,
 * CouponRequest rules and coupons section permissions.
 */

use App\Models\Admin;
use App\Models\Category;
use App\Models\Coupon;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appCouponHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appCoupon(array $overrides = []): Coupon
{
    return Coupon::create([
        'code' => 'APP'.strtoupper(substr(uniqid(), -6)),
        'name' => 'App coupon',
        'type' => 'percent',
        'value' => 10,
        'is_active' => true,
        ...$overrides,
    ]);
}

/** @return array<string, mixed> */
function appCouponForm(array $overrides = []): array
{
    return [
        'code' => 'SAVE20', 'name' => '20% off', 'type' => 'percent', 'value' => 20,
        'min_order_amount' => '', 'max_uses' => '', 'per_user_limit' => '',
        'starts_at' => '', 'expires_at' => '', 'is_active' => true,
        'applies_to' => 'all', 'target_category_ids' => [], 'target_sub_category_ids' => [], 'target_products' => [],
        ...$overrides,
    ];
}

test('the app can read the coupon list, the forms and the product search', function () {
    $coupon = appCoupon();
    Category::factory()->create(['name' => 'Shoes']);
    Product::factory()->create(['name' => 'Running Shoe']);
    $headers = appCouponHeaders(createMotherAdmin());

    $this->get(route('admin.coupons.index'), $headers)
        ->assertOk()
        ->assertJsonPath('props.coupons.data.0.code', $coupon->code);

    $form = $this->get(route('admin.coupons.create'), $headers)->assertOk();
    expect(collect($form->json('props.categories'))->pluck('name'))->toContain('Shoes');

    $this->get(route('admin.coupons.edit', $coupon), $headers)
        ->assertOk()
        ->assertJsonPath('props.coupon.code', $coupon->code);

    $this->get(route('admin.coupons.products.search', ['q' => 'Running']), $headers)
        ->assertOk()
        ->assertJsonPath('0.name', 'Running Shoe');
});

test('creating and editing a coupon from the app saves it', function () {
    $headers = appCouponHeaders(createMotherAdmin());

    $this->post(route('admin.coupons.store'), appCouponForm(), $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Coupon created.');

    $coupon = Coupon::where('code', 'SAVE20')->firstOrFail();

    $this->put(route('admin.coupons.update', $coupon), appCouponForm(['name' => 'Twenty off', 'is_active' => false]), $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Coupon updated.');

    expect($coupon->fresh())
        ->name->toBe('Twenty off')
        ->is_active->toBeFalse();
});

test('the CMS coupon rules still refuse a bad coupon from the app', function () {
    appCoupon(['code' => 'TAKEN']);

    $this->post(route('admin.coupons.store'), appCouponForm(['code' => 'TAKEN', 'value' => 150]), appCouponHeaders(createMotherAdmin()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['code', 'value']);

    expect(Coupon::count())->toBe(1);
});

test('deleting one coupon and bulk actions work from the app', function () {
    $headers = appCouponHeaders(createMotherAdmin());
    $single = appCoupon();
    $first = appCoupon();
    $second = appCoupon();

    $this->delete(route('admin.coupons.destroy', $single), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Coupon deleted.');

    $this->patch(route('admin.coupons.updateStatusMany'), ['ids' => [$first->id, $second->id], 'active' => false], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 coupon(s) deactivated.');
    expect($first->fresh()->is_active)->toBeFalse();

    $this->delete(route('admin.coupons.destroyMany'), ['ids' => [$first->id, $second->id]], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 coupon(s) deleted.');

    expect(Coupon::count())->toBe(0);
});

test('the coupons permission still decides who may change coupons from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['coupons' => ['view']]]);
    $coupon = appCoupon();
    $headers = appCouponHeaders($viewer);

    $this->get(route('admin.coupons.index'), $headers)->assertOk();
    $this->post(route('admin.coupons.store'), appCouponForm(), $headers)->assertForbidden();
    $this->delete(route('admin.coupons.destroy', $coupon), [], $headers)->assertForbidden();

    expect(Coupon::count())->toBe(1);
});
