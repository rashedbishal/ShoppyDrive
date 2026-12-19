<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * "my last order" and its relatives mean the order status of the newest order,
 * not a product search ("last" once matched a product's description).
 */

beforeEach(function () {
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Cache::flush();
});

function lastOrderSay(string $message): string
{
    return (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

function lastOrderFor(User $user, string $number, int $total, int $daysAgo = 0): Order
{
    $order = Order::create(['order_number' => $number, 'user_id' => $user->id, 'status' => OrderStatus::PENDING, 'payment_status' => 'unpaid', 'payment_method' => 'cod', 'subtotal' => $total, 'total' => $total, 'shipping_address' => ['name' => 'Alice', 'phone' => '01712345678'], 'billing_address' => ['name' => 'Alice']]);
    $order->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

    return $order;
}

it('shows the newest order for "my last order" and similar wordings', function (string $message) {
    $user = User::factory()->create();
    lastOrderFor($user, 'ORD-20260101-OLDOLD', 100, 5);
    lastOrderFor($user, 'ORD-20260102-NEWNEW', 200);
    $this->actingAs($user);

    $reply = lastOrderSay($message);

    expect($reply)->toContain('ORD-20260102-NEWNEW')->not->toContain('ORD-20260101-OLDOLD');
})->with(['my last order', 'last order', 'my latest order', 'my most recent order', 'my previous order', 'amar shesh order', 'আমার শেষ অর্ডার']);

it('never shows another customer\'s order for "my last order"', function () {
    $other = User::factory()->create();
    lastOrderFor($other, 'ORD-20260103-OTHERS', 300);
    $this->actingAs(User::factory()->create());

    expect(lastOrderSay('my last order'))->not->toContain('ORD-20260103-OTHERS');
});

it('asks a guest for the order number and mobile number instead of showing anything', function () {
    lastOrderFor(User::factory()->create(), 'ORD-20260104-GUESTNO', 400);

    expect(lastOrderSay('my last order'))->not->toContain('ORD-20260104-GUESTNO')->toContain('order number');
});

it('keeps "latest products" as a product question', function () {
    expect(lastOrderSay('show the latest products'))->not->toContain('order number');
});
