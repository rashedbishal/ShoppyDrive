<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use App\Enums\OrderStatus;
use App\Exceptions\ReturnQuantityExceededException;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\ReturnRequest;
use App\Services\ReturnRequestService;
use App\Support\AiAssistantConfig;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Everything the Internal AI can change. One rule runs through it: refusals
 * and questions never act, a command acts only when every word of it is
 * understood (InternalAiCommand), and anything else gets a question back.
 */
trait HandlesInternalAiActions
{
    private const PRONOUNS_FOR_CHANGE = ['it', 'this', 'that', 'eta', 'ota', 'oita', 'এটা', 'ওটা', 'এটি'];

    private const REASON = '/(?<![\p{L}])(?:because|reason(?: is)?|karon|কারণ)(?![\p{L}\p{M}])[\s:,\-]*(.*)$/u';

    private function enabled(string $action): bool
    {
        return in_array($action, AiAssistantConfig::internalActions(), true);
    }

    /**
     * The reply for a message that must not change anything, or null when it
     * may go ahead.
     *
     * @param  array<string, string>  $values
     */
    private function gate(string $text, string $action, string $switch, string $how, array $values): ?string
    {
        if ($this->detector->isNegated($text)) {
            return $this->say('action_dropped');
        }

        if ($this->detector->isQuestion($text)) {
            return $this->say($how, $values);
        }

        return $this->enabled($switch) ? null : $this->say('action_off', $values);
    }

    // ------------------------------------------------------------------ orders

    private function requestCancel(string $text): string
    {
        $values = ['url' => route('account.orders')];

        if (($reply = $this->gate($text, 'cancel_order', 'cancel_order', 'cancel_how', $values)) !== null) {
            return $reply;
        }

        $number = $this->orderNumber($text);
        $rest = $number !== null ? InternalAiText::without($text, mb_strtolower($number)) : $text;

        // "cancel" alone, or about something other than an order, is not enough.
        if (! $this->command->hasVerb($rest, 'cancel_order') || $this->command->unexplained($rest, 'cancel_order') !== []
            || ($number === null && ! InternalAiText::has($rest, ['order', 'অর্ডার']))) {
            return $this->say('cancel_unclear', $values);
        }

        if ($this->account === null) {
            return $this->needAccount();
        }

        $orders = Order::where('user_id', $this->account->id)->latest()->get();

        if ($number !== null) {
            $order = $orders->firstWhere('order_number', $number);
        } else {
            $pending = $orders->where('status', OrderStatus::PENDING);

            if ($pending->count() > 1) {
                $this->state['awaiting'] = ['intent' => 'cancel_number'];

                return $this->say('cancel_which', ['numbers' => $pending->take(5)->map(
                    fn (Order $order): string => "- {$order->order_number} (৳".$this->responses->money((float) $order->total).')',
                )->implode("\n")]);
            }

            $order = $pending->first() ?? $orders->first();
        }

        if ($order === null) {
            return $this->say($number !== null ? 'order_not_found' : 'orders_none');
        }

        return $this->confirmCancel($order);
    }

    private function confirmCancel(Order $order): string
    {
        if ($order->status !== OrderStatus::PENDING) {
            return $this->say('cancel_not_pending', ['number' => $order->order_number, 'status' => $this->responses->status($order->status->value, $this->lang)]);
        }

        $this->state['pending'] = $this->pendingAction(['type' => 'cancel', 'order' => $order->order_number]);

        return $this->say('cancel_confirm', ['number' => $order->order_number, 'total' => $this->responses->money((float) $order->total)]);
    }

