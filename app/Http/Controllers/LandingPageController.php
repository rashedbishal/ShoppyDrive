<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Exceptions\InsufficientStockException;
use App\Models\FlashSaleItem;
use App\Models\LandingPage;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PendingCheckout;
use App\Models\Product;
use App\Models\ReceivedSms;
use App\Models\Setting;
use App\Services\InventoryService;
use App\Services\LandingComboService;
use App\Services\PendingCodLimit;
use App\Services\ShippingCostCalculator;
use App\Support\BangladeshDistricts;
use App\Support\BangladeshiPhone;
use App\Support\CartManager;
use App\Support\LandingPageLanguage;
use App\Support\OrderInvoice;
use App\Support\OrderNumberGenerator;
use App\Support\PaidOrderStockFailure;
use App\Support\SafeLogContext;
use App\Support\SmsForwarderHeartbeat;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LandingPageController extends Controller
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly CartManager $cartManager,
        private readonly ShippingCostCalculator $shippingCalculator,
        private readonly PendingCodLimit $pendingCodLimit,
        private readonly LandingComboService $combos,
    ) {}

    public function show(string $slug): Response|RedirectResponse
    {
        // The promoted product can be deleted/deactivated after the landing
        // page link is already out in ads — without this, an old link would
        // 500 instead of 404 when `page->product` turns out to be null.
        $page = LandingPage::where('slug', $slug)
            ->where('is_active', true)
            // The page's own product, switched off in the shop or not: a
            // landing page may promote an inactive or unpublished product.
            // Still gone: a deleted product (the relation excludes
            // soft-deleted ones) and one whose category/brand is deactivated.
            ->whereHas('product', fn ($q) => $q->taxonomyActive())
            ->with([
                // PERF-001: variants.media — ProductVariant's appended
                // `image` accessor otherwise lazy-loads it per variant.
                'product' => fn ($q) => $q->with(['media', 'variants.media']),
            ])
            ->firstOrFail();

        return Inertia::render('landing/LandingPage', [
            'page' => [
                'id' => $page->id,
                'title' => $page->title,
                'slug' => $page->slug,
                'sections' => $page->getSections(),
                'max_order_quantity' => (int) $page->max_order_quantity,
                // DISC-65: Bangla is only sent when the page has it turned on.
                ...$this->languageProps($page),
            ],
            'product' => $product = $this->serializeProduct($page->product),
            'combos' => $this->combos->forDisplay(
                $page,
                $page->product,
                collect($product['variants'])->mapWithKeys(fn (array $variant): array => [$variant['id'] => (float) $variant['price']])->all(),
            ),
            'bkashNumber' => Setting::find('bkash_number')?->value,
            'nagadNumber' => Setting::find('nagad_number')?->value,
            'siteName' => Setting::find('site_name')?->value ?? config('app.name'),
            'siteLogo' => Setting::find('logo')?->value,
            // Populated after mobile banking order submission
            'pendingPayment' => session('lp_pending_payment'),
            // A fresh, unguessable per-render token the order form submits
            // back — see placeOrder()'s idempotency handling (CART-01). A
            // page reload issues a new one; only a retry of this exact
            // render's form carries the same token.
            'orderToken' => (string) Str::uuid(),
        ]);
    }

    /**
     * How long a successful submission's outcome (which order/payment
     * session it produced) stays cached, so a retry of the same form
     * render — arriving after the original request already finished — is
     * redirected to that same destination instead of creating anything
     * new. Matches `PendingCheckout`'s own existing 2-hour expiry
     * convention rather than inventing a new window.
     */
    private const ORDER_TOKEN_RESULT_TTL_HOURS = 2;

    /**
     * How long a request will wait for a lock held by a concurrent
     * submission of the exact same token before giving up and reporting
     * "still processing" rather than guessing. COD/mobile-banking order
     * creation here is a handful of queries — well under this.
     */
    private const ORDER_TOKEN_LOCK_WAIT_SECONDS = 10;

    /**
     * A product without variants is ordered with one `quantity`; one with
     * variants is ordered with `items`, a line per variant (each its own
     * quantity). Either way the page's own "most units per order" limit
     * (Admin > Landing pages) caps the total, checked in orderLines().
     *
     * @return array<string, mixed>
     */
    private function quantityRules(LandingPage $page, Product $product): array
    {
        $max = max(1, (int) $page->max_order_quantity);

        if ($product->variants->isEmpty()) {
            return ['quantity' => ['required', 'integer', 'min:1', 'max:'.$max]];
        }

        return [
            'items' => ['nullable', 'array', 'max:'.$product->variants->count()],
            'items.*.variant_id' => ['required', 'integer', 'distinct', Rule::in($product->variants->pluck('id')->all())],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:'.$max],
            // A combo (Admin > Landing pages) is a set of this product's own
            // variants sold together; it is expanded into ordinary variant lines.
            'combos' => ['nullable', 'array', 'max:'.max(1, count($this->combos->definitions($page, $product)))],
            'combos.*.combo_id' => ['required', 'string', 'distinct', Rule::in(array_keys($this->combos->definitions($page, $product)))],
            'combos.*.quantity' => ['required', 'integer', 'min:1', 'max:'.$max],
        ];
    }

    /**
     * The validated order as lines of variant id (null for a product without
     * variants) and quantity, in variant-id order so concurrent orders take
     * their stock locks in the same order. Total units are capped here. A
     * combo contributes one line per component variant, tagged with the combo
     * it came from so completeLandingPageOrder() can price it as a set.
     *
     * @return list<array{variant_id: int|null, quantity: int, combo?: array{key: string, id: string, name: string, price: float|null, quantity: int}}>
     */
    private function orderLines(Request $request, LandingPage $page, Product $product, string $language = LandingPageLanguage::ENGLISH): array
    {
        $bangla = LandingPageLanguage::isBangla($language);

        if ($product->variants->isEmpty()) {
            $lines = [['variant_id' => null, 'quantity' => (int) $request->input('quantity')]];
        } else {
            $lines = collect($request->input('items', []))
                ->map(fn ($item): array => ['variant_id' => (int) $item['variant_id'], 'quantity' => (int) $item['quantity']])
                ->all();

            $definitions = $this->combos->definitions($page, $product);

            foreach ($request->input('combos', []) as $index => $chosen) {
                $combo = $definitions[(string) $chosen['combo_id']];
                $comboQuantity = (int) $chosen['quantity'];

                foreach ($combo['items'] as $component) {
                    $lines[] = [
                        'variant_id' => $component['variant_id'],
                        'quantity' => $component['quantity'] * $comboQuantity,
                        'combo' => ['key' => "{$combo['id']}#{$index}", 'id' => $combo['id'], 'name' => $combo['name'], 'price' => $combo['price'], 'quantity' => $comboQuantity],
                    ];
                }
            }

            if ($lines === []) {
                throw ValidationException::withMessages(['items' => $bangla ? LandingPageLanguage::message('choose_option') : 'Choose at least one option and quantity.']);
            }

            usort($lines, fn (array $a, array $b): int => $a['variant_id'] <=> $b['variant_id']);
        }

        $max = max(1, (int) $page->max_order_quantity);

        if (array_sum(array_column($lines, 'quantity')) > $max) {
            throw ValidationException::withMessages([
                $product->variants->isEmpty() ? 'quantity' : 'items' => $bangla
                    ? LandingPageLanguage::message('max_units', ['max' => LandingPageLanguage::digits($max)])
                    : "You can order up to {$max} items at a time.",
            ]);
        }

        return $lines;
    }

    public function placeOrder(Request $request, string $slug): RedirectResponse
    {
        $page = LandingPage::where('slug', $slug)
            ->where('is_active', true)
            ->whereHas('product', fn ($q) => $q->taxonomyActive())
            ->with('product.variants')
            ->firstOrFail();
        $product = $page->product;

        // FSA-21: accept the common country-code/separator variants a
        // customer might type (+8801..., 8801..., spaces, hyphens) but
        // always validate and store the plain local 01XXXXXXXXX shape —
        // matching the strict rule every other order-creation path
        // (PlaceOrderRequest, ConvertIncompleteOrderRequest,
        // TrackIncompleteOrderRequest) already enforces. Only
        // whitespace/hyphens are stripped, never every non-digit
        // character, so malformed input can't be reshaped into something
        // that happens to pass.
        $request->merge(['phone' => BangladeshiPhone::normalize($request->string('phone')->toString())]);

        // DISC-65: the visitor's language, for the messages only.
        $language = LandingPageLanguage::fromRequest($request, $page);

        $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'regex:/^01[3-9][0-9]{8}$/'],
            'email' => ['nullable', 'email', 'max:150'],
            'address_line1' => ['required', 'string', 'max:200'],
            'address_line2' => ['nullable', 'string', 'max:200'],
            'city' => ['required', 'string', 'max:60'],
            'state' => ['required', 'string', 'max:60', Rule::in(BangladeshDistricts::ALL)],
            'postal_code' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string', 'max:500'],
            ...$this->quantityRules($page, $product),
            'payment_method' => ['required', 'in:cod,mobile_banking'],
            'provider' => ['required_if:payment_method,mobile_banking', 'nullable', 'in:bkash,nagad'],
            // Missing/malformed must fail validation here, never silently
            // skip the idempotency check below (CART-01).
            'order_token' => ['required', 'uuid'],
            // BIZ-011: honeypot, see PlaceOrderRequest.
            'sd_confirm_ref' => ['prohibited'],
        ], LandingPageLanguage::isBangla($language) ? LandingPageLanguage::orderValidationMessages(max(1, (int) $page->max_order_quantity)) : [
            'phone.regex' => 'Enter a valid 11-digit Bangladeshi phone number (e.g. 01712345678).',
            'sd_confirm_ref.prohibited' => 'We could not place this order. Please refresh the page and try again.',
            'items.required' => 'Choose at least one option and quantity.',
            'items.min' => 'Choose at least one option and quantity.',
            'items.*.variant_id.in' => 'One of the selected options is no longer available. Please refresh the page.',
        ]);

        $lines = $this->orderLines($request, $page, $product, $language);

        // OPS-005: see PlaceOrderRequest::withValidator() for why.
        if ($request->input('payment_method') === 'mobile_banking' && SmsForwarderHeartbeat::isDown()) {
            throw ValidationException::withMessages([
                'payment_method' => LandingPageLanguage::isBangla($language)
                    ? LandingPageLanguage::message('mobile_banking_unavailable')
                    : 'Mobile payment verification is temporarily unavailable. Please choose Cash on Delivery instead.',
            ]);
        }

        $orderToken = $request->string('order_token')->toString();
        $resultKey = "lp-order-result:{$orderToken}";

        if (($cached = Cache::get($resultKey)) !== null) {
            return $this->redirectForCachedLandingOrder($cached, $slug);
        }

        // BIZ-023: the cache forgets on deploy; the order itself doesn't.
        if (($placed = $this->redirectForPlacedOrder($orderToken)) !== null) {
            return $placed;
        }

        $lock = Cache::lock("lp-order-lock:{$orderToken}", self::ORDER_TOKEN_LOCK_WAIT_SECONDS * 3);

        try {
            return $lock->block(self::ORDER_TOKEN_LOCK_WAIT_SECONDS, function () use ($request, $page, $product, $slug, $resultKey, $lines, $language) {
                // The other holder may have finished and released between
                // our first check above and actually acquiring the lock.
                if (($cached = Cache::get($resultKey)) !== null) {
                    return $this->redirectForCachedLandingOrder($cached, $slug);
                }

                return $this->completeLandingPageOrder($request, $page, $product, $slug, $resultKey, $lines, $language);
            });
        } catch (LockTimeoutException) {
            // Someone else is actively processing this exact submission and
            // hasn't finished yet — never fall through to creating a second
            // order/PendingCheckout; ask the customer to wait rather than
            // guess at what happened.
            return back()
                ->withErrors(['order_token' => LandingPageLanguage::isBangla($language)
                    ? LandingPageLanguage::message('still_processing')
                    : 'Your order is still being processed. Please wait a moment and try again.'])
                ->withInput();
        }
    }

    /**
     * BE-001: a main-checkout payment token opened under a landing-page URL
     * has none of the landing-page fields these actions read and used to
     * crash. A token must belong to the landing page in the URL; an
     * unknown token still falls through to the existing "expired" redirect.
     */
    private function abortUnlessStagedByLandingPage(?PendingCheckout $pending, string $slug): void
    {
        if ($pending === null) {
            return;
        }

        $belongsHere = $pending->landing_page_id !== null
            && LandingPage::whereKey($pending->landing_page_id)->where('slug', $slug)->exists();

        abort_unless($belongsHere, 404);
    }

    private function redirectForPlacedOrder(string $orderToken): ?RedirectResponse
    {
        $guestToken = Order::withTrashed()->where('order_token', $orderToken)->value('guest_token');

        return $guestToken === null ? null : redirect()->route('lp.confirmation', $guestToken);
    }

    private function redirectForCachedLandingOrder(array $cached, string $slug): RedirectResponse
    {
        if ($cached['type'] === 'cod') {
            return redirect()->route('lp.confirmation', $cached['guest_token']);
        }

        session()->flash('lp_pending_payment', [
            'token' => $cached['pending_token'],
            'amount' => $cached['amount'],
            'order_number' => $cached['order_number'],
            'provider' => $cached['provider'],
        ]);

        return redirect()->route('lp.show', $slug);
    }

    /**
     * @param  list<array{variant_id: int|null, quantity: int}>  $lines
     */
    private function completeLandingPageOrder(Request $request, LandingPage $page, mixed $product, string $slug, string $resultKey, array $lines, string $language = LandingPageLanguage::ENGLISH): RedirectResponse
    {
        $product->loadMissing(['media', 'variants.media']);
        $primaryImage = $product->media->where('is_primary', true)->first()?->path ?? $product->media->first()?->path;

        $itemsData = [];
        $comboGroups = [];

        foreach ($lines as $index => $line) {
            $variant = $line['variant_id'] !== null ? $product->variants->firstWhere('id', $line['variant_id']) : null;
            $price = $this->cartManager->resolvePrice($product->id, $line['variant_id']);

            $itemsData[$index] = [
                'product_id' => $product->id,
                'variant_id' => $line['variant_id'],
                'product_name' => $product->name,
                'sku' => $variant?->sku ?? $product->sku ?? '',
                'price' => $price,
                'quantity' => $line['quantity'],
                'subtotal' => round($price * $line['quantity'], 2),
                'product_snapshot' => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'sku' => $variant?->sku ?? $product->sku,
                    'price' => $price,
                    'image' => $variant?->image ?? $primaryImage,
                    'variant_attributes' => $variant?->attributes,
                    ...(isset($line['combo']) ? ['combo' => ['id' => $line['combo']['id'], 'name' => $line['combo']['name']]] : []),
                ],
            ];

            if (isset($line['combo'])) {
                $comboGroups[$line['combo']['key']]['combo'] = $line['combo'];
                $comboGroups[$line['combo']['key']]['indexes'][] = $index;
            }
        }

        // A combo with a fixed price: its component lines share that price.
        foreach ($comboGroups as $group) {
            $allocation = $this->combos->allocate(
                $group['combo']['price'],
                $group['combo']['quantity'],
                array_map(fn (int $index): array => ['base_price' => (float) $itemsData[$index]['price'], 'quantity' => $itemsData[$index]['quantity']], $group['indexes']),
            );

            foreach ($group['indexes'] as $position => $index) {
                $itemsData[$index]['price'] = $allocation[$position]['price'];
                $itemsData[$index]['subtotal'] = $allocation[$position]['subtotal'];
                $itemsData[$index]['product_snapshot']['price'] = $allocation[$position]['price'];
            }
        }

        $itemsData = array_values($itemsData);

        $qty = array_sum(array_column($lines, 'quantity'));
        $subtotal = round(array_sum(array_column($itemsData, 'subtotal')), 2);
        $shippingCost = $this->shippingCalculator->forItemsWithoutBundles(
            ['state' => $request->state, 'city' => $request->city],
            [['free_delivery' => (bool) $product->free_delivery, 'free_delivery_min_qty' => $product->free_delivery_min_qty, 'quantity' => $qty]],
            $subtotal,
        );
        $total = $subtotal + $shippingCost;

        $shippingAddress = [
            'name' => $request->name,
            'phone' => $request->phone,
            'email' => $request->email ?? '',
            'address_line1' => $request->address_line1,
            'address_line2' => $request->address_line2 ?? '',
            'city' => $request->city,
            'state' => $request->state,
            'postal_code' => $request->postal_code ?? '',
            'country' => 'Bangladesh',
        ];

        $customerNotes = filled($request->input('notes')) ? trim((string) $request->input('notes')) : null;

        if ($request->payment_method === 'cod') {
            $guestToken = Str::random(40);
            $orderNumber = OrderNumberGenerator::generate();

            try {
                $order = DB::transaction(function () use ($request, $page, $product, $qty, $shippingAddress, $itemsData, $subtotal, $shippingCost, $total, $guestToken, $orderNumber, $customerNotes) {
                    // BIZ-011: before any stock is taken.
                    $this->pendingCodLimit->assertWithinLimit($shippingAddress['phone'], [$product->id => $qty]);

                    $order = Order::create([
                        'order_number' => $orderNumber,
                        'user_id' => auth()->id(),
                        'landing_page_id' => $page->id,
                        'guest_token' => $guestToken,
                        'order_token' => $request->string('order_token')->toString(),
                        'status' => 'pending',
                        'payment_status' => 'unpaid',
                        'payment_method' => PaymentMethod::COD->value,
                        'subtotal' => $subtotal,
                        'shipping_cost' => $shippingCost,
                        'discount' => 0,
                        'tax' => 0,
                        'total' => $total,
                        'shipping_address' => $shippingAddress,
                        'billing_address' => $shippingAddress,
                        'notes' => $customerNotes,
                    ]);

                    $order->statusHistories()->create(['status' => 'pending', 'notes' => 'Order placed via landing page.']);

                    // All lines or none: a line that is out of stock throws and
                    // the whole order (and every stock change) rolls back.
                    foreach ($itemsData as $itemData) {
                        $flashSaleItemId = $this->inventory->decrementForOrderItem($order, $itemData['product_id'], $itemData['variant_id'], $itemData['quantity'], (float) $itemData['price']);
                        $order->items()->create([...$itemData, 'flash_sale_item_id' => $flashSaleItemId]);
                    }

                    return $order;
                });
            } catch (UniqueConstraintViolationException $e) {
                // BIZ-023: another request placed this exact submission first.
                return $this->redirectForPlacedOrder($request->string('order_token')->toString()) ?? throw $e;
            } catch (InsufficientStockException $e) {
                // Not cached as a result — a failed attempt must not poison
                // this token; the customer (or a genuine retry of it) can
                // still try again once stock is available.
                return back()->withErrors(['quantity' => $this->stockMessage($e, $page, $language)])->withInput();
            }

            Cache::put($resultKey, ['type' => 'cod', 'guest_token' => $guestToken], now()->addHours(self::ORDER_TOKEN_RESULT_TTL_HOURS));

            return redirect()->route('lp.confirmation', $guestToken);
        }

        // Mobile banking
        // BIZ-006: nothing else here ever checked stock before this point —
        // decrementForOrderItem() only runs once the customer has already
        // paid and submitted their TrxID (below, in submitPayment()).
        try {
            foreach ($itemsData as $itemData) {
                $this->inventory->assertAvailable($itemData['product_id'], $itemData['variant_id'], $itemData['quantity'], (float) $itemData['price']);
            }
        } catch (InsufficientStockException $e) {
            return back()->withErrors(['quantity' => $this->stockMessage($e, $page, $language)])->withInput();
        }

        $guestToken = Str::random(40);
        $orderNumber = OrderNumberGenerator::generate();
        $pendingToken = (string) Str::uuid();

        PendingCheckout::create([
            'token' => $pendingToken,
            'user_id' => auth()->id(),
            'landing_page_id' => $page->id,
            'guest_token' => $guestToken,
            'checkout_data' => [
                'order_number' => $orderNumber,
                'shipping_address' => $shippingAddress,
                'items' => $itemsData,
                'subtotal' => $subtotal,
                'shipping_cost' => $shippingCost,
                'discount' => 0,
                'coupon_id' => null,
                'coupon_code' => null,
                'tax' => 0,
                'total' => $total,
                'provider' => $request->provider,
                'landing_page_id' => $page->id,
                'guest_token' => $guestToken,
                'notes' => $customerNotes,
            ],
            'expires_at' => now()->addHours(2),
        ]);

        Cache::put($resultKey, [
            'type' => 'mobile_banking',
            'pending_token' => $pendingToken,
            'amount' => $total,
            'order_number' => $orderNumber,
            'provider' => $request->provider,
        ], now()->addHours(self::ORDER_TOKEN_RESULT_TTL_HOURS));

        // Flash payment context and return to the same landing page
        // so the TxnID step happens inline without leaving the page.
        session()->flash('lp_pending_payment', [
            'token' => $pendingToken,
            'amount' => $total,
            'order_number' => $orderNumber,
            'provider' => $request->provider,
        ]);

        return redirect()->route('lp.show', $slug);
    }

    public function payment(string $slug, string $token): Response|RedirectResponse
    {
        $pending = PendingCheckout::where('token', $token)->first();
        $this->abortUnlessStagedByLandingPage($pending, $slug);

        if (! $pending || $pending->isExpired()) {
            return redirect()->route('lp.show', $slug)->with('error', 'Payment session expired. Please try again.');
        }

        if ($pending->order_number !== null) {
            $guestToken = $pending->guest_token ?? $pending->checkout_data['guest_token'] ?? null;
            if ($guestToken) {
                return redirect()->route('lp.confirmation', $guestToken);
            }
        }

        return Inertia::render('landing/LandingPayment', [
            'token' => $token,
            'slug' => $slug,
            'amount' => $pending->checkout_data['total'],
            'orderNumber' => $pending->checkout_data['order_number'],
            'provider' => $pending->checkout_data['provider'],
            'bkashNumber' => Setting::find('bkash_number')?->value,
            'nagadNumber' => Setting::find('nagad_number')?->value,
            'siteName' => Setting::find('site_name')?->value ?? config('app.name'),
            'siteLogo' => Setting::find('logo')?->value,
            'language' => $this->languagePropsFor($pending->landing_page_id),
        ]);
    }

    public function submitPayment(Request $request, string $slug, string $token): RedirectResponse
    {
        // DISC-65: the visitor's language, for the messages only.
        $language = LandingPageLanguage::fromRequest($request, LandingPage::where('slug', $slug)->first());
        $bangla = LandingPageLanguage::isBangla($language);

        $request->validate([
            'transaction_id' => ['required', 'string', 'min:4', 'max:40'],
        ], $bangla ? LandingPageLanguage::paymentValidationMessages() : []);

        $pending = PendingCheckout::where('token', $token)->first();
        $this->abortUnlessStagedByLandingPage($pending, $slug);

        if (! $pending || $pending->isExpired()) {
            return redirect()->route('lp.show', $slug)->with('error', $bangla ? LandingPageLanguage::message('session_expired') : 'Payment session expired.');
        }

        if ($pending->order_number !== null) {
            $guestToken = $pending->guest_token ?? $pending->checkout_data['guest_token'] ?? null;
            if ($guestToken) {
                return redirect()->route('lp.confirmation', $guestToken);
            }
        }

        $transactionId = strtoupper(trim($request->transaction_id));
        $provider = $pending->checkout_data['provider'];
        $expectedAmount = (float) $pending->checkout_data['total'];
        $guestToken = $pending->guest_token ?? $pending->checkout_data['guest_token'];

        // DISC-19: see MobilePaymentController::submit().
        $verifiedSms = null;

        try {
            $order = DB::transaction(function () use ($pending, $provider, $transactionId, $expectedAmount, $guestToken, &$verifiedSms): Order {
                $freshPending = PendingCheckout::lockForUpdate()->find($pending->id);

                if ($freshPending === null || $freshPending->isExpired()) {
                    throw new \RuntimeException('expired');
                }

                if ($freshPending->order_number !== null) {
                    return Order::where('order_number', $freshPending->order_number)->firstOrFail();
                }

                // See MobilePaymentController::submit() — the row is locked
                // regardless of match status so a unique DB constraint on
                // (provider, parsed_transaction_id) lets us tell "already
                // consumed" apart from "never existed" for the same reasons.
                $sms = ReceivedSms::lockForUpdate()
                    ->where('parsed_transaction_id', $transactionId)
                    ->where('provider', $provider)
                    ->first();

                if ($sms && $sms->is_matched) {
                    throw new \RuntimeException('already_used');
                }

                if (! $sms) {
                    $existsOtherProvider = ReceivedSms::where('parsed_transaction_id', $transactionId)
                        ->where('is_matched', false)->exists();
                    throw new \RuntimeException($existsOtherProvider ? 'wrong_provider' : 'not_found');
                }

                // BIZ-025: the payment must have reached us after this checkout
                // started (owner: strict). A known but unused TrxID from an
                // earlier payment (e.g. seen in a shared screenshot) can no
                // longer pay for someone else's same-amount order. Compares our
                // own server's receive time (created_at), not the forwarder
                // phone's clock (received_at), so a slow phone clock can't
                // refuse a genuine payment.
                if ($sms->created_at->lt($freshPending->created_at)) {
                    throw new \RuntimeException('before_checkout');
                }

                // See MobilePaymentController::submit() — a matching
                // transaction ID alone is not proof of payment for the
                // right amount; an unparseable SMS amount must fail
                // closed, not be treated as "nothing to contradict the
                // claim."
                if ($sms->parsed_amount === null) {
                    throw new \RuntimeException('amount_unavailable');
                }

                if (abs($sms->parsed_amount - $expectedAmount) > 1) {
                    throw new \RuntimeException('amount_mismatch:'.$sms->parsed_amount);
                }

                $verifiedSms = $sms;

                $data = $freshPending->checkout_data;
                $providerLabel = $provider === 'bkash' ? 'Bkash' : 'Nagad';

                $order = Order::create([
                    'order_number' => $data['order_number'],
                    'user_id' => $freshPending->user_id,
                    'landing_page_id' => $data['landing_page_id'] ?? $freshPending->landing_page_id,
                    'guest_token' => $guestToken,
                    'status' => 'processing',
                    'payment_status' => PaymentStatus::PAID->value,
                    'payment_method' => PaymentMethod::MobileBanking->value,
                    'subtotal' => $data['subtotal'],
                    'shipping_cost' => $data['shipping_cost'],
                    'discount' => $data['discount'],
                    'coupon_id' => $data['coupon_id'],
                    'coupon_code' => $data['coupon_code'],
                    'tax' => $data['tax'],
                    'total' => $data['total'],
                    'shipping_address' => $data['shipping_address'],
                    'billing_address' => $data['shipping_address'],
                    'notes' => $data['notes'] ?? null,
                ]);

                $order->statusHistories()->create([
                    'status' => 'processing',
                    'notes' => "Payment confirmed via {$providerLabel}. TrxID: {$transactionId}",
                ]);

                foreach ($data['items'] as $item) {
                    $flashSaleItemId = $this->inventory->decrementForOrderItem($order, $item['product_id'], $item['variant_id'], $item['quantity'], (float) $item['price']);
                    $order->items()->create([...$item, 'flash_sale_item_id' => $flashSaleItemId]);
                }

                Payment::create([
                    'order_id' => $order->id,
                    'method' => PaymentMethod::MobileBanking->value,
                    'amount' => $data['total'],
                    'status' => PaymentStatus::PAID,
                    'transaction_id' => $transactionId,
                    'gateway_response' => ['provider' => $provider, 'sms_id' => $sms->id],
                ]);

                $sms->update(['is_matched' => true, 'matched_order_id' => $order->id]);
                $freshPending->update(['order_number' => $order->order_number]);

                Log::info('[LandingPage] Order confirmed', ['order_number' => $order->order_number]);

                return $order;
            });
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            $providerLabel = $provider === 'bkash' ? 'Bkash' : 'Nagad';

            // Re-flash the payment context so the inline payment UI reappears
            $pendingFlash = [
                'token' => $token,
                'amount' => $expectedAmount,
                'order_number' => $pending->checkout_data['order_number'],
                'provider' => $provider,
            ];

            if ($msg === 'expired') {
                return redirect()->route('lp.show', $slug)->with('error', $bangla ? LandingPageLanguage::message('session_expired_order_again') : 'Payment session expired. Please place your order again.');
            }

            session()->flash('lp_pending_payment', $pendingFlash);

            if ($bangla) {
                return $this->banglaPaymentFailure($e, $msg, $slug, $pending, $verifiedSms, $provider, $transactionId, $expectedAmount);
            }

            return match (true) {
                $e instanceof InsufficientStockException && $verifiedSms !== null => redirect()->route('lp.show', $slug)
                    ->withErrors(['transaction_id' => PaidOrderStockFailure::handle($pending, $verifiedSms, $provider, $transactionId, $e)]),
                $e instanceof InsufficientStockException => redirect()->route('lp.show', $slug)
                    ->withErrors(['transaction_id' => $msg]),
                $msg === 'not_found' => redirect()->route('lp.show', $slug)
                    ->withErrors(['transaction_id' => "Transaction ID not found in our {$providerLabel} records. Please double-check the ID from your SMS."]),
                $msg === 'wrong_provider' => redirect()->route('lp.show', $slug)
                    ->withErrors(['transaction_id' => 'This Transaction ID belongs to a different payment provider.']),
                // BIZ-025: same generic answer for "used" and "too old".
                $msg === 'already_used', $msg === 'before_checkout' => redirect()->route('lp.show', $slug)
                    ->withErrors(['transaction_id' => "This Transaction ID can't be used for this order. If you paid for this order, please contact support with your Transaction ID."]),
                $msg === 'amount_unavailable' => redirect()->route('lp.show', $slug)
                    ->withErrors(['transaction_id' => "We couldn't automatically verify the amount for this transaction. Please contact support with your Transaction ID so we can confirm it manually."]),
                str_starts_with($msg, 'amount_mismatch:') => redirect()->route('lp.show', $slug)
                    ->withErrors(['transaction_id' => 'The amount of this payment does not match your order total of ৳'.$expectedAmount.'. Please check the Transaction ID or contact support.']),
                default => (function () use ($e, $slug) {
                    Log::error('[LandingPage] Unexpected payment error', SafeLogContext::exception($e));

                    return redirect()->route('lp.show', $slug)->with('error', 'Something went wrong. Please contact support.');
                })(),
            };
        }

        return redirect()->route('lp.confirmation', $guestToken);
    }

    /**
     * DISC-65: submitPayment()'s failure answers, in Bangla. Same outcomes,
     * same side effects (PaidOrderStockFailure still records and alerts).
     */
    private function banglaPaymentFailure(\RuntimeException $e, string $msg, string $slug, PendingCheckout $pending, ?ReceivedSms $verifiedSms, string $provider, string $transactionId, float $expectedAmount): RedirectResponse
    {
        $page = LandingPage::where('slug', $slug)->first();
        $back = fn (string $message): RedirectResponse => redirect()->route('lp.show', $slug)->withErrors(['transaction_id' => $message]);

        if ($e instanceof InsufficientStockException && $verifiedSms !== null) {
            PaidOrderStockFailure::handle($pending, $verifiedSms, $provider, $transactionId, $e);
            $productNameBn = $page?->banglaSections()['product']['name'] ?? null;
            $item = $e->productName !== null
                ? '"'.(filled($productNameBn) ? $productNameBn : $e->productName).'"'
                : 'আপনার অর্ডারের একটি পণ্য';

            return $back(LandingPageLanguage::message('paid_out_of_stock', [
                'amount' => LandingPageLanguage::money($expectedAmount),
                'trx' => $transactionId,
                'item' => $item,
            ]));
        }

        return match (true) {
            $e instanceof InsufficientStockException => $back($page !== null ? $this->stockMessage($e, $page, LandingPageLanguage::BANGLA) : $msg),
            $msg === 'not_found' => $back(LandingPageLanguage::message('trx_not_found', ['provider' => LandingPageLanguage::providerName($provider)])),
            $msg === 'wrong_provider' => $back(LandingPageLanguage::message('trx_wrong_provider')),
            $msg === 'already_used', $msg === 'before_checkout' => $back(LandingPageLanguage::message('trx_cannot_use')),
            $msg === 'amount_unavailable' => $back(LandingPageLanguage::message('trx_amount_unavailable')),
            str_starts_with($msg, 'amount_mismatch:') => $back(LandingPageLanguage::message('trx_amount_mismatch', ['amount' => '৳'.LandingPageLanguage::digits((string) $expectedAmount)])),
            default => (function () use ($e, $slug) {
                Log::error('[LandingPage] Unexpected payment error', SafeLogContext::exception($e));

                return redirect()->route('lp.show', $slug)->with('error', LandingPageLanguage::message('something_wrong'));
            })(),
        };
    }

    /** A stock problem in the visitor's language (English unchanged). */
    private function stockMessage(InsufficientStockException $e, LandingPage $page, string $language): string
    {
        if (! LandingPageLanguage::isBangla($language)) {
            return $e->getMessage();
        }

        return LandingPageLanguage::stockMessage($e, $page->banglaSections()['product']['name'] ?? null);
    }

    /**
     * DISC-65: what the landing page needs to offer Bangla. Bangla text is
     * left out entirely while it is turned off.
     *
     * @return array{bangla_enabled: bool, default_language: string, title_bn: string|null, sections_bn: object|null}
     */
    private function languageProps(LandingPage $page): array
    {
        return [
            'bangla_enabled' => $page->hasBangla(),
            'default_language' => $page->initialLanguage(),
            'title_bn' => $page->hasBangla() ? $page->title_bn : null,
            'sections_bn' => $page->hasBangla() ? (object) $page->banglaSections() : null,
        ];
    }

    /**
     * DISC-65: the language settings the payment and confirmation pages
     * need (no page text), or null for an order that has no landing page.
     *
     * @return array{slug: string, bangla_enabled: bool, default_language: string}|null
     */
    private function languagePropsFor(?int $landingPageId): ?array
    {
        $page = $landingPageId !== null ? LandingPage::find($landingPageId) : null;

        return $page === null ? null : [
            'slug' => $page->slug,
            'bangla_enabled' => $page->hasBangla(),
            'default_language' => $page->initialLanguage(),
        ];
    }

    public function confirmation(string $guestToken): Response|RedirectResponse
    {
        $order = Order::where('guest_token', $guestToken)->with('items')->first();

        if (! $order) {
            abort(404);
        }

        $landingPage = $order->landing_page_id !== null ? LandingPage::find($order->landing_page_id) : null;

        return Inertia::render('landing/LandingConfirmation', [
            // SEC-006: the raw model was sent here directly — guest_token
            // itself (already a separate prop below), ip_address, every
            // status-history note (some name the admin who actioned it),
            // and whatever else isn't $hidden on Order. Exactly the fields
            // LandingConfirmation.tsx renders instead.
            'order' => [
                'id' => $order->id,
                'order_number' => $order->order_number,
                'status' => $order->status->value,
                'payment_status' => $order->payment_status->value,
                'payment_method' => $order->payment_method->value,
                'subtotal' => (float) $order->subtotal,
                'shipping_cost' => (float) $order->shipping_cost,
                'discount' => (float) $order->discount,
                'total' => (float) $order->total,
                'shipping_address' => array_intersect_key(
                    (array) $order->shipping_address,
                    array_flip(['name', 'phone', 'address_line1', 'address_line2', 'city', 'state']),
                ),
                'items' => $order->items->map(fn ($item) => [
                    // DISC-65: the Bangla labels, when the landing page has Bangla on.
                    'bn' => $landingPage?->hasBangla() === true
                        ? LandingPageLanguage::orderItemLabels($landingPage, $item->product_id, (array) $item->product_snapshot)
                        : null,
                    'id' => $item->id,
                    'product_name' => $item->product_name,
                    // e.g. "Color: Red, Size: M" for a variant line.
                    'variant_label' => collect($item->product_snapshot['variant_attributes'] ?? [])
                        ->map(fn ($value, $name) => "{$name}: {$value}")->implode(', ') ?: null,
                    'combo_name' => $item->product_snapshot['combo']['name'] ?? null,
                    'price' => (float) $item->price,
                    'quantity' => $item->quantity,
                    'subtotal' => (float) $item->subtotal,
                ])->values()->all(),
            ],
            'support' => $this->supportContact($order),
            'guestToken' => $guestToken,
            'siteName' => Setting::find('site_name')?->value ?? config('app.name'),
            'siteLogo' => Setting::find('logo')?->value,
            'language' => $this->languagePropsFor($order->landing_page_id),
        ]);
    }

    /**
     * The phone and email shown on the success page: the landing page's own
     * contact fields, falling back to the site-wide contact details.
     *
     * @return array{phone: string|null, email: string|null}
     */
    private function supportContact(Order $order): array
    {
        $contact = $order->landing_page_id !== null
            ? (LandingPage::find($order->landing_page_id)?->getSections()['contact'] ?? [])
            : [];

        return [
            'phone' => filled($contact['phone'] ?? null) ? (string) $contact['phone'] : (Setting::find('contact_phone')?->value ?: null),
            'email' => filled($contact['email'] ?? null) ? (string) $contact['email'] : (Setting::find('contact_email')?->value ?: null),
        ];
    }

    public function downloadInvoice(string $guestToken): HttpResponse
    {
        $order = Order::where('guest_token', $guestToken)->with('items')->firstOrFail();

        // LP-INVOICE-STATUS-001 / DISC-38: the same rules as every other
        // invoice (OrderInvoice): none for a cancelled/refunded order; a COD
        // order's invoice says "Payment Amount" until it is paid. The
        // guest_token itself remains this route's access control, unchanged.
        return OrderInvoice::download($order);
    }

    /**
     * BIZ-016: this page showed the plain price/compare_price unconditionally
     * — placeOrder() below already charges the correct, flash-sale-aware
     * price via CartManager::resolvePrice() (line ~207), so a product on an
     * active flash sale was charged correctly but *displayed* at the
     * regular price, including in this page's own on-screen subtotal
     * preview (LandingPage.tsx's `product.price * qty`). `price` here is
     * now the same effective price placeOrder() would charge, and
     * `compare_price` is whichever of the stored compare_price or the
     * regular price is actually higher than that, so the existing
     * strike-through already works without any extra frontend field.
     */
    private function serializeProduct(mixed $product): array
    {
        // PERF-001: one batched lookup for the product and all its variants
        // (same answers as findActiveFor() per variant).
        $flashItems = FlashSaleItem::findActiveForVariants($product->id, $product->variants->pluck('id')->all());
        $flashItem = $flashItems['product'];
        $effectivePrice = (float) ($flashItem?->sale_price ?? $product->price);

        return [
            'id' => $product->id,
            'name' => $product->name,
            'description' => $product->description,
            'short_description' => $product->short_description,
            'price' => $effectivePrice,
            'compare_price' => $product->compare_price && (float) $product->compare_price > $effectivePrice
                ? $product->compare_price
                : ((float) $product->price > $effectivePrice ? $product->price : null),
            'in_flash_sale' => $flashItem !== null,
            'flash_sale_price' => $flashItem?->sale_price,
            'free_delivery' => $product->free_delivery,
            'free_delivery_min_qty' => $product->free_delivery_min_qty,
            'stock_quantity' => $product->variants->isEmpty() ? (int) $product->stock_quantity : null,
            'media' => $product->media->map(fn ($m) => [
                'id' => $m->id,
                'path' => $m->path,
                // DISC-107: a video's thumbnail, shown instead of loading the video.
                'poster' => $m->poster,
                'type' => $m->type,
                'is_primary' => $m->is_primary,
                // DISC-157: muted videos start by themselves silently.
                'is_muted' => $m->is_muted,
            ])->values(),
            'variants' => $product->variants->map(function ($v) use ($product, $flashItems) {
                $variantFlashItem = $flashItems['variants'][$v->id] ?? null;
                $regularVariantPrice = (float) ($v->price ?? $product->price);
                $effectiveVariantPrice = (float) ($variantFlashItem?->sale_price ?? $regularVariantPrice);

                return [
                    'id' => $v->id,
                    'sku' => $v->sku,
                    'price' => $effectiveVariantPrice,
                    'stock_quantity' => $v->stock_quantity,
                    'attributes' => $v->attributes,
                    'image' => $v->image,
                    'compare_price' => $v->compare_price && (float) $v->compare_price > $effectiveVariantPrice ? (float) $v->compare_price : null,
                    'in_flash_sale' => $variantFlashItem !== null,
                    'flash_sale_price' => $variantFlashItem?->sale_price,
                ];
            })->values(),
        ];
    }
}
