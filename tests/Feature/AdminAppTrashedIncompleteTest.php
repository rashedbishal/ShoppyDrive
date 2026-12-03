<?php

declare(strict_types=1);

/*
 * DISC-111: the native CMS app's trashed and incomplete order actions,
 * including the mother admin's two-step permanent delete (DB-001), whose
 * first-step confirmation is tied to the app login instead of a browser
 * session — with the same single-use, same-order, same-admin and 5-minute
 * rules.
 */

use App\Enums\OrderStatus;
use App\Models\Admin;
use App\Models\IncompleteOrder;
use App\Models\Order;
use App\Models\OrderDeletionAudit;
use App\Models\OrderItem;
use App\Models\Product;
use App\Services\OrderPermanentDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

const APP_MOTHER_PASSWORD = 'App-Mother-Pass-77!';

function appTrashedOrder(): Order
{
    $order = Order::create([
        'order_number' => 'ORD-APPDEL-'.strtoupper(bin2hex(random_bytes(3))),
        'status' => OrderStatus::CANCELLED,
        'payment_status' => 'unpaid',
        'payment_method' => 'cod',
        'subtotal' => 500,
        'shipping_cost' => 60,
        'discount' => 0,
        'tax' => 0,
        'total' => 560,
        'shipping_address' => ['name' => 'Test', 'phone' => '01712345678'],
        'billing_address' => [],
    ]);

    $product = Product::factory()->create();
    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'product_name' => $product->name,
        'sku' => $product->sku,
        'price' => 250,
        'quantity' => 2,
        'subtotal' => 500,
        'product_snapshot' => ['id' => $product->id, 'name' => $product->name],
    ]);

    $order->delete();

    return $order;
}

/** @return array<string, string> */
function appPhone(Admin $admin, string $device = 'Phone A'): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken($device)->plainTextToken];
}

/**
 * Each request from the phone starts with an empty session, as on the real
 * server (tests otherwise share one in-memory session between requests,
 * which would hide a marker that only lived in the session).
 */
function asFreshPhoneRequest(): void
{
    app('session')->forgetDrivers();
    app()->forgetInstance('session.store');
}

beforeEach(function () {
    $this->mother = createMotherAdmin(['password' => bcrypt(APP_MOTHER_PASSWORD)]);
});

// ── Trashed orders ──────────────────────────────────────────────────────────

test('the app can restore a trashed order', function () {
    $order = appTrashedOrder();

    $this->patch(route('admin.orders.restore', $order->id), [], appPhone($this->mother))
        ->assertOk()
        ->assertJsonPath('flash.success', 'Order restored.');

    expect(Order::find($order->id))->not->toBeNull();
});

test('the mother admin can permanently delete from the app in two password steps', function () {
    $order = appTrashedOrder();
    $phone = appPhone($this->mother);

    asFreshPhoneRequest();
    $this->post(route('admin.orders.permanentDelete.confirm', $order->id), ['password' => APP_MOTHER_PASSWORD], $phone)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Password confirmed. Within 5 minutes, enter your password again and the order number to permanently delete it.');

    asFreshPhoneRequest();
    $this->delete(route('admin.orders.forceDelete', $order->id), ['password' => APP_MOTHER_PASSWORD, 'order_number' => $order->order_number], $phone)
        ->assertOk()
        ->assertJsonPath('flash.success', "Order {$order->order_number} was permanently deleted.");

    expect(Order::withTrashed()->find($order->id))->toBeNull()
        ->and(OrderDeletionAudit::where('outcome', 'deleted')->count())->toBe(1);
});

test('the app confirmation is single-use', function () {
    $order = appTrashedOrder();
    $phone = appPhone($this->mother);

    $this->post(route('admin.orders.permanentDelete.confirm', $order->id), ['password' => APP_MOTHER_PASSWORD], $phone)->assertOk();
    $this->delete(route('admin.orders.forceDelete', $order->id), ['password' => APP_MOTHER_PASSWORD, 'order_number' => 'WRONG'], $phone)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('order_number');

    $this->delete(route('admin.orders.forceDelete', $order->id), ['password' => APP_MOTHER_PASSWORD, 'order_number' => $order->order_number], $phone)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirmation');

    expect(Order::withTrashed()->find($order->id))->not->toBeNull();
});