    private function requestReturn(string $text): string
    {
        $reason = preg_match(self::REASON, $text, $match) === 1 ? trim($match[1]) : '';
        $command = preg_replace(self::REASON, '', $text) ?? $text;
        $values = ['url' => route('account.orders'), 'days' => (string) ReturnRequestService::ELIGIBILITY_WINDOW_DAYS];

        if (($reply = $this->gate($command, 'return_request', 'return_request', 'return_how', $values)) !== null) {
            return $reply;
        }

        if (! $this->command->hasVerb($command, 'return_request')) {
            return $this->say('return_how', $values);
        }

        if ($this->account === null) {
            return $this->needAccount();
        }

        $number = $this->orderNumber($command);
        $command = $number !== null ? InternalAiText::without($command, mb_strtolower($number)) : $command;
        $all = Order::where('user_id', $this->account->id)->with('items.product')->latest()->get();
        $orders = $number !== null ? $all->where('order_number', $number)->values()
            : $all->filter(fn (Order $order): bool => $this->returns->eligibilityError($order) === null)->values();

        if ($orders->isEmpty() || $this->returns->eligibilityError($orders->first()) !== null) {
            $shown = $orders->first() ?? ($number === null ? $all->first() : null);

            return $shown === null
                ? $this->say($number !== null ? 'order_not_found' : 'orders_none')
                : $this->say('return_not_delivered', ['number' => $shown->order_number, 'days' => ReturnRequestService::ELIGIBILITY_WINDOW_DAYS]);
        }

        // Which items the words name, over all the orders in question.
        $items = $orders->flatMap->items;
        $rest = $command;
        $inFull = [];

        foreach ($items as $item) {
            $name = $this->language->normalize($item->product_name);

            if (InternalAiText::contains($command, $name)) {
                $inFull[] = $item->id;
                $rest = InternalAiText::without($rest, $name);
            }
        }

        ['quantities' => $quantities, 'rest' => $rest] = $this->numbers->quantities($rest);
        $words = $this->command->unexplained($rest, 'return_request');
        $named = $items->filter(fn (OrderItem $item): bool => in_array($item->id, $inFull, true)
            || $this->command->against($item->product_name, $words)['named'] > 0)->values();
        $unknown = array_filter($words, fn (string $word): bool => $items->every(
            fn (OrderItem $item): bool => $this->command->against($item->product_name, [$word])['named'] === 0,
        ));

        // Never put another product in the place of one that isn't there.
        if ($unknown !== []) {
            return $this->say('return_no_item', ['words' => implode(' ', $unknown)]);
        }

        if ($named->count() > 1) {
            return $named->pluck('order_id')->unique()->count() > 1
                ? $this->say('return_which_order', ['numbers' => $orders->whereIn('id', $named->pluck('order_id'))->pluck('order_number')->implode(', ')])
                : $this->say('return_one_item', ['items' => $this->itemList($named)]);
        }

        $item = $named->first();

        if ($item === null) {
            if ($orders->count() > 1) {
                return $this->say('return_which_order', ['numbers' => $orders->pluck('order_number')->take(5)->implode(', ')]);
            }

            // "return my order" means all of it; "return an item" does not.
            $whole = $quantities === [] && (InternalAiText::has($command, ['all', 'everything', 'whole', 'সব', 'sob', 'পুরো', 'puro'])
                || (InternalAiText::has($command, ['order', 'অর্ডার']) && ! InternalAiText::has($command, ['item', 'product', 'পণ্য'])));

            if (! $whole) {
                if ($items->count() > 1) {
                    return $this->say('return_one_item', ['items' => $this->itemList($items)]);
                }

                $item = $items->first();
            }
        }

        $order = $item !== null ? $orders->firstWhere('id', $item->order_id) : $orders->first();
        $committed = ReturnRequest::committedQuantitiesByOrderItem($order);
        $remaining = fn (OrderItem $line): int => $line->quantity - ($committed[$line->id] ?? 0);

        if ($item === null) {
            $lines = $order->items->filter(fn (OrderItem $line): bool => $remaining($line) > 0)
                ->map(fn (OrderItem $line): array => $this->returnLine($line, $remaining($line)))->values()->all();

            return $lines === [] ? $this->say('return_nothing', ['number' => $order->order_number]) : $this->askReason($order->order_number, $lines, $reason);
        }

        if ($remaining($item) < 1) {
            return $this->say('return_nothing', ['number' => $order->order_number]);
        }

        if (count($quantities) > 1 || ($quantities === [] && $remaining($item) > 1) || ($quantities !== [] && ($quantities[0] < 1 || $quantities[0] > $remaining($item)))) {
            return $this->askReturnQuantity($order->order_number, $this->returnLine($item, $remaining($item)), $reason);
        }

        return $this->askReason($order->order_number, [$this->returnLine($item, $quantities[0] ?? 1)], $reason);
    }

