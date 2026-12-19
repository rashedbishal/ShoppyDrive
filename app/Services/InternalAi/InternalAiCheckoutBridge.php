<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use App\Http\Controllers\CheckoutController;
use App\Http\Requests\PlaceOrderRequest;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;

/**
 * Places an order for the Internal AI through the application's own checkout:
 * the same PlaceOrderRequest validation and the same CheckoutController, with
 * its stock, price, coupon, shipping, idempotency and locking rules. Nothing of
 * that is repeated here. Success is decided only by finding the order in the
 * database under the checkout's own order token; a reply never names an order
 * number the database does not hold.
 */
class InternalAiCheckoutBridge
{
    /**
     * @param  array<string, mixed>  $payload  A checkout submission (see PlaceOrderRequest).
     * @return array{order: ?Order, error: ?string, stale: bool}
     */
    public function place(array $payload, ?User $user, Session $session): array
    {
        $token = (string) $payload['order_token'];

        // The same token already produced an order: that is the answer, never a second order.
        if (($existing = Order::query()->where('order_token', $token)->first()) !== null) {
            return ['order' => $existing, 'error' => null, 'stale' => false];
        }

        // A multi-product order passes through the visitor's real cart, so one visitor's attempts take turns: a second
        // request with the same confirmation waits, then finds the order the first one made.
        if (count($payload['items']) > 1) {
            $owner = $user !== null ? 'user:'.$user->id : 'session:'.$session->getId();

            try {
                return Cache::lock('ai-checkout-cart:'.$owner, 120)->block(30, fn (): array => $this->attempt($payload, $user, $session, $token));
            } catch (LockTimeoutException) {
                return ['order' => Order::query()->where('order_token', $token)->first(), 'error' => 'Your order is still being processed. Please wait a moment and try again.', 'stale' => false];
            }
        }

        return $this->attempt($payload, $user, $session, $token);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{order: ?Order, error: ?string, stale: bool}
     */
    private function attempt(array $payload, ?User $user, Session $session, string $token): array
    {
        if (($existing = Order::query()->where('order_token', $token)->first()) !== null) {
            return ['order' => $existing, 'error' => null, 'stale' => false];
        }

        $request = PlaceOrderRequest::create(route('checkout.store'), 'POST', $payload);
        $request->setLaravelSession($session);
        $request->setUserResolver(fn (): ?User => $user);
        $request->setContainer(app())->setRedirector(app('redirect'));

        try {
            $request->validateResolved();
        } catch (ValidationException $e) {
            return ['order' => null, 'error' => (string) collect($e->errors())->flatten()->first(), 'stale' => false];
        }

        $error = null;
        $stale = false;
        // Only a one-product order has its own temporary basket; any other goes through the visitor's real cart.
        $cart = count($payload['items']) > 1 ? $this->cartOf($user, $session) : null;
        $before = $cart?->items()->get()->map(fn (CartItem $item): array => $item->only($item->getFillable()))->all();

        try {
            $response = app(CheckoutController::class)->store($request);
            $error = $session->get('error');
            $stale = $session->has('priceUpdates');

            if ($error === null && $response->isRedirection()) {
                $bag = $session->get('errors');
                $error = $bag instanceof ViewErrorBag ? $bag->getBag('default')->first() : null;
            }
        } finally {
            // Messages meant for the checkout page must not leak into the next page view.
            $session->forget(['error', 'errors', 'priceUpdates', '_old_input', 'success']);
            $this->restoreCart($user, $session, $payload, $before);
        }

        $order = Order::query()->where('order_token', $token)->first();

        return ['order' => $order, 'error' => $order === null ? ($error !== null && $error !== '' ? (string) $error : 'The order could not be placed.') : null, 'stale' => $order === null && $stale];
    }

    private function cartOf(?User $user, Session $session): ?Cart
    {
        return $user !== null
            ? Cart::query()->where('user_id', $user->id)->first()
            : Cart::query()->where('session_id', $session->getId())->whereNull('user_id')->first();
    }

    /**
     * The checkout writes the submitted lines into the visitor's real cart. Whatever the outcome, the cart goes back
     * to how it was for those products, so a refused order leaves nothing behind and an order does not erase an
     * earlier cart line for the same product.
     *
     * @param  array<string, mixed>  $payload
     * @param  list<array<string, mixed>>|null  $before
     */
    private function restoreCart(?User $user, Session $session, array $payload, ?array $before): void
    {
        if ($before === null && count($payload['items']) < 2) {
            return;
        }

        $cart = $this->cartOf($user, $session);
        $key = fn (array $row): string => $row['product_id'].':'.($row['variant_id'] ?? '-');
        $submitted = collect($payload['items'])->mapWithKeys(fn (array $line): array => [$key($line) => (int) $line['quantity']])->all();
        $previous = collect($before ?? [])->filter(fn (array $row): bool => isset($submitted[$key($row)]))->groupBy($key);

        // A row is only touched if it still holds what this order's checkout wrote; one the customer changed
        // meanwhile (another tab, another device) is a legitimate change and is left alone.
        if ($cart !== null) {
            foreach ($cart->items()->get() as $item) {
                if (isset($submitted[$key($item->only(['product_id', 'variant_id']))]) && $item->quantity === $submitted[$key($item->only(['product_id', 'variant_id']))]) {
                    $item->delete();
                }
            }
        }

        foreach ($previous as $rows) {
            $exists = $cart?->items()->where('product_id', $rows[0]['product_id'])->where('variant_id', $rows[0]['variant_id'] ?? null)->exists();

            if ($exists) {
                continue;
            }

            $cart ??= Cart::query()->create($user !== null ? ['user_id' => $user->id] : ['session_id' => $session->getId()]);

            foreach ($rows as $row) {
                $cart->items()->create($row);
            }
        }
    }
}
