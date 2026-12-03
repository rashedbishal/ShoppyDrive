<?php

declare(strict_types=1);

/*
 * DISC-112: the native CMS app reads the Return Requests page and performs
 * its three CMS actions (approve, reject, mark refunded) through the CMS's
 * own controller, permissions and PAY-RETURN-001 refund rules.
 */

use App\Enums\OrderStatus;
use App\Enums\ReturnStatus;
use App\Models\Admin;
use App\Models\Order;
use App\Models\Product;
use App\Models\ReturnRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function appReturnRequest(ReturnStatus $status = ReturnStatus::PENDING): ReturnRequest
{
    $user = User::factory()->create();
    $product = Product::factory()->create(['price' => 500]);
    $order = Order::create([
        'order_number' => 'ORD-APP-RET-'.uniqid(),
        'user_id' => $user->id,
        'status' => OrderStatus::DELIVERED,
        'payment_status' => 'paid',
        'payment_method' => 'cod',
        'subtotal' => 500,
        'shipping_cost' => 0,
        'discount' => 0,
        'tax' => 0,
        'total' => 500,
        'shipping_address' => ['name' => $user->name, 'phone' => '01700000000', 'address_line1' => 'House 1', 'city' => 'Dhaka', 'state' => 'Dhaka', 'country' => 'Bangladesh'],
        'billing_address' => [],
        'delivered_at' => now()->subDay(),
    ]);
    $item = $order->items()->create([
        'product_id' => $product->id, 'variant_id' => null, 'product_name' => $product->name,
        'price' => 500, 'quantity' => 1, 'subtotal' => 500, 'product_snapshot' => [],
    ]);
    courierVerifiedForRefund($order);

    return ReturnRequest::create([
        'order_id' => $order->id, 'user_id' => $user->id, 'reason' => 'Defective',
        'status' => $status, 'items' => [['order_item_id' => $item->id, 'product_id' => $product->id, 'quantity' => 1]],
    ]);
}

/** @return array<string, string> */
function appReturnHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

test('the app can read the return requests page with the refund maximum', function () {
    $approved = appReturnRequest(ReturnStatus::APPROVED);

    $this->get(route('admin.returns.index'), appReturnHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('component', 'admin/returns/index')
        ->assertJsonPath('props.returns.data.0.id', $approved->id)
        ->assertJsonPath('props.returns.data.0.max_refund', 500);
});

test('approving a return from the app runs the CMS action', function () {
    $returnRequest = appReturnRequest();

    $this->patch(route('admin.returns.approve', $returnRequest), [], appReturnHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('flash.success', 'Return request approved.');

    expect($returnRequest->fresh()->status)->toBe(ReturnStatus::APPROVED);
});

test('rejecting a return from the app saves the note for the customer', function () {
    $returnRequest = appReturnRequest();

    $this->patch(route('admin.returns.reject', $returnRequest), ['admin_note' => 'Outside policy.'], appReturnHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('flash.success', 'Return request rejected.');

    expect($returnRequest->fresh())
        ->status->toBe(ReturnStatus::REJECTED)
        ->admin_note->toBe('Outside policy.');
});

test('marking a return refunded from the app records the refund', function () {
    $returnRequest = appReturnRequest(ReturnStatus::APPROVED);

    $this->patch(route('admin.returns.markRefunded', $returnRequest), ['refund_amount' => 500, 'refund_method' => 'bKash'], appReturnHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('flash.success', 'Return marked as refunded.');

    expect($returnRequest->fresh())
        ->status->toBe(ReturnStatus::REFUNDED)
        ->refund_method->toBe('bKash');
});

test('the refund cap still refuses a larger amount from the app', function () {
    $returnRequest = appReturnRequest(ReturnStatus::APPROVED);

    $response = $this->patch(route('admin.returns.markRefunded', $returnRequest), ['refund_amount' => 900, 'refund_method' => 'bKash'], appReturnHeaders(createMotherAdmin()))
        ->assertOk();

    expect($response->json('flash.error'))->toBeString()->not->toBeEmpty()
        ->and($returnRequest->fresh()->status)->toBe(ReturnStatus::APPROVED);
});

test('the returns section permission still decides who may act from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['returns' => ['view']]]);
    $returnRequest = appReturnRequest();
    $headers = appReturnHeaders($viewer);

    $this->get(route('admin.returns.index'), $headers)->assertOk();
    $this->patch(route('admin.returns.approve', $returnRequest), [], $headers)->assertForbidden();

    expect($returnRequest->fresh()->status)->toBe(ReturnStatus::PENDING);
});