    /** @return array{id: int, name: string, quantity: int} */
    private function returnLine(OrderItem $item, int $quantity): array
    {
        return ['id' => $item->id, 'name' => $item->product_name, 'quantity' => $quantity];
    }

    /** @param  Collection<int, OrderItem>  $items */
    private function itemList(Collection $items): string
    {
        return $items->map(fn (OrderItem $item): string => "- {$item->quantity} × {$item->product_name}")->implode("\n");
    }

    /** @param  array{id: int, name: string, quantity: int}  $line  `quantity` is what can still be returned. */
    private function askReturnQuantity(string $number, array $line, string $reason): string
    {
        $this->state['awaiting'] = ['intent' => 'return_quantity', 'order' => $number, 'line' => $line, 'reason' => $reason];

        return $this->say('return_quantity', ['name' => $line['name'], 'max' => $line['quantity']]);
    }

    /** @param  list<array{id: int, name: string, quantity: int}>  $lines */
    private function askReason(string $number, array $lines, string $reason): string
    {
        if (mb_strlen($reason) >= 3) {
            return $this->confirmReturn($number, $lines, $reason);
        }

        $this->state['awaiting'] = ['intent' => 'return_reason', 'order' => $number, 'lines' => $lines];

        return $this->say('return_reason');
    }

    /** @param  list<array{id: int, name: string, quantity: int}>  $lines */
    private function confirmReturn(string $number, array $lines, string $reason): string
    {
        $reason = mb_substr(trim($reason), 0, 500);
        $this->state['pending'] = $this->pendingAction(['type' => 'return', 'order' => $number, 'lines' => $lines, 'reason' => $reason]);

        return $this->say('return_confirm', [
            'number' => $number,
            'items' => implode("\n", array_map(fn (array $line): string => "- {$line['quantity']} × {$line['name']}", $lines)),
            'reason' => $reason,
        ]);
    }

    /**
     * Carries out a confirmed action. Everything is checked again here, and
     * the services check once more under a lock.
     *
     * @param  array<string, mixed>  $action
     */
    private function execute(array $action): string
    {
        $number = $action['order'];

        if (! $this->enabled($action['type'] === 'cancel' ? 'cancel_order' : 'return_request')) {
            return $this->say('action_off', ['url' => route('account.orders')]);
        }

        // Two requests carrying the same "yes" run it once.
        if (! Cache::add('internal-ai:confirmed:'.$action['id'], true, self::CONFIRM_SECONDS * 2)) {
            return $this->say('nothing_pending');
        }

        if ($action['type'] === 'cancel') {
            $result = $this->tools->cancelOrder($this->account, $number);

            return $this->say($result['success'] ? 'cancel_done' : 'cancel_refused', ['number' => $number]);
        }

        $order = Order::where('user_id', $this->account->id)->where('order_number', $number)->first();

        if ($order === null || $this->returns->eligibilityError($order) !== null) {
            return $this->say('return_failed', ['number' => $number]);
        }

        try {
            // Exactly the confirmed items and quantities.
            $this->returns->submit($order, $this->account, $action['reason'], array_map(
                fn (array $line): array => ['order_item_id' => $line['id'], 'quantity' => $line['quantity']],
                $action['lines'],
            ));
        } catch (ReturnQuantityExceededException) {
            return $this->say('return_failed', ['number' => $number]);
        }

        return $this->say('return_done', ['number' => $number]);
    }

    // ------------------------------------------------- which product is meant

    /** Ordinals ("the second one", or a bare "2" answering a list). */
    private function ordinal(string &$text): ?int
    {
        foreach (self::ORDINALS as $index => $pattern) {
            if (isset($this->state['products'][$index]) && preg_match($pattern, $text) === 1) {
                $text = preg_replace($pattern, ' ', $text) ?? $text;

                return $this->state['products'][$index];
            }
        }

        return null;
    }

