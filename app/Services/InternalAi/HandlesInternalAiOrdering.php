<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use App\Http\Controllers\AddressController;
use App\Http\Middleware\EnsureCheckoutAccess;
use App\Models\Address;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\ReferralService;
use App\Services\ShippingCostCalculator;
use App\Support\BangladeshDistricts;
use App\Support\BangladeshiPhone;
use App\Support\CartManager;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The multi-step conversations: placing an order (guest or signed in), and the
 * signed-in customer's address and phone changes. One rule runs through all of
 * them:
 *
 *  - the conversation lives in this session's state, which belongs to one
 *    account (or to the guest session) and is discarded when either changes;
 *  - a change is made only after a summary, and only by a "yes" sent in the
 *    message right after that summary; any other message in between means the
 *    summary must be shown and confirmed again;
 *  - the change itself is made by the application's own controllers and
 *    validation (checkout, addresses), never by code here.
 */
trait HandlesInternalAiOrdering
{
    private const FLOW_SECONDS = 1800;

    private const NO_MORE = '/^(?:no|nope|nah|na|না|no thanks|no more|nothing else|that\'?s all|that is all|that\'?s it|ar kichu (?:lagbe )?na|ar lagbe na|ar kichu nai|আর কিছু (?:লাগবে )?না|আর লাগবে না|এটাই|ধন্যবাদ)(?:[\s,.!।]+(?:ar kichu (?:lagbe )?na|ar lagbe na|ar kichu nai|nothing else|thanks|আর কিছু (?:লাগবে )?না|আর লাগবে না))*[\s.!।]*$/u';

    private const WANT_MORE = '/^(?:yes|yeah|yep|y|sure|ha|haa|hya|ji|হ্যাঁ|হ্যা|জি)\b|^(?:aro|আরও|আরো|more|another|one more)\b|\b(?:aro|আরও|আরো)\b.*(?:product|item|jinis|ponno|nibo|nite|chai|নিব|চাই|পণ্য|প্রোডাক্ট)|\bmore products?\b/u';

    /** Words that mean the message is a reply, a greeting or a question, never a person's name. */
    private const NOT_NAME_WORDS = ['yes', 'no', 'ok', 'okay', 'hello', 'hi', 'hey', 'thanks', 'thank', 'price', 'delivery', 'order', 'orders', 'cancel', 'want', 'need', 'buy', 'product', 'products', 'what', 'why', 'how', 'when', 'where', 'cart', 'checkout', 'payment', 'address', 'phone', 'mobile', 'number', 'না', 'হ্যাঁ', 'অর্ডার', 'ঠিকানা', 'ফোন', 'দাম', 'ডেলিভারি', 'লাগবে', 'কেন', 'কত', 'koto', 'kothay', 'keno', 'lagbe', 'dorkar', 'thik'];

    /** Words that make a "name" an address instead. */
    private const ADDRESS_WORDS = ['road', 'house', 'flat', 'floor', 'sector', 'block', 'lane', 'village', 'upazila', 'thana', 'zila', 'district', 'বাড়ি', 'বাসা', 'রোড', 'সড়ক', 'গলি', 'ব্লক', 'সেক্টর', 'ফ্ল্যাট', 'গ্রাম', 'পাড়া', 'থানা', 'জেলা'];

    private const ORDER_START = '/\b(?:i|we) (?:want|need|would like|wanna|\'d like)(?: to)? (?:buy|order|purchase|get)\b|\b(?:buy|order|purchase) (?:a|an|the|some|one|two|three|\d+)\b|\bplace (?:an? |my |the )?order\b|\blet me (?:buy|order)\b|\bi\'?ll (?:take|buy)\b|\b(?:order|buy|purchase) (?:korte chai|korbo|dite chai|dibo|korte cai|korte parbo|kore dao)\b|\b(?:kinte chai|kinbo|nite chai|nibo|kinte cai)\b|অর্ডার (?:করতে চাই|করব|করবো|দিতে চাই|দিব)|কিনতে চাই|কিনব|কিনবো|নিতে চাই|নিব\b|নেব\b/u';

    private const PHONE_START = '/\b(?:change|update|edit|set|replace|modify|new)\b.{0,25}\b(?:phone|mobile|contact number)\b|\b(?:change|update|edit|replace|modify)\b.{0,12}\b(?:my|amar)\b.{0,6}\bnumber\b|\b(?:phone|mobile)(?: number)? (?:change|update|bodlao|bodlate|bodle|poriborton)\b|\b(?:amar|my) number (?:change|update|bodlao|bodle)\b|\b(?:phone|mobile|number) (?:change|bodlao|bodle) (?:koro|korte chai|korbo|kore dao)\b|(?:ফোন|মোবাইল) (?:নম্বর )?(?:পরিবর্তন|বদল|আপডেট|চেঞ্জ)|(?:নম্বর|নাম্বার) (?:পরিবর্তন|বদল|আপডেট|চেঞ্জ)/u';

    private const ADDRESS_ADD = '/\b(?:add|new|create|save)\b.{0,20}\b(?:address|thikana)\b|\bnotun (?:thikana|address)\b|\baddress (?:add|jog|joga)\b|\bthikana (?:add|jog)\b|ঠিকানা (?:যোগ|যুক্ত|অ্যাড)|নতুন ঠিকানা/u';

    private const ADDRESS_EDIT = '/\b(?:change|update|edit|modify)\b.{0,20}\b(?:address|thikana)\b|\b(?:address|thikana) (?:change|update|edit|bodl)\w*|ঠিকানা (?:পরিবর্তন|বদল|আপডেট|এডিট|চেঞ্জ)/u';

    private const ADDRESS_DEFAULT = '/\b(?:default|primary|main)\b.{0,15}\b(?:address|thikana)\b|\b(?:address|thikana)\b.{0,15}\b(?:default|primary)\b|ডিফল্ট ঠিকানা/u';

    private string $original = '';

    private bool $flowHandled = false;

    private ?Session $session = null;

    // ----------------------------------------------------------------- entry