test('a confirmation made on one phone cannot be used from another phone', function () {
    $order = appTrashedOrder();

    $this->post(route('admin.orders.permanentDelete.confirm', $order->id), ['password' => APP_MOTHER_PASSWORD], appPhone($this->mother, 'Phone A'))->assertOk();

    $this->delete(route('admin.orders.forceDelete', $order->id), ['password' => APP_MOTHER_PASSWORD, 'order_number' => $order->order_number], appPhone($this->mother, 'Phone B'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirmation');

    expect(Order::withTrashed()->find($order->id))->not->toBeNull();
});

test('a confirmation for one order cannot delete another', function () {
    $confirmed = appTrashedOrder();
    $other = appTrashedOrder();
    $phone = appPhone($this->mother);

    $this->post(route('admin.orders.permanentDelete.confirm', $confirmed->id), ['password' => APP_MOTHER_PASSWORD], $phone)->assertOk();

    $this->delete(route('admin.orders.forceDelete', $other->id), ['password' => APP_MOTHER_PASSWORD, 'order_number' => $other->order_number], $phone)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirmation');

    expect(Order::withTrashed()->find($other->id))->not->toBeNull();
});

test('the app confirmation expires after 5 minutes', function () {
    $order = appTrashedOrder();
    $phone = appPhone($this->mother);

    $this->post(route('admin.orders.permanentDelete.confirm', $order->id), ['password' => APP_MOTHER_PASSWORD], $phone)->assertOk();
    $this->travel(OrderPermanentDeletionService::MARKER_TTL_SECONDS + 1)->seconds();

    $this->delete(route('admin.orders.forceDelete', $order->id), ['password' => APP_MOTHER_PASSWORD, 'order_number' => $order->order_number], $phone)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirmation');

    expect(Order::withTrashed()->find($order->id))->not->toBeNull();
});

test('a browser confirmation still works as before, and a phone cannot use it', function () {
    $order = appTrashedOrder();

    actingAs($this->mother, 'admin')->post(route('admin.orders.permanentDelete.confirm', $order->id), ['password' => APP_MOTHER_PASSWORD])
        ->assertSessionHasNoErrors();

    $this->delete(route('admin.orders.forceDelete', $order->id), ['password' => APP_MOTHER_PASSWORD, 'order_number' => $order->order_number], appPhone($this->mother))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('confirmation');

    actingAs($this->mother, 'admin')->delete(route('admin.orders.forceDelete', $order->id), ['password' => APP_MOTHER_PASSWORD, 'order_number' => $order->order_number])
        ->assertRedirect();

    expect(Order::withTrashed()->find($order->id))->toBeNull();
});

test('permanent delete stays mother-only in the app', function () {
    $order = appTrashedOrder();

    $this->post(route('admin.orders.permanentDelete.confirm', $order->id), ['password' => APP_MOTHER_PASSWORD], appPhone(createAdmin(['password' => bcrypt(APP_MOTHER_PASSWORD)])))
        ->assertForbidden();

    expect(OrderDeletionAudit::count())->toBe(0);
});

// ── Incomplete orders ───────────────────────────────────────────────────────

test('the app can delete one incomplete order, or all of them', function () {
    $one = IncompleteOrder::factory()->create();
    IncompleteOrder::factory()->count(3)->create();
    $phone = appPhone($this->mother);

    $this->delete(route('admin.orders.incomplete.destroy', $one), [], $phone)->assertOk();
    expect(IncompleteOrder::find($one->id))->toBeNull();

    $this->delete(route('admin.orders.incomplete.destroyAll'), [], $phone)->assertOk();
    expect(IncompleteOrder::count())->toBe(0);
});

test('the app can convert an incomplete order into a real order', function () {
    $product = Product::factory()->create(['price' => 450, 'stock_quantity' => 10]);
    $incomplete = IncompleteOrder::factory()->create(['name' => 'Abandoned Customer', 'phone' => '01712345678']);

    $response = $this->post(route('admin.orders.incomplete.placeOrder', $incomplete), [
        'name' => 'Abandoned Customer',
        'phone' => '01712345678',
        'address_line1' => 'House 5, Road 2',
        'city' => 'Inside Dhaka City Corporation',
        'state' => 'Dhaka',
        'items' => [['product_id' => $product->id, 'variant_id' => null, 'quantity' => 2]],
    ], appPhone($this->mother))->assertOk();

    $order = Order::query()->firstOrFail();
    $response->assertJsonPath('redirect', route('admin.orders.show', $order));

    expect($product->refresh()->stock_quantity)->toBe(8)
        ->and(IncompleteOrder::find($incomplete->id))->toBeNull();
});