    /**
     * What one product would make of the message: the option values it names,
     * the quantities, and the words that nothing accounts for.
     *
     * @return array{product: Product, values: list<string>, quantities: list<int>, unknown: list<string>, named: int}
     */
    private function readFor(Product $product, string $text, string $action): array
    {
        $name = $this->language->normalize($product->name);
        $full = InternalAiText::contains($text, $name);
        $rest = $full ? InternalAiText::without($text, $name) : $text;
        $values = $this->catalog->variants($product, $rest)['mentioned'];

        foreach ($values as $value) {
            $rest = InternalAiText::without($rest, $value);
        }

        $quantities = [];

        if (str_starts_with($action, 'cart_')) {
            ['quantities' => $quantities, 'rest' => $rest] = $this->numbers->quantities($rest);
        }

        $match = $this->command->against($product, $this->command->unexplained($rest, $action));

        return [
            'product' => $product, 'values' => $values, 'quantities' => $quantities, 'unknown' => $match['unknown'],
            'named' => $match['named'] + ($full ? count(InternalAiText::tokens($name)) : 0),
        ];
    }

    /**
     * The one product a command is about, or the question to ask instead.
     *
     * @param  Collection<int, Product>  $candidates
     * @return array{read: ?array<string, mixed>, reply: ?string}
     */
    private function target(string $text, string $action, Collection $candidates, ?int $forced): array
    {
        $ask = fn (string $reply): array => ['read' => null, 'reply' => $reply];
        $draft = ['intent' => 'draft', 'action' => $action, 'quantities' => $this->numbers->quantities($text)['quantities']];

        if ($forced === null) {
            $reads = $candidates->map(fn (Product $product): array => $this->readFor($product, $text, $action))
                ->filter(fn (array $read): bool => $read['named'] > 0)
                ->sortByDesc('named')->values();
            $whole = $reads->filter(fn (array $read): bool => $read['unknown'] === [])->values();

            if ($whole->isNotEmpty()) {
                $best = $whole->where('named', $whole->first()['named']);

                if ($best->count() === 1) {
                    return ['read' => $best->first(), 'reply' => null];
                }

                $list = $this->listProducts($best->pluck('product')->take(5)->values());
                $this->state['awaiting'] = ['choices' => $this->state['products']] + $draft;

                return $ask($this->say('which')."\n".$list);
            }

            if ($reads->isNotEmpty()) {
                $best = $reads->where('named', $reads->first()['named']);

                return $best->count() === 1
                    ? $ask($this->unmatched($best->first(), $draft))
                    : $ask($this->say('one_at_a_time'));
            }

            $focus = isset($this->state['focus']) ? $candidates->firstWhere('id', $this->state['focus']) : null;

            // Words naming no product leave "the one we were talking about"
            // only when they are its options, or point at it.
            if ($focus === null || ($action === 'cart_remove' && ! InternalAiText::has($text, self::PRONOUNS_FOR_CHANGE))) {
                $this->state['awaiting'] = $draft;

                return $ask($this->say('which_product'));
            }

            $forced = $focus->id;
        }

        $product = $candidates->firstWhere('id', $forced) ?? $this->catalog->visible($forced);

        if ($product === null) {
            return $ask($this->say('which_product'));
        }

        $read = $this->readFor($product, $text, $action);

        return $read['unknown'] === [] ? ['read' => $read, 'reply' => null] : $ask($this->unmatched($read, $draft));
    }

    /**
     * A word of the command that the product can't account for, usually an
     * option it doesn't come in.
     *
     * @param  array<string, mixed>  $read
     * @param  array<string, mixed>  $draft
     */
    private function unmatched(array $read, array $draft): string
    {
        $product = $read['product'];
        $values = ['name' => $product->name, 'words' => implode(' ', $read['unknown'])];

        if ($product->variants->isEmpty() || $draft['action'] !== 'cart_add') {
            return $this->say('unmatched', $values);
        }

        $this->state['focus'] = $product->id;
        $this->state['awaiting'] = ['product' => $product->id] + $draft;

        return $this->say('option_unavailable', $values)."\n".$this->optionList($product);
    }

    private function optionList(Product $product): string
    {
        return $product->variants
            ->map(fn (ProductVariant $v): string => '- '.$this->optionLabel((array) $v->attributes).($v->stock_quantity > 0 ? '' : ' ('.$this->say('out_of_stock').')'))
            ->implode("\n");
    }

