<?php

declare(strict_types=1);

/*
 * DISC-110: the native CMS app performs the approved order, dashboard-target
 * and block-IP actions through the CMS's own controllers, and gets each
 * action's result (flashed message, redirect, form errors) back as JSON.
 */

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Middleware\AuthenticateAdminAppToken;
use App\Http\Middleware\PreventRequestForgeryUnlessAppToken;
use App\Models\Admin;
use App\Models\BlockedIp;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

function appActionOrder(array $overrides = []): Order
{
    return Order::create([
        'order_number' => 'ORD-APP-'.uniqid(),
        'user_id' => User::factory()->create()->id,
        'status' => OrderStatus::PENDING,
        'payment_status' => PaymentStatus::UNPAID,
        'payment_method' => 'cod',
        'subtotal' => 1000,
        'shipping_cost' => 60,
        'discount' => 0,
        'tax' => 0,
        'total' => 1060,
        'shipping_address' => ['name' => 'Rahim', 'phone' => '01700000000', 'address_line1' => 'House 1', 'city' => 'Dhaka', 'state' => 'Dhaka', 'country' => 'Bangladesh'],
        'billing_address' => [],
        ...$overrides,
    ]);
}

/** @return array<string, string> */
function appActionHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appActionStaff(array $permissions): Admin
{
    return Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => $permissions]);
}

test('cancelling an order from the app runs the CMS action and returns its message as JSON', function () {
    $admin = createMotherAdmin();
    $order = appActionOrder();

    $this->patch(route('admin.orders.cancel', $order), ['reason' => 'Customer asked'], appActionHeaders($admin))
        ->assertOk()
        ->assertJsonPath('flash.success', 'Order has been cancelled.')
        ->assertJsonStructure(['redirect']);

    expect($order->fresh()->status)->toBe(OrderStatus::CANCELLED)
        ->and(Activity::where('subject_type', Order::class)->where('subject_id', $order->id)->latest('id')->first()?->causer_id)->toBe($admin->id);
});

test('the action message survives when the site normally uses file sessions (as on the live server)', function () {
    // The test suite runs on the array session driver, which hid a bug: on a
    // real request the redirector already holds the file session, so the
    // message flashed by back()->with() was lost. Recreate that here.
    Storage::fake('local');
    config(['session.driver' => 'file', 'session.files' => storage_path('framework/testing/app-session-'.uniqid())]);
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
    app('redirect')->setSession(app('session')->driver());

    $order = appActionOrder();

    $this->patch(route('admin.orders.cancel', $order), [], appActionHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('flash.success', 'Order has been cancelled.');
});

test('a refusal the CMS flashes as an error comes back as the same error', function () {
    $order = appActionOrder(['status' => OrderStatus::DELIVERED]);

    $this->patch(route('admin.orders.cancel', $order), [], appActionHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('flash.error', 'Orders that are already delivered cannot be cancelled.');

    expect($order->fresh()->status)->toBe(OrderStatus::DELIVERED);
});

test('form errors come back as 422 with the CMS field messages', function () {
    $order = appActionOrder();

    $this->patch(route('admin.orders.updateShippingAddress', $order), ['name' => ''], appActionHeaders(createMotherAdmin()))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');
});

test('editing the shipping address from the app saves it', function () {
    $order = appActionOrder();

    $this->patch(route('admin.orders.updateShippingAddress', $order), [
        'name' => 'Karim', 'phone' => '01800000000', 'address_line1' => 'House 2', 'address_line2' => '',
        'city' => 'Dhaka', 'state' => 'Dhaka', 'postal_code' => '', 'country' => 'Bangladesh',
    ], appActionHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('flash.success', 'Shipping address updated.');

    expect($order->fresh()->shipping_address['name'])->toBe('Karim');
});

test('the CMS section permission still decides who may act', function () {
    $viewer = appActionStaff(['orders' => ['view']]);
    $order = appActionOrder();

    $this->patch(route('admin.orders.cancel', $order), [], appActionHeaders($viewer))->assertForbidden();

    expect($order->fresh()->status)->toBe(OrderStatus::PENDING);
});

test('mother-only actions stay mother-only in the app', function () {
    $this->put(route('admin.dashboard.target'), ['target' => 500000], appActionHeaders(appActionStaff(['orders' => ['view', 'update']])))
        ->assertForbidden();
});

test('the mother admin can set the monthly target from the app', function () {
    $this->put(route('admin.dashboard.target'), ['target' => 500000], appActionHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonStructure(['flash' => ['success']]);
});

test('blocking a customer IP from an order works from the app', function () {
    $this->post(route('admin.blocked-ips.store'), ['ip_address' => '203.0.113.9', 'reason' => 'Blocked from order ORD-1'], appActionHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('flash.success', 'IP address blocked.');

    expect(BlockedIp::where('ip_address', '203.0.113.9')->exists())->toBeTrue();
});

test('actions outside the approved list stay closed to the app', function (string $method, Closure $url) {
    $order = appActionOrder(['status' => OrderStatus::CANCELLED]);

    $this->call($method, $url($order), [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.createMotherAdmin()->createToken('Pixel 8')->plainTextToken])
        ->assertForbidden()
        ->assertJsonPath('message', 'This action is not available in the app yet.');
})->with([
    // DISC-111 opened restore and permanent delete, DISC-114 coupons, DISC-115 flash sales, DISC-116 bundles, DISC-117 categories, DISC-118 sub-categories, DISC-119 brands, DISC-120 attributes, DISC-121 to DISC-126 search keywords, blocked IPs, SMS patterns, received SMS, display order and the shared settings save, DISC-134 the security settings, DISC-143 clearing the audit trail, DISC-155 saving a product; these are still closed (Database Backup stays on the website, owner decision 2026-12-04).
    'download a database backup' => ['POST', fn () => route('admin.database-backup.download')],
    'restore a database backup' => ['POST', fn () => route('admin.database-backup.apply')],
]);

// ── The CSRF exemption itself (Laravel skips CSRF entirely while tests run) ──

/** The real middleware, with the "running tests" shortcut switched off. */
function csrfMiddlewareForTest(): PreventRequestForgeryUnlessAppToken
{
    return new class(app(), app('encrypter')) extends PreventRequestForgeryUnlessAppToken
    {
        protected function runningUnitTests()
        {
            return false;
        }
    };
}

function csrfTestRequest(): Request
{
    $request = Request::create('/admin/orders/1/cancel', 'PATCH');
    $request->setLaravelSession(app('session')->driver('array'));

    return $request;
}

test('a request authenticated by an app token passes without a CSRF token', function () {
    $request = csrfTestRequest();
    $request->attributes->set(AuthenticateAdminAppToken::ATTRIBUTE, createMotherAdmin());

    $response = csrfMiddlewareForTest()->handle($request, fn () => response('ran'));

    expect($response->getContent())->toBe('ran');
});

test('a browser form without a CSRF token is still refused', function () {
    csrfMiddlewareForTest()->handle(csrfTestRequest(), fn () => response('ran'));
})->throws(TokenMismatchException::class);