    private function flowEntry(string $text): ?string
    {
        $flow = $this->state['flow'] ?? null;

        if (is_array($flow) && ($flow['expires'] ?? 0) < now()->timestamp) {
            unset($this->state['flow']);
            $flow = null;

            if ($this->detector->isYes($text, 'order')) {
                return $this->flowDone($this->fs('expired'));
            }
        }

        if (is_array($flow)) {
            $reply = $this->continueFlow($flow, $text);

            if ($reply === null && $this->startsFlow($text) && ! $this->detector->isQuestion($text)) {
                return $this->flowDone($this->fs('busy'), true);
            }

            return $reply === null ? null : $this->flowDone($reply, true);
        }

        if (isset($this->state['placed']) && $this->detector->isYes($text, 'order') && ($this->state['placed']['at'] ?? 0) > now()->timestamp - 900) {
            return $this->flowDone($this->fs('already_placed', ['number' => $this->state['placed']['number']]));
        }

        $start = $this->startFlow($text);

        return $start === null ? null : $this->flowDone($start, true);
    }

    private function flowDone(string $reply, bool $keep = false): string
    {
        $this->flowHandled = true;

        if (isset($this->state['flow'])) {
            $this->state['flow']['last'] = $reply;
        }

        return $reply;
    }

    private function startsFlow(string $text): bool
    {
        foreach ([self::ORDER_START, self::PHONE_START, self::ADDRESS_ADD, self::ADDRESS_EDIT, self::ADDRESS_DEFAULT] as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /** The reminder added after an answer to a question asked in the middle of a conversation. */
    private function flowReminder(): string
    {
        $flow = $this->state['flow'] ?? null;

        if (! is_array($flow) || $this->flowHandled || ! isset($flow['last'])) {
            return '';
        }

        // The summary is shown again for reference only: a "yes" straight after an answer to a question is not a
        // confirmation (confirm_turn is not moved), so the next "yes" gets the summary once more and only that one counts.

        return "\n\n".$this->fs('resume')."\n".$flow['last'];
    }

    private function startFlow(string $text): ?string
    {
        $isOrder = preg_match(self::ORDER_START, $text) === 1;
        $isPhone = preg_match(self::PHONE_START, $text) === 1;
        $isAddress = ! $isPhone && ! $isOrder && preg_match(self::ADDRESS_ADD, $text.' ') + preg_match(self::ADDRESS_EDIT, $text) + preg_match(self::ADDRESS_DEFAULT, $text) > 0;

        if (! $isOrder && ! $isPhone && ! $isAddress) {
            return null;
        }

        $mode = $this->understanding->analyse($text)['mode'];

        if (! in_array($mode, ['command', 'statement'], true) || $this->detector->isNegated($text) || $this->detector->isQuestion($text)) {
            return null;
        }

        if ($isOrder) {
            return $this->enabled('place_order') ? $this->startOrder($text) : null;
        }

        // A change that is switched off says so, instead of falling through to showing the account.
        if ($isPhone) {
            return $this->enabled('phone_update') ? $this->startPhone($text) : $this->say('action_off', ['url' => route('account.profile')]);
        }

        if (! $this->enabled('address')) {
            return $this->say('action_off', ['url' => route('account.addresses')]);
        }

        return $this->startAddress($text);
    }

    /**
     * Ends the conversation in progress and forgets everything it had collected (products, name, phone,
     * address, coupon, the saved-address choice): nothing was placed or saved, and a new one starts clean.
     *
     * @param  array<string, mixed>  $flow
     */
    private function leaveFlow(array $flow): string
    {
        unset($this->state['flow'], $this->state['pending'], $this->state['awaiting']);

        return $this->fs(($flow['type'] ?? null) === 'order' ? 'order_cancelled' : 'cancelled');
    }

    private function continueFlow(array $flow, string $text): ?string
    {
        // Leaving comes first, whatever is being asked: the message is never read as a name, a phone or an address.
        if (InternalAiFlowExit::wants($text, $flow['step'] !== 'more')) {
            return $this->leaveFlow($flow);
        }

        return match ($flow['type']) {
            'order' => $this->orderStep($flow, $text),
            default => $this->accountStep($flow, $text),
        };
    }

    // ------------------------------------------------------- order: choosing

    private function startOrder(string $text): ?string
    {
        if ($this->account === null && ! EnsureCheckoutAccess::guestCheckoutEnabled()) {
            return $this->fs('login_needed', ['url' => route('login')]);
        }

        if ($this->visitor !== null && $this->account === null) {
            return $this->needAccount();
        }

        $this->state['flow'] = [
            'type' => 'order', 'step' => 'product', 'items' => [], 'current' => null, 'choices' => [], 'info' => [], 'address_id' => null,
            'coupon' => null, 'token' => (string) Str::uuid(), 'expires' => now()->timestamp + self::FLOW_SECONDS, 'confirm_turn' => null,
        ];
        unset($this->state['placed']);

        return $this->pickProductFrom($text) ?? $this->fs('which_product');
    }

    /** Looks for a product in the customer's words. Null when none is named (the caller asks which). */
    private function pickProductFrom(string $text): ?string
    {
        $understood = $this->understanding->analyse($text)['text'];
        $terms = array_values(array_diff($this->catalog->terms($understood), self::CONVERSATIONAL, ['order', 'purchase', 'get', 'take', 'another', 'product', 'products', 'item', 'items']));
        $focus = isset($this->state['focus']) && preg_match(self::PRONOUN, $text) === 1 ? $this->catalog->visible((int) $this->state['focus']) : null;

        if ($terms === [] && $focus === null) {
            return null;
        }

        if ($focus !== null && $terms === []) {
            return $this->selectProduct($focus, $text);
        }

        $hits = $this->catalog->search($understood, $terms);

        if ($hits->isEmpty()) {
            return $this->fs('not_found', ['words' => implode(' ', $terms)]).' '.($this->state['flow']['items'] === [] ? '' : $this->fs('more'));
        }

        $best = $hits->first();

        if ($best['exact'] || $hits->where('matched', $best['matched'])->count() === 1) {
            return $this->selectProduct($best['product'], $text);
        }

        $choices = $hits->where('matched', $best['matched'])->pluck('product')->take(5)->values();
        $this->state['flow']['step'] = 'choose_product';
        $this->state['flow']['choices'] = $choices->pluck('id')->all();
        $this->state['flow']['text'] = $text;

        return $this->fs('choose_head')."\n".$choices->values()->map(fn (Product $p, int $i): string => ($i + 1).'. '.$p->name.' · ৳'.$this->responses->money($this->catalog->price($p)))->implode("\n");
    }

    private function selectProduct(Product $product, string $text): string
    {
        $this->state['flow']['current'] = ['product' => $product->id, 'variant' => null, 'qty' => $this->quantityIn($text)];
        $this->state['focus'] = $product->id;

        return $this->advanceItem($text);
    }

    private function quantityIn(string $text): ?int
    {
        $quantities = $this->numbers->quantities($text)['quantities'];

        return count($quantities) === 1 && $quantities[0] >= 1 ? (int) $quantities[0] : null;
    }

    /** Completes the item being chosen: option, then quantity, then adds it. */
    private function advanceItem(string $text): string
    {
        $current = $this->state['flow']['current'];
        $product = $this->catalog->visible((int) $current['product']);

        if ($product === null) {
            $this->state['flow']['current'] = null;
            $this->state['flow']['step'] = 'product';

            return $this->fs('unavailable');
        }

        if ($product->variants->isNotEmpty() && $current['variant'] === null) {
            $matches = $this->catalog->variants($product, $this->language->translateColours($text));

            if ($matches['mentioned'] !== [] && $matches['matches']->count() === 1) {
                $current['variant'] = $matches['matches']->first()->id;
                $this->state['flow']['current'] = $current;
            } else {
                $this->state['flow']['step'] = 'option';

                return $this->fs('choose_option', ['name' => $product->name])."\n".$product->variants->values()
                    ->map(fn (ProductVariant $v, int $i): string => ($i + 1).'. '.$this->optionLabel((array) $v->attributes).' · ৳'.$this->responses->money((float) ($v->price ?? $product->price)).($v->stock_quantity > 0 ? '' : ' ('.$this->say('out_of_stock').')'))->implode("\n");
            }
        }

        $variant = $current['variant'] !== null ? $product->variants->firstWhere('id', $current['variant']) : null;
        $stock = (int) ($variant?->stock_quantity ?? $product->available_stock);
        $label = $product->name.($variant !== null ? ' ('.$this->optionLabel((array) $variant->attributes).')' : '');

        if ($stock <= 0) {
            $this->state['flow']['current'] = null;
            $this->state['flow']['step'] = $this->state['flow']['items'] === [] ? 'product' : 'more';

            return $this->fs('sold_out', ['name' => $label]);
        }

        if ($current['qty'] === null) {
            $this->state['flow']['step'] = 'quantity';

            return $this->fs('ask_qty', ['name' => $label, 'stock' => (string) $stock]);
        }

        $have = $this->itemQuantity($product->id, $variant?->id);

        if ($current['qty'] > self::MAX_QUANTITY || $stock < $current['qty'] + $have) {
            $this->state['flow']['current']['qty'] = null;
            $this->state['flow']['step'] = 'quantity';

            return $this->fs('not_enough', ['name' => $label, 'stock' => (string) min($stock - $have, self::MAX_QUANTITY)]);
        }

        $this->addItem($product->id, $variant?->id, (int) $current['qty']);
        $this->state['flow']['current'] = null;
        $this->state['flow']['step'] = 'more';
        $unit = app(CartManager::class)->resolvePrice($product->id, $variant?->id);

        return $this->fs('added', ['qty' => (string) $current['qty'], 'name' => $label, 'unit' => $this->responses->money($unit)])."\n".$this->fs('more');
    }

    private function itemQuantity(int $productId, ?int $variantId): int
    {
        foreach ($this->state['flow']['items'] as $item) {
            if ($item['product'] === $productId && $item['variant'] === $variantId) {
                return (int) $item['qty'];
            }
        }

        return 0;
    }

    private function addItem(int $productId, ?int $variantId, int $quantity): void
    {
        foreach ($this->state['flow']['items'] as $index => $item) {
            if ($item['product'] === $productId && $item['variant'] === $variantId) {
                $this->state['flow']['items'][$index]['qty'] += $quantity;

                return;
            }
        }

        $this->state['flow']['items'][] = ['product' => $productId, 'variant' => $variantId, 'qty' => $quantity];
    }

    // -------------------------------------------------------- order: stepping

    private function orderStep(array $flow, string $text): ?string
    {
        $step = $flow['step'];
        $isQuestion = $this->detector->isQuestion($text) || $this->detector->isPrivacyProbe($text);

        if ($step === 'confirm') {
            return $this->confirmStep($flow, $text);
        }

        if ($step === 'more') {
            // "ar lagbe na", "dorkar nai", "no thanks": nothing more is needed, so the order goes on.
            if (preg_match(self::NO_MORE, $text) === 1 || ($this->detector->isNo($text) && ! $isQuestion) || InternalAiFlowExit::wants($text)) {
                return $this->collectInfo();
            }

            if ($isQuestion) {
                return null;
            }

            // "aro ekta mug nibo": yes, and the product too.
            if ($this->detector->isYes($text, 'order')) {
                $this->state['flow']['step'] = 'product';

                return $this->fs('which_product');
            }

            if (preg_match(self::WANT_MORE, $text) === 1) {
                $this->state['flow']['step'] = 'product';

                return $this->pickProductFrom($text) ?? $this->fs('which_product');
            }

            return $this->pickProductFrom($text) ?? null;
        }

        if ($isQuestion && ! in_array($step, ['choose_product', 'option', 'quantity'], true)) {
            return null;
        }

        return match ($step) {
            'product' => $this->pickProductFrom($text) ?? ($isQuestion ? null : $this->fs('which_product')),
            'choose_product' => $this->chooseProduct($flow, $text),
            'option' => $this->chooseOption($flow, $text),
            'quantity' => $this->answerQuantity($text),
            'saved_address' => $this->chooseSavedAddress($text),
            'name', 'phone', 'address', 'district', 'thana' => $this->answerInfo($step, $text),
            default => null,
        };
    }

    private function chooseProduct(array $flow, string $text): ?string
    {
        $choices = $this->catalog->visibleMany($flow['choices'])->values();
        $index = preg_match('/^\s*(\d)\s*$/', $text, $m) === 1 ? (int) $m[1] - 1 : null;
        $picked = $index !== null ? $choices->get($index) : null;

        if ($picked === null) {
            $hits = $this->catalog->search($text, $this->catalog->terms($text))->filter(fn (array $hit): bool => $choices->contains('id', $hit['product']->id));
            $picked = $hits->count() === 1 ? $hits->first()['product'] : null;
        }

        if ($picked === null) {
            return $this->detector->isQuestion($text) ? null : $this->fs('choose_head')."\n".$choices->map(fn (Product $p, int $i): string => ($i + 1).'. '.$p->name)->implode("\n");
        }

        return $this->selectProduct($picked, ($flow['text'] ?? '').' '.$text);
    }

    private function chooseOption(array $flow, string $text): ?string
    {
        $product = $this->catalog->visible((int) $flow['current']['product']);

        if ($product === null) {
            return $this->advanceItem($text);
        }

        $index = preg_match('/^\s*(\d)\s*$/', $text, $m) === 1 ? (int) $m[1] - 1 : null;
        $variant = $index !== null ? $product->variants->values()->get($index) : null;

        if ($variant === null) {
            $match = $this->catalog->variants($product, $this->language->translateColours($text));
            $variant = $match['mentioned'] !== [] && $match['matches']->count() === 1 ? $match['matches']->first() : null;
        }

        if ($variant === null) {
            return $this->detector->isQuestion($text) ? null : $this->advanceItem('');
        }

        $this->state['flow']['current']['variant'] = $variant->id;
        $quantity = $this->quantityIn(preg_match('/^\s*\d\s*$/', $text) === 1 ? '' : $text);
        $quantity !== null && $this->state['flow']['current']['qty'] ??= $quantity;

        return $this->advanceItem($text);
    }

    private function answerQuantity(string $text): ?string
    {
        $quantity = $this->quantityIn($text);

        if ($quantity === null) {
            return $this->detector->isQuestion($text) ? null : $this->fs('qty_bad', ['max' => (string) self::MAX_QUANTITY]);
        }

        $this->state['flow']['current']['qty'] = $quantity;

        return $this->advanceItem($text);
    }

    // ------------------------------------------------------ order: customer

    /** Asks for the next detail that is still missing, one at a time; shows the summary when none is. */
    private function collectInfo(): string
    {
        $info = $this->state['flow']['info'];

        if ($this->account !== null) {
            $info['name'] ??= (string) $this->account->name;
            $info['email'] = (string) $this->account->email;

            if (! isset($info['phone']) && BangladeshiPhone::isValid(BangladeshiPhone::normalize((string) $this->account->phone))) {
                $info['phone'] = BangladeshiPhone::normalize((string) $this->account->phone);
            }

            $this->state['flow']['info'] = $info;

            if ($this->state['flow']['address_id'] === null && ! isset($info['address_line1'])) {
                $addresses = $this->account->addresses()->orderByDesc('is_default')->orderBy('created_at')->limit(5)->get();

                if ($addresses->isNotEmpty() && ! ($this->state['flow']['new_address'] ?? false)) {
                    $this->state['flow']['step'] = 'saved_address';
                    $this->state['flow']['saved'] = $addresses->pluck('id')->all();

                    return $this->fs('saved_head')."\n".$addresses->values()->map(fn (Address $a, int $i): string => ($i + 1).'. '.($a->label ? $a->label.' — ' : '').$a->address_line1.', '.$a->city.', '.$a->state.($a->is_default ? ' ('.$this->fs('default').')' : ''))->implode("\n");
                }
            }
        }

        foreach (['name' => 'name', 'phone' => 'phone', 'address_line1' => 'address', 'state' => 'district', 'city' => 'thana'] as $field => $step) {
            if (! isset($info[$field]) && ! ($this->state['flow']['address_id'] !== null && in_array($field, ['address_line1', 'state', 'city'], true))) {
                $this->state['flow']['step'] = $step;

                return $this->fs('ask_'.$step);
            }
        }

        return $this->summary();
    }

    private function chooseSavedAddress(string $text): ?string
    {
        if (preg_match('/^(?:new|notun|another|add|নতুন|নতুন ঠিকানা)\b/u', $text) === 1) {
            $this->state['flow']['new_address'] = true;
            $this->state['flow']['address_id'] = null;

            return $this->collectInfo();
        }

        $saved = $this->state['flow']['saved'] ?? [];
        $index = preg_match('/^\s*(\d)\s*$/', $text, $m) === 1 ? (int) $m[1] - 1 : null;
        $id = $index !== null ? ($saved[$index] ?? null) : null;
        $address = $id !== null ? $this->account->addresses()->whereKey($id)->first() : null;

        if ($address === null) {
            return $this->detector->isQuestion($text) ? null : $this->fs('saved_pick');
        }

        $this->state['flow']['address_id'] = $address->id;
        $this->state['flow']['info'] = array_merge($this->state['flow']['info'], [
            'name' => $address->name ?: $this->account->name,
            'phone' => BangladeshiPhone::isValid(BangladeshiPhone::normalize((string) $address->phone)) ? BangladeshiPhone::normalize((string) $address->phone) : ($this->state['flow']['info']['phone'] ?? null),
            'address_line1' => $address->address_line1, 'address_line2' => $address->address_line2, 'city' => $address->city, 'state' => $address->state,
        ]);

        if ($this->state['flow']['info']['phone'] === null) {
            unset($this->state['flow']['info']['phone']);
        }

        return $this->collectInfo();
    }

    private function answerInfo(string $step, string $text): ?string
    {
        $reply = $this->storeInfo($step, $text);

        if ($reply !== null) {
            return $reply;
        }

        return $this->state['flow']['return'] ?? false ? $this->summary() : $this->collectInfo();
    }

    /** Stores one detail from the customer's message. Returns an error question, or null once stored. */
    private function storeInfo(string $step, string $text): ?string
    {
        $original = trim(preg_replace('/\s+/u', ' ', strip_tags($this->original)) ?? '');

        switch ($step) {
            case 'name':
                $name = $this->cleanName($original);

                if ($name === null) {
                    return $this->fs('bad_name');
                }

                $this->state['flow']['info']['name'] = $name;

                return null;
            case 'phone':
                $phone = $this->phoneIn($original, true);

                if ($phone === null) {
                    return $this->fs('bad_phone');
                }

                $this->state['flow']['info']['phone'] = $phone;

                return null;
            case 'address':
                if (! $this->looksLikeAddress($original)) {
                    return $this->fs('bad_address');
                }

                $this->state['flow']['info']['address_line1'] = $original;
                $this->state['flow']['address_id'] = null;

                return null;
            case 'district':
                $district = $this->districtIn($text);

                if ($district === null) {
                    return $this->fs('bad_district');
                }

                $this->state['flow']['info']['state'] = $district;

                return null;
            case 'thana':
                $thana = trim($original, " .,\t");

                if (mb_strlen($thana) < 2 || mb_strlen($thana) > 60 || preg_match('/[<>]/u', $thana) === 1) {
                    return $this->fs('ask_thana');
                }

                $this->state['flow']['info']['city'] = $thana;

                return null;
        }

        return null;
    }

    private function cleanName(string $original): ?string
    {
        $name = trim((string) preg_replace('/^(?:my name is|i am|i\'m|this is|name\s*[:\-]|amar (?:naam|nam)(?: hocche| holo| hoilo)?|আমার নাম(?: হলো| হচ্ছে)?|naam|nam)\s*/iu', '', $original), " .,!\t");

        if (mb_strlen($name) < 2 || mb_strlen($name) > 100 || preg_match('/[\d@<>]|https?:/u', $name) === 1 || count(preg_split('/\s+/u', $name) ?: []) > 5) {
            return null;
        }

        // Letters, spaces, dots, hyphens and apostrophes only ("Md. Rahim", "O'Neil", "Anne-Marie", "রহিম উদ্দিন").
        if (preg_match('/^\p{L}[\p{L}\p{M} .\'’\-]*$/u', $name) !== 1) {
            return null;
        }

        // A question, a greeting, a reply or part of an address is not a name.
        $words = preg_split('/[\s.\-]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (array_intersect($words, self::NOT_NAME_WORDS) !== [] || array_intersect($words, self::ADDRESS_WORDS) !== []) {
            return null;
        }

        return $name;
    }

    /** A delivery address: some letters and enough detail, not a phone number, a reply or a request. */
    private function looksLikeAddress(string $original): bool
    {
        if (mb_strlen($original) < 5 || mb_strlen($original) > 200 || preg_match('/[<>]/u', $original) === 1 || preg_match('/\p{L}/u', $original) !== 1) {
            return false;
        }

        $words = preg_split('/[\s,.\-]+/u', mb_strtolower($original), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // "yes", "ok", "hello": a reply to something else, not a place.
        if (count($words) <= 2 && array_intersect($words, self::NOT_NAME_WORDS) !== []) {
            return false;
        }

        // A question or a request is not an address ("what is the delivery charge?").
        if (str_contains($original, '?')) {
            return false;
        }

        // A phone number sent where the address was asked for.
        $withoutPhone = $this->phoneIn($original) !== null ? preg_replace('/(?<![\d+])(?:\+|00)?(?:88)?0?1[3-9](?:[ \-.]?[\d০-৯]){8}(?!\d)/u', ' ', $original) : null;

        return $withoutPhone === null || count(preg_split('/\s+/u', trim((string) preg_replace('/[\d০-৯,.\-]+/u', ' ', $withoutPhone)), -1, PREG_SPLIT_NO_EMPTY) ?: []) >= 3;
    }

    /**
     * A valid Bangladeshi mobile number in the message, or null. As the answer to "what is your number?"
     * ($answer) the rest of the message must be a few filler words, not an address or a sentence.
     */
    private function phoneIn(string $original, bool $answer = false): ?string
    {
        $digits = str_replace(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], $original);

        if (preg_match('/(?<![\d+])(?:\+|00)?(?:88)?0?1[3-9](?:[ \-.]?\d){8}(?!\d)/', $digits, $match) !== 1) {
            return null;
        }

        $phone = BangladeshiPhone::normalize(trim($match[0]));

        if (! BangladeshiPhone::isValid($phone)) {
            return null;
        }

        // "my number is 017…" is fine; a whole address with a number in it is not a phone answer.
        if (! $answer) {
            return $phone;
        }

        $rest = str_replace($match[0], ' ', $digits);
        $restWords = preg_split('/[^\p{L}\p{M}]+/u', mb_strtolower($rest), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (preg_match('/\d/', $rest) === 1 || count($restWords) > 6 || array_intersect($restWords, self::ADDRESS_WORDS) !== []) {
            return null;
        }

        return $phone;
    }

    private function districtIn(string $text): ?string
    {
        $found = $this->understanding->entities($text)['district'] ?? null;

        if ($found !== null && in_array($found, BangladeshDistricts::ALL, true)) {
            return $found;
        }

        foreach (BangladeshDistricts::ALL as $name) {
            if (InternalAiText::contains($text, mb_strtolower($name))) {
                return $name;
            }
        }

        return null;
    }

    // ---------------------------------------------------- order: the summary

    /**
     * Re-reads every item from the database: a product that is no longer for
     * sale, or no longer in stock, is dropped from the order with a notice.
     *
     * @return array{lines: list<array<string, mixed>>, subtotal: float, notes: list<string>}
     */
    private function currentLines(): array
    {
        $lines = [];
        $notes = [];
        $items = [];
        $prices = app(CartManager::class);

        foreach ($this->state['flow']['items'] as $item) {
            $product = $this->catalog->visible((int) $item['product']);
            $variant = $product !== null && $item['variant'] !== null ? $product->variants->firstWhere('id', $item['variant']) : null;
            $label = ($product?->name ?? '?').($variant !== null ? ' ('.$this->optionLabel((array) $variant->attributes).')' : '');
            $stock = $product === null ? 0 : (int) ($variant?->stock_quantity ?? $product->available_stock);

            if ($product === null || ($item['variant'] !== null && $variant === null) || $stock < 1) {
                $notes[] = $this->fs('dropped', ['name' => $label]);

                continue;
            }

            $quantity = min((int) $item['qty'], $stock);
            $quantity < (int) $item['qty'] && $notes[] = $this->fs('reduced', ['name' => $label, 'qty' => (string) $quantity]);
            $unit = $prices->resolvePrice($product->id, $variant?->id);
            $items[] = ['product' => $product->id, 'variant' => $variant?->id, 'qty' => $quantity];
            $lines[] = ['product' => $product, 'variant' => $variant, 'label' => $label, 'qty' => $quantity, 'unit' => $unit, 'total' => $unit * $quantity];
        }

        $this->state['flow']['items'] = $items;

        return ['lines' => $lines, 'subtotal' => (float) array_sum(array_column($lines, 'total')), 'notes' => $notes];
    }

    private function summary(string $intro = ''): string
    {
        $flow = $this->state['flow'];
        $current = $this->currentLines();

        if ($current['lines'] === []) {
            unset($this->state['flow']);

            return implode("\n", [...$current['notes'], $this->fs('empty')]);
        }

        $info = $flow['info'];
        $subtotal = $current['subtotal'];
        $address = ['state' => $info['state'] ?? null, 'city' => $info['city'] ?? null];
        $shipping = app(ShippingCostCalculator::class)->forItemsWithoutBundles($address, array_map(fn (array $line): array => [
            'free_delivery' => (bool) $line['product']->free_delivery, 'free_delivery_min_qty' => $line['product']->free_delivery_min_qty, 'quantity' => $line['qty'],
        ], $current['lines']), $subtotal);
        $discount = 0.0;
        $couponNote = null;

        if (($flow['coupon'] ?? null) !== null) {
            [$discount, $couponNote] = $this->previewCoupon((string) $flow['coupon'], $current['lines'], $subtotal, (string) ($info['phone'] ?? ''));

            if ($discount <= 0) {
                $this->state['flow']['coupon'] = null;
            }
        }

        $discountLabel = 'discount';

        // The checkout gives a signed-in customer the referral welcome discount when no coupon applies; show the same figure.
        if ($discount <= 0 && $this->account !== null) {
            $referrals = app(ReferralService::class);

            if ($referrals->isEligibleForDiscount($this->account, (string) ($info['phone'] ?? ''), $info)) {
                $discount = min($subtotal, $referrals->calculateReferralDiscount($this->account, $subtotal));
                $discountLabel = 'referral';
            }
        }

        $total = max(0.0, $subtotal - $discount) + $shipping;
        $this->state['flow']['step'] = 'confirm';
        $this->state['flow']['confirm_turn'] = $this->state['turn'];
        $this->state['flow']['return'] = true;
        $this->state['flow']['shown'] = ['subtotal' => $subtotal, 'total' => $total];
        $money = fn (float $amount): string => '৳'.$this->responses->money($amount);

        $lines = [...$current['notes'], $intro !== '' ? $intro : $this->fs('summary_head')];

        foreach ($current['lines'] as $line) {
            $lines[] = '- '.$line['qty'].' × '.$line['label'].' · '.$money($line['unit']).' = '.$money($line['total']);
        }

        $lines[] = $this->fs('subtotal').': '.$money($subtotal);

        if ($discount > 0) {
            $lines[] = $this->fs($discountLabel).': -'.$money($discount);
        } elseif ($couponNote !== null) {
            $lines[] = $couponNote;
        }

        $lines[] = $this->fs('delivery').': '.($shipping > 0 ? $money($shipping) : $this->fs('free'));
        $lines[] = '**'.$this->fs('total').': '.$money($total).'**';
        $lines[] = $this->fs('name').': '.$info['name'];
        $lines[] = $this->fs('phone').': '.$info['phone'];
        $lines[] = $this->fs('address').': '.$info['address_line1'].', '.($info['city'] ?? '').', '.($info['state'] ?? '');
        $lines[] = $this->fs('payment').': '.$this->fs('cod');
        $lines[] = $this->fs('confirm_ask');

        return implode("\n", $lines);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array{0: float, 1: ?string}
     */
    private function previewCoupon(string $code, array $lines, float $subtotal, string $phone): array
    {
        $coupon = Coupon::where('code', strtoupper(trim($code)))->first();

        if ($coupon === null) {
            return [0.0, $this->fs('coupon_bad')];
        }

        $eligible = $coupon->eligibleLines(array_map(fn (array $line): array => [
            'product_id' => $line['product']->id, 'variant_id' => $line['variant']?->id, 'subtotal' => (float) $line['total'],
        ], $lines));

        if ($eligible === []) {
            return [0.0, $this->fs('coupon_bad')];
        }

        $eligibleSubtotal = $coupon->appliesToEverything() ? $subtotal : (float) array_sum(array_column($eligible, 'subtotal'));

        if ($coupon->eligibilityError($eligibleSubtotal, $this->account?->id, $phone) !== null) {
            return [0.0, $this->fs('coupon_bad')];
        }

        return [(float) $coupon->discountFor($eligibleSubtotal), null];
    }

    // ----------------------------------------------------- order: confirming

    private function confirmStep(array $flow, string $text): ?string
    {
        $isYes = $this->detector->isYes($text, 'order');

        if ($isYes) {
            // Only the message right after the summary can place the order.
            if (($flow['confirm_turn'] ?? null) !== $this->state['turn'] - 1) {
                return $this->summary($this->fs('confirm_again'));
            }

            return $this->placeOrder();
        }

        if ($this->detector->isQuestion($text) || $this->detector->isPrivacyProbe($text)) {
            return null;
        }

        if (preg_match('/\b(?:coupon|promo(?: ?code)?|voucher)\b\s*(?:code\s*)?[:#-]?\s*([a-z0-9_-]{3,30})\b|কুপন\s*([a-z0-9_-]{3,30})/iu', $this->original, $m) === 1) {
            $this->state['flow']['coupon'] = $m[1] !== '' ? $m[1] : ($m[2] ?? null);

            return $this->summary();
        }

        $change = $this->changeRequest($text);

        if ($change !== null) {
            return $change;
        }

        if ($this->detector->isNo($text) || preg_match(self::NO_MORE, $text) === 1) {
            return $this->fs('not_placed');
        }

        // A new phone number or a short answer is not guessed at: the customer is asked what to change.
        return $this->fs('confirm_unclear');
    }

    private function changeRequest(string $text): ?string
    {
        $fields = [
            'phone' => '/\b(?:phone|mobile|number)\b|ফোন|মোবাইল|নম্বর/u', 'name' => '/\b(?:name|naam|nam)\b|নাম/u', 'address' => '/\b(?:address|thikana)\b|ঠিকানা/u',
            'district' => '/\b(?:district|jela|zila)\b|জেলা/u', 'thana' => '/\b(?:thana|upazila|upozila)\b|থানা|উপজেলা/u',
        ];

        if (preg_match('/\b(?:change|edit|update|wrong|correct|fix|different|bodlao|bodle|vul|bhul|sothik)\b|পরিবর্তন|বদল|ভুল|ঠিক করুন|সঠিক/u', $text) !== 1 && preg_match('/\bmake it (\d+)\b|\bquantity\b|পরিমাণ/u', $text) !== 1) {
            return null;
        }

        if (preg_match('/\bquantity\b|\bmake it (\d+)\b|পরিমাণ|\bqty\b/u', $text) === 1) {
            $quantity = $this->quantityIn($text);
            $lines = $this->state['flow']['items'];

            if (count($lines) === 1 && $quantity !== null) {
                $product = $this->catalog->visible((int) $lines[0]['product']);
                $variant = $product !== null && $lines[0]['variant'] !== null ? $product->variants->firstWhere('id', $lines[0]['variant']) : null;
                $stock = $product === null ? 0 : (int) ($variant?->stock_quantity ?? $product->available_stock);

                if ($quantity > $stock || $quantity > self::MAX_QUANTITY) {
                    return $this->fs('not_enough', ['name' => (string) $product?->name, 'stock' => (string) min($stock, self::MAX_QUANTITY)]);
                }

                $this->state['flow']['items'][0]['qty'] = $quantity;

                return $this->summary();
            }

            return $this->fs('qty_which');
        }

        foreach ($fields as $step => $pattern) {
            if (preg_match($pattern, $text) !== 1) {
                continue;
            }

            // "change phone to 01712345678" carries the new value.
            if ($step === 'phone' && ($phone = $this->phoneIn($this->original)) !== null) {
                $this->state['flow']['info']['phone'] = $phone;

                return $this->summary();
            }

            if ($step === 'address') {
                unset($this->state['flow']['info']['address_line1'], $this->state['flow']['info']['state'], $this->state['flow']['info']['city']);
                $this->state['flow']['address_id'] = null;
                $this->state['flow']['new_address'] = true;
                $this->state['flow']['return'] = false;
                $this->state['flow']['step'] = 'address';

                return $this->fs('ask_address');
            }

            $this->state['flow']['step'] = $step;
            $this->state['flow']['return'] = true;

            return $this->fs('ask_'.$step);
        }

        return null;
    }

    private function placeOrder(): string
    {
        $flow = $this->state['flow'];
        $key = 'ai-order:'.($this->account?->id ?? request()->ip());

        if (RateLimiter::tooManyAttempts($key, 5)) {
            return $this->fs('too_many');
        }

        RateLimiter::hit($key, 600);

        $current = $this->currentLines();

        if ($current['lines'] === [] || $this->state['flow']['items'] === []) {
            return $this->summary();
        }

        // What changed since the summary was shown is shown again; nothing is placed on a figure the customer has not seen.
        $before = $flow['shown'];

        if (abs($current['subtotal'] - $before['subtotal']) > 0.001 || $current['notes'] !== []) {
            return $this->summary($this->fs('changed'));
        }

        $info = $flow['info'];
        $payload = [
            'name' => $info['name'], 'email' => $this->account?->email, 'phone' => $info['phone'],
            'address_line1' => $info['address_line1'], 'address_line2' => $info['address_line2'] ?? null, 'city' => $info['city'], 'state' => $info['state'],
            'country' => 'Bangladesh', 'payment_method' => 'cod', 'order_token' => $flow['token'], 'save_address' => false,
            'coupon_code' => $flow['coupon'] ?? null,
            'items' => array_map(fn (array $line): array => [
                'product_id' => $line['product']->id, 'variant_id' => $line['variant']?->id, 'quantity' => $line['qty'], 'price' => $line['unit'], 'product_name' => $line['product']->name,
            ], $current['lines']),
        ];

        if ($this->account !== null && ($flow['address_id'] ?? null) !== null && $this->account->addresses()->whereKey($flow['address_id'])->exists()) {
            $payload['address_id'] = $flow['address_id'];
        }

        if (count($payload['items']) === 1) {
            $payload['buy_now'] = true;
        }

        $result = app(InternalAiCheckoutBridge::class)->place($payload, $this->account, $this->session);

        if ($result['order'] instanceof Order) {
            $order = $result['order'];
            unset($this->state['flow']);
            $this->state['placed'] = ['number' => $order->order_number, 'at' => now()->timestamp];

            return $this->fs('placed', ['number' => $order->order_number, 'total' => $this->responses->money((float) $order->total)]);
        }

        if ($result['stale']) {
            return $this->summary($this->fs('changed'));
        }

        // The conversation is kept, so "yes" after the next summary can try again.
        $this->state['flow']['confirm_turn'] = null;

        return $this->fs('failed', ['reason' => $this->plain((string) $result['error'])]);
    }

    private function plain(string $text): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? ''), 0, 240);
    }

    // ------------------------------------------- signed-in: address and phone

    private function startPhone(string $text): string
    {
        if ($this->account === null) {
            return $this->needAccount();
        }

        $this->state['flow'] = ['type' => 'phone', 'step' => 'phone', 'expires' => now()->timestamp + self::FLOW_SECONDS, 'confirm_turn' => null];

        // "change my phone number to 01712345678" already carries it.
        if (($phone = $this->phoneIn($this->original)) !== null) {
            return $this->confirmPhone($phone);
        }

        return $this->fs('phone_ask', ['old' => (string) ($this->account->phone ?: '—')]);
    }

    private function confirmPhone(string $phone): string
    {
        $this->state['flow'] += ['new' => $phone];
        $this->state['flow']['new'] = $phone;
        $this->state['flow']['step'] = 'confirm';
        $this->state['flow']['confirm_turn'] = $this->state['turn'];

        return $this->fs('phone_confirm', ['old' => (string) ($this->account->phone ?: '—'), 'new' => $phone]);
    }

    private function startAddress(string $text): string
    {
        if ($this->account === null) {
            return $this->needAccount();
        }

        $addresses = $this->account->addresses()->orderByDesc('is_default')->orderBy('created_at')->get();
        $kind = preg_match(self::ADDRESS_ADD, $text) === 1 ? 'address_add' : (preg_match(self::ADDRESS_DEFAULT, $text) === 1 ? 'address_default' : 'address_edit');
        $this->state['flow'] = ['type' => $kind, 'step' => 'pick', 'expires' => now()->timestamp + self::FLOW_SECONDS, 'confirm_turn' => null, 'ids' => $addresses->pluck('id')->take(5)->all(), 'info' => []];

        if ($kind === 'address_add') {
            $this->state['flow']['step'] = 'address';

            return $this->fs('ask_address');
        }

        if ($addresses->isEmpty()) {
            unset($this->state['flow']);

            return $this->fs('no_addresses', ['url' => route('account.addresses')]);
        }

        if ($addresses->count() === 1) {
            return $this->addressPicked($addresses->first());
        }

        return $this->fs('which_address')."\n".$this->addressList($addresses->take(5));
    }

    private function addressList($addresses): string
    {
        return $addresses->values()->map(fn (Address $a, int $i): string => ($i + 1).'. '.($a->label ? $a->label.' — ' : '').$a->address_line1.', '.$a->city.', '.$a->state.($a->is_default ? ' ('.$this->fs('default').')' : ''))->implode("\n");
    }

    private function addressPicked(Address $address): string
    {
        $this->state['flow']['target'] = $address->id;

        if ($this->state['flow']['type'] === 'address_default') {
            return $this->confirmAddress();
        }

        $this->state['flow']['step'] = 'address';

        return $this->fs('ask_address');
    }

    private function confirmAddress(): string
    {
        $flow = $this->state['flow'];
        $this->state['flow']['step'] = 'confirm';
        $this->state['flow']['confirm_turn'] = $this->state['turn'];
        $info = $flow['info'];

        if ($flow['type'] === 'address_default') {
            $address = $this->account->addresses()->whereKey($flow['target'])->first();

            return $this->fs('addr_default_confirm', ['address' => $address ? $address->address_line1.', '.$address->city.', '.$address->state : '']);
        }

        $key = $flow['type'] === 'address_add' ? 'addr_add_confirm' : 'addr_edit_confirm';

        return $this->fs($key, ['address' => $info['address_line1'].', '.$info['city'].', '.$info['state']]);
    }

    private function accountStep(array $flow, string $text): ?string
    {
        if ($this->account === null || ($this->state['owner'] ?? null) !== $this->account->id) {
            unset($this->state['flow']);

            return null;
        }

        if ($flow['step'] === 'confirm') {
            if ($this->detector->isYes($text, 'order')) {
                if (($flow['confirm_turn'] ?? null) !== $this->state['turn'] - 1) {
                    return $flow['type'] === 'phone' ? $this->confirmPhone($flow['new']) : $this->confirmAddress();
                }

                return $flow['type'] === 'phone' ? $this->savePhone($flow['new']) : $this->saveAddress($flow);
            }

            if ($this->detector->isNo($text) || $this->detector->isNegated($text)) {
                unset($this->state['flow']);

                return $this->fs('cancelled');
            }

            return $this->detector->isQuestion($text) ? null : $this->fs('confirm_unclear_short');
        }

        if ($this->detector->isQuestion($text) || $this->detector->isPrivacyProbe($text)) {
            return null;
        }

        if ($flow['type'] === 'phone') {
            $phone = $this->phoneIn($this->original);

            return $phone === null ? $this->fs('bad_phone') : $this->confirmPhone($phone);
        }

        if ($flow['step'] === 'pick') {
            $index = preg_match('/^\s*(\d)\s*$/', $text, $m) === 1 ? (int) $m[1] - 1 : null;
            $id = $index !== null ? ($flow['ids'][$index] ?? null) : null;
            $address = $id !== null ? $this->account->addresses()->whereKey($id)->first() : null;

            return $address === null ? $this->fs('which_address')."\n".$this->addressList($this->account->addresses()->whereIn('id', $flow['ids'])->orderByDesc('is_default')->orderBy('created_at')->get()) : $this->addressPicked($address);
        }

        $reply = $this->storeInfo($flow['step'], $text);

        if ($reply !== null) {
            return $reply;
        }

        return match ($flow['step']) {
            'address' => $this->nextAddressField('district'),
            'district' => $this->nextAddressField('thana'),
            default => $this->confirmAddress(),
        };
    }

    private function nextAddressField(string $step): string
    {
        $this->state['flow']['step'] = $step;

        return $this->fs('ask_'.$step);
    }

    private function savePhone(string $phone): string
    {
        unset($this->state['flow']);

        if (! BangladeshiPhone::isValid($phone)) {
            return $this->fs('bad_phone');
        }

        $this->account->update(['phone' => $phone]);

        return $this->fs('phone_done', ['new' => $phone]);
    }

    /** The address is saved by the account's own AddressController, with its own validation. */
    private function saveAddress(array $flow): string
    {
        unset($this->state['flow']);
        $info = $flow['info'];
        $user = $this->account;
        $existing = $flow['type'] === 'address_add' ? null : $user->addresses()->whereKey($flow['target'] ?? 0)->first();

        if ($flow['type'] !== 'address_add' && $existing === null) {
            return $this->fs('addr_failed');
        }

        $phone = BangladeshiPhone::normalize((string) ($existing?->phone ?: $user->phone));

        if (! BangladeshiPhone::isValid($phone)) {
            return $this->fs('addr_need_phone');
        }

        $payload = $flow['type'] === 'address_default'
            ? []
            : [
                'label' => $existing?->label ?? 'Home', 'name' => $existing?->name ?: $user->name, 'phone' => $phone,
                'address_line1' => $info['address_line1'], 'address_line2' => $existing?->address_line2, 'city' => $info['city'], 'state' => $info['state'],
                'postal_code' => $existing?->postal_code, 'country' => $existing?->country ?: 'Bangladesh',
                'is_default' => $existing?->is_default ?? $user->addresses()->doesntExist(),
            ];
        $request = Request::create('/account/addresses', 'POST', $payload);
        $request->setLaravelSession($this->session);
        $request->setUserResolver(fn () => $user);

        try {
            $controller = app(AddressController::class);

            match ($flow['type']) {
                'address_add' => $controller->store($request),
                'address_edit' => $controller->update($request, $existing),
                default => $controller->setDefault($request, $existing),
            };
        } catch (ValidationException $e) {
            return $this->fs('addr_invalid', ['reason' => $this->plain((string) collect($e->errors())->flatten()->first())]);
        } finally {
            $this->session?->forget(['success', 'error', 'errors', '_old_input']);
        }

        return $this->fs($flow['type'] === 'address_add' ? 'addr_added' : ($flow['type'] === 'address_edit' ? 'addr_updated' : 'addr_default_done'));
    }

    // ------------------------------------------------------------- profile

    private function profile(string $text): string
    {
        if ($this->account === null) {
            return $this->needAccount();
        }

        $user = $this->account;
        $wants = [
            'phone' => preg_match('/phone|mobile|number|ফোন|মোবাইল|নম্বর/u', $text) === 1, 'email' => preg_match('/e-?mail|ইমেইল|ইমেল/u', $text) === 1,
            'name' => preg_match('/\bname\b|\bnaam\b|\bnam\b|নাম/u', $text) === 1,
        ];
        $all = ! in_array(true, $wants, true);
        $lines = [];

        ($all || $wants['name']) && $lines[] = $this->fs('name').': '.$user->name;
        ($all || $wants['phone']) && $lines[] = $this->fs('phone').': '.($user->phone ?: $this->fs('not_set'));
        ($all || $wants['email']) && $lines[] = $this->fs('email').': '.$user->email;

        return implode("\n", [$this->fs('profile_head'), ...$lines]);
    }

    // ------------------------------------------------------------ the words

    /**
     * A sentence of these conversations: [English, Bengali, Banglish].
     *
     * @param  array<string, string>  $values
     */
    private function fs(string $key, array $values = []): string
    {
        static $table = null;
        $table ??= require __DIR__.'/InternalAiOrderingText.php';
        $index = $this->lang === InternalAiLanguage::BN ? 1 : ($this->lang === InternalAiLanguage::BL ? 2 : 0);
        $replace = [];

        foreach ($values as $name => $value) {
            $replace[':'.$name] = $value;
        }

        return strtr($table[$key][$index] ?? $table[$key][0] ?? $key, $replace);
    }
}