    /**
     * An answer to "which one?" or "which option?". Null when the message is
     * not such an answer and should be read on its own.
     *
     * @param  array<string, mixed>  $draft
     */
    private function answerDraft(array $draft, string $text): ?string
    {
        foreach (['cart_add', 'cart_remove', 'cart_update', 'wishlist_add'] as $action) {
            if ($this->command->hasVerb($text, $action)) {
                return null;
            }
        }

        $rest = $this->language->translateColours($text);
        $forced = $this->ordinal($rest) ?? $draft['product'] ?? null;
        $action = $draft['action'];
        $candidates = isset($draft['choices']) ? $this->catalog->visibleMany($draft['choices'])
            : ($forced !== null ? $this->catalog->visibleMany([$forced]) : $this->catalog->search($rest, $this->catalog->terms($rest))->pluck('product'));

        $reads = $candidates->map(fn (Product $product): array => $this->readFor($product, $rest, $action));
        $fits = $reads->filter(fn (array $read): bool => $read['unknown'] === []
            && ($forced === $read['product']->id || $read['named'] > 0 || $read['values'] !== []));

        if ($fits->count() !== 1) {
            // A short word that isn't an option: say so again.
            $only = $forced !== null ? $reads->first() : null;

            return $only !== null && $this->detector->detect($rest) === null && count(InternalAiText::tokens($rest)) <= 3
                ? $this->unmatched($only, $draft) : null;
        }

        $read = $fits->first();
        $read['quantities'] = $read['quantities'] ?: $draft['quantities'];

        return match ($action) {
            'wishlist_add', 'wishlist_remove' => $this->changeWishlist($read['product'], $action === 'wishlist_remove'),
            'cart_add' => $this->addToCart($read, $rest),
            default => $this->changeLine($read, $action === 'cart_remove'),
        };
    }

    // -------------------------------------------------------------------- cart

    private function cartRequest(string $text): string
    {
        $action = match (true) {
            $this->command->hasVerb($text, 'cart_remove') => 'cart_remove',
            $this->command->hasVerb($text, 'cart_add') => 'cart_add',
            $this->command->hasVerb($text, 'cart_update') || preg_match('/\b(increase|decrease|reduce|clear|empty)\b/u', $text) === 1 => 'cart_update',
            default => null,
        };
        $values = ['url' => route('cart.index')];

        if ($action !== null) {
            if ($this->detector->isNegated($text)) {
                return $this->say('action_dropped');
            }

            if ($this->detector->isQuestion($text)) {
                return $this->say('cart_how', $values)."\n\n".($this->account !== null ? $this->viewCart() : '');
            }

            if (! $this->enabled($action)) {
                return $this->say('action_off', $values);
            }
        } elseif ($this->command->hasVerb($text, 'cancel_order')) {
            return $this->say('cart_how', $values);
        }

        if ($this->account === null) {
            return $this->needAccount();
        }

        if ($action === null) {
            return $this->viewCart();
        }

        $text = $this->language->translateColours($text);
        $forced = $this->ordinal($text);

        if ($action === 'cart_add') {
            $candidates = $this->catalog->search($text, $this->catalog->terms($text))->pluck('product');

            if (isset($this->state['focus']) && ($focus = $this->catalog->visible($this->state['focus'])) && ! $candidates->contains('id', $focus->id)) {
                $candidates->push($focus);
            }
        } else {
            $candidates = $this->cartLines()->pluck('product')->unique('id')->values();

            if ($candidates->isEmpty()) {
                return $this->say('cart_empty');
            }
        }

        $target = $this->target($text, $action, $candidates, $forced);

        if ($target['read'] === null) {
            return $target['reply'];
        }

        return $action === 'cart_add' ? $this->addToCart($target['read'], $text) : $this->changeLine($target['read'], $action === 'cart_remove');
    }

    private function viewCart(): string
    {
        $summary = $this->tools->viewCart($this->account)['cart_summary'];

        if ($summary['items'] === []) {
            return $this->say('cart_empty');
        }

        $lines = array_map(
            fn (array $item): string => "- {$item['quantity']} × {$item['product_name']}"
                .($item['variant'] ? ' ('.$this->optionLabel((array) $item['variant']).')' : '').' · ৳'.$this->responses->money($item['line_subtotal']),
            $summary['items'],
        );

        return implode("\n", [
            $this->say('cart_head'),
            ...$lines,
            $this->say('cart_total', ['subtotal' => $this->responses->money($summary['subtotal'])]),
            $this->say('cart_links', ['cart' => $summary['cart_url'], 'checkout' => $summary['checkout_url']]),
        ]);
    }

    /** @param  array<string, mixed>  $read */
    private function addToCart(array $read, string $text): string
    {
        $product = $read['product'];
        $this->state['focus'] = $product->id;
        $draft = ['intent' => 'draft', 'action' => 'cart_add', 'product' => $product->id, 'quantities' => $read['quantities']];
        $variant = null;

        if ($product->variants->isNotEmpty()) {
            $match = $this->catalog->variants($product, $text);

            if ($match['matches']->count() !== 1) {
                $this->state['awaiting'] = $draft;

                return $this->say('which_option', ['name' => $product->name])."\n".$this->optionList($product);
            }

            $variant = $match['matches']->first();
        }

        // No quantity means one. Anything unclear is asked, never assumed.
        if (count($read['quantities']) > 1 || ($read['quantities'] === [] && InternalAiText::has($text, ['more', 'আরো', 'আরও', 'aro']))
            || ($read['quantities'] !== [] && $read['quantities'][0] < 1)) {
            $this->state['awaiting'] = ['quantities' => []] + $draft;

            return $this->say('quantity_unclear', ['name' => $product->name]);
        }

        $quantity = $read['quantities'][0] ?? 1;

        if ($quantity > self::MAX_QUANTITY) {
            return $this->say('max_quantity', ['max' => self::MAX_QUANTITY]);
        }

        $label = $product->name.($variant !== null ? ' ('.$this->optionLabel((array) $variant->attributes).')' : '');
        $stock = (int) ($variant?->stock_quantity ?? $product->stock_quantity);
        $have = $this->quantityInCart($product->id, $variant?->id);

        if ($stock <= 0) {
            return $this->say('sold_out', ['name' => $label]);
        }

        if ($have + $quantity > $stock) {
            return $this->say('not_enough', ['name' => $label, 'stock' => $stock, 'have' => $have]);
        }

        $result = $this->tools->forProduct($product->id, $variant?->id)->addToCart($this->account, $product->name, $quantity, null);
        // Report what the cart now holds, not what was asked for.
        $added = $result['success'] ? $this->quantityInCart($product->id, $variant?->id) - $have : 0;

        if ($added < 1) {
            return $this->say('cart_no_change');
        }

        $this->cart = $result['cart'];

        return $this->say('added', ['quantity' => $added, 'name' => $label])."\n"
            .$this->say('cart_links', ['cart' => route('cart.index'), 'checkout' => route('checkout.index')]);
    }

    /** @return Collection<int, CartItem> */
    private function cartLines(): Collection
    {
        return CartItem::query()
            ->whereHas('cart', fn ($query) => $query->where('user_id', $this->account->id))
            ->with('product.variants', 'variant')
            ->get()
            ->filter(fn (CartItem $item): bool => $item->product !== null)
            ->values();
    }

    /** @param  array<string, mixed>  $read */
    private function changeLine(array $read, bool $remove): string
    {
        $product = $read['product'];
        $matching = $this->cartLines()->where('product_id', $product->id);
        $values = ['name' => $product->name, 'cart' => route('cart.index')];

        if ($read['values'] !== []) {
            $matching = $matching->filter(fn (CartItem $item): bool => array_diff($read['values'], array_map(
                fn (mixed $value): string => mb_strtolower(trim((string) $value)),
                array_values((array) $item->variant?->attributes),
            )) === []);
        }

        if ($matching->isEmpty()) {
            return $this->say('cart_not_in', $values);
        }

        if ($matching->contains(fn (CartItem $item): bool => $item->bundle_id !== null)) {
            return $this->say('cart_bundle', $values);
        }

        if ($matching->count() > 1) {
            return $this->say('cart_several', $values);
        }

        $line = $matching->first();
        $quantities = $read['quantities'];

        if (count($quantities) > 1 || (! $remove && $quantities === [])) {
            return $this->say('quantity_unclear', $values);
        }

        if ($remove && $quantities !== []) {
            if ($quantities[0] < 1 || $quantities[0] > $line->quantity) {
                return $this->say('cart_only_have', $values + ['have' => $line->quantity]);
            }

            $quantity = $line->quantity - $quantities[0];
        } else {
            $quantity = $remove ? 0 : $quantities[0];
        }

        if (! $remove && $quantity < 1) {
            return $this->say('quantity_unclear', $values);
        }

        if ($quantity > self::MAX_QUANTITY) {
            return $this->say('max_quantity', ['max' => self::MAX_QUANTITY]);
        }

        if ($quantity > 0 && $quantity > $line->quantity) {
            $stock = (int) ($line->variant?->stock_quantity ?? $product->stock_quantity);

            if ($quantity > $stock) {
                return $this->say('not_enough', ['name' => $product->name, 'stock' => $stock, 'have' => $line->quantity]);
            }
        }

        $result = $this->tools->forProduct($product->id)->setCartItemQuantity($this->account, $product->name, $quantity);

        if (! $result['success']) {
            return $this->say('cart_no_change');
        }

        $this->cart = $result['cart'];

        return $quantity === 0
            ? $this->say('cart_removed', $values)
            : $this->say('cart_updated', $values + ['quantity' => $quantity]);
    }

    // ------------------------------------------------- coupon, wishlist, bonus

    private function coupon(string $text): string
    {
        $remove = $this->command->hasVerb($text, 'coupon_remove');
        $apply = ! $remove && $this->command->hasVerb($text, 'coupon_apply');

        // Nothing to change: coupon codes are never given out here.
        if (! $remove && ! $apply) {
            return $this->offers();
        }

        if (($reply = $this->gate($text, $remove ? 'coupon_remove' : 'coupon_apply', 'coupon', 'coupon_how', ['url' => route('cart.index')])) !== null) {
            return $reply;
        }

        if ($this->account === null) {
            return $this->needAccount();
        }

        $words = $this->command->unexplained($text, $remove ? 'coupon_remove' : 'coupon_apply');

        if ($remove) {
            // A code may be named ("remove coupon SAVE10"); other words may not.
            if (array_filter($words, fn (string $word): bool => preg_match('/\d/', $word) !== 1) !== []) {
                return $this->say('coupon_how', ['url' => route('cart.index')]);
            }

            $result = $this->tools->removeCouponFromCart($this->account);
            $this->cart = $result['cart'] ?? null;

            return $this->say($result['success'] ? 'coupon_removed' : 'coupon_none');
        }

        if ($words === []) {
            $this->state['awaiting'] = ['intent' => 'coupon_code'];

            return $this->say('coupon_need');
        }

        if (count($words) > 1 || preg_match('/^[a-z0-9][a-z0-9_-]{2,29}$/', $words[0]) !== 1) {
            return $this->say('coupon_how', ['url' => route('cart.index')]);
        }

        return $this->applyCoupon($words[0]);
    }

    /**
     * The discount the coupon gives on this cart and the cart total after it, worked out with the coupon's own
     * rules (the same calls the cart and checkout use); delivery is added at checkout.
     *
     * @param  array<string, mixed>  $summary
     */
    private function couponTotals(string $code, array $summary): string
    {
        $coupon = Coupon::where('code', strtoupper(trim($code)))->first();
        $lines = array_map(fn (array $line): array => ['product_id' => null, 'variant_id' => null, 'subtotal' => (float) $line['line_subtotal']], (array) ($summary['items'] ?? []));

        if ($coupon === null || $lines === []) {
            return '';
        }

        $subtotal = (float) ($summary['subtotal'] ?? 0);
        $cart = Cart::query()->where('user_id', $this->account?->id)->first();
        $eligible = $coupon->appliesToEverything() || $cart === null
            ? $subtotal
            : (float) array_sum(array_column($coupon->eligibleLines($cart->items()->get()->map(fn ($item): array => ['product_id' => $item->product_id, 'variant_id' => $item->variant_id, 'subtotal' => (float) $item->price * $item->quantity])->all()), 'subtotal'));
        $discount = min($subtotal, (float) $coupon->discountFor($eligible));

        return ' '.$this->say('coupon_totals', ['discount' => $this->responses->money($discount), 'total' => $this->responses->money(max(0.0, $subtotal - $discount))]);
    }

    private function applyCoupon(string $code): string
    {
        $result = $this->tools->applyCouponToCart($this->account, $code);

        if ($result['success']) {
            $this->cart = $result['cart'];

            return $this->say('coupon_applied', ['code' => strtoupper($code)]).$this->couponTotals($code, $result['cart_summary'] ?? []);
        }

        $message = (string) $result['message'];

        return match (true) {
            str_contains($message, 'Minimum order') => $this->say('coupon_minimum', ['amount' => preg_replace('/[^\d,]/', '', $message)]),
            str_contains($message, 'maximum number') => $this->say('coupon_used'),
            str_contains($message, "doesn't apply") => $this->say('coupon_not_applicable'),
            str_contains($message, 'empty') => $this->say('cart_empty'),
            str_contains($message, 'Invalid') => $this->say('coupon_invalid'),
            default => $this->say('coupon_unavailable'),
        };
    }

    private function wishlist(string $text): string
    {
        $action = match (true) {
            $this->command->hasVerb($text, 'wishlist_remove') => 'wishlist_remove',
            $this->command->hasVerb($text, 'wishlist_add') => 'wishlist_add',
            default => null,
        };

        if ($action !== null && ($reply = $this->gate($text, $action, 'wishlist', 'wishlist_how', ['url' => route('account.wishlist')])) !== null) {
            return $reply;
        }

        if ($this->account === null) {
            return $this->needAccount();
        }

        if ($action === null) {
            $result = $this->tools->viewWishlist($this->account);

            return $result['found']
                ? $this->say('wishlist_head')."\n".implode("\n", array_map(
                    fn (array $item): string => "- [{$item['product_name']}]({$item['url']}) · ৳".$this->responses->money($item['price']),
                    array_values($result['items']),
                ))
                : $this->say('wishlist_empty');
        }

        $text = $this->language->translateColours($text);
        $forced = $this->ordinal($text);
        $candidates = $this->catalog->search($text, $this->catalog->terms($text))->pluck('product');

        if (isset($this->state['focus']) && ($focus = $this->catalog->visible($this->state['focus'])) && ! $candidates->contains('id', $focus->id)) {
            $candidates->push($focus);
        }

        $target = $this->target($text, $action, $candidates, $forced);

        return $target['read'] === null ? $target['reply'] : $this->changeWishlist($target['read']['product'], $action === 'wishlist_remove');
    }

    private function changeWishlist(Product $product, bool $remove): string
    {
        $tools = $this->tools->forProduct($product->id);
        $this->state['focus'] = $product->id;

        if ($remove) {
            $result = $tools->removeFromWishlist($this->account, $product->name);

            return $this->say($result['success'] ? 'wishlist_removed' : 'wishlist_not_in', ['name' => $product->name]);
        }

        $result = $tools->addToWishlist($this->account, $product->name);

        return $this->say($result['success'] ? 'wishlist_added' : 'error', ['name' => $product->name]);
    }

    private function claimBonus(string $text): string
    {
        if (($reply = $this->gate($text, 'claim_bonus', 'claim_bonus', 'bonus_how', ['url' => route('account.referral')])) !== null) {
            return $reply;
        }

        if ($this->command->unexplained($text, 'claim_bonus') !== []) {
            return $this->say('bonus_how', ['url' => route('account.referral')]);
        }

        if ($this->account === null) {
            return $this->needAccount();
        }

        return $this->say($this->tools->claimDailyLoginBonus($this->account)['success'] ? 'bonus_done' : 'bonus_not');
    }

    /**
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function pendingAction(array $action): array
    {
        return $action + ['id' => Str::random(20), 'user' => $this->account->id, 'expires' => now()->timestamp + self::CONFIRM_SECONDS];
    }
}
