<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use App\Models\Brand;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\FlashSaleItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\AiAssistantTools;
use App\Services\InternalAi\Hybrid\GroqInterpreter;
use App\Services\InternalAi\Hybrid\HybridLearning;
use App\Services\InternalAi\Hybrid\HybridStats;
use App\Services\ReturnRequestService;
use App\Support\AiAssistantConfig;
use App\Support\BangladeshDistricts;
use App\Support\BangladeshiPhone;
use App\Support\InternalAiHybridConfig;
use App\Support\SmsForwarderHeartbeat;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * The Internal AI provider: a rule-based assistant that runs entirely in this
 * application. It is not a language model. It recognises known kinds of
 * request (InternalAiIntentDetector), finds the product or order meant
 * (InternalAiCatalog), calls the same AiAssistantTools the Groq provider
 * uses, and answers from fixed English and Bengali sentences. It makes no
 * network calls.
 *
 * Context (last products shown, a question it asked, an action awaiting
 * "yes") lives in the server session and belongs to one account. Chat text is
 * not stored.
 */
class InternalAiService
{
    use HandlesInternalAiActions;
    use HandlesInternalAiContext;
    use HandlesInternalAiOrdering;

    private const SESSION_KEY = 'internal_ai';

    private const CONFIRM_SECONDS = 300;

    /** The same cap AiAssistantTools applies. */
    private const MAX_QUANTITY = 20;

    private const MAX_REPLY_CHARACTERS = 2000;

    private const PRONOUN = '/\b(it|its|this|that|this one|that one|the previous one|the earlier one|eta|ota|eita|oita|agerta|ager ta)\b|এটা|এটি|এটার|ওটা|ওটার|আগেরটা|আগের টা|ওইটা/u';

    private const ORDINALS = [
        '/\b(first|1st|prothom)\b|প্রথম|^1$/u', '/\b(second|2nd|ditio)\b|দ্বিতীয়|^2$/u', '/\b(third|3rd)\b|তৃতীয়|^3$/u',
        '/\b(fourth|4th)\b|চতুর্থ|^4$/u', '/\b(fifth|5th)\b|পঞ্চম|^5$/u',
    ];

    /** @var array<string, mixed> */
    private array $state = [];

    private string $lang = InternalAiLanguage::EN;

    private ?User $account = null;

    private ?User $visitor = null;

    /** Set when the customer answered "which one?". */
    private ?int $chosenProductId = null;

    /** The words of this message that may name a colour or size, with English colour names added. */
    private string $optionText = '';

    /** @var array<string, mixed>|null */
    private ?array $cart = null;

    public function __construct(
        private readonly AiAssistantTools $tools,
        private readonly InternalAiLanguage $language,
        private readonly InternalAiIntentDetector $detector,
        private readonly InternalAiCatalog $catalog,
        private readonly InternalAiResponses $responses,
        private readonly ReturnRequestService $returns,
        private readonly InternalAiCommand $command,
        private readonly InternalAiNumbers $numbers,
        private readonly InternalAiVocabulary $vocabulary,
        private readonly InternalAiUnderstanding $understanding,
        private readonly InternalAiUnknownLog $unknown,
        private readonly InternalAiProductFacts $facts,
        private readonly InternalAiBusinessInfo $business,
        private readonly HybridLearning $hybrid,
        private readonly GroqInterpreter $groqInterpreter,
        private readonly HybridStats $hybridStats,
    ) {}

    /**
     * @return array{reply: string, cart: ?array<string, mixed>}
     */
    public function respond(string $message, ?User $user, Session $session): array
    {
        $this->cart = null;
        $this->chosenProductId = null;
        $this->optionText = '';
        $this->vocabulary->forget();

        $stored = $session->get(self::SESSION_KEY);
        // Another account (or logging out) starts from nothing.
        $this->state = is_array($stored) && ($stored['owner'] ?? null) === $user?->id ? $stored : ['owner' => $user?->id];

        // Invisible characters some Bangla keyboards insert (zero-width joiner / non-joiner / space, word joiner, byte-order
        // mark) are dropped for MATCHING only: "ডেলি\u{200C}ভারি" is "ডেলিভারি". $message itself is not changed.
        $text = $this->language->normalize(preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $message) ?? $message);
        $this->understanding->useContextOptions($this->optionsOnScreen());
        $this->original = mb_substr(trim($message), 0, 400);
        $this->session = $session;
        $this->flowHandled = false;
        $this->state['turn'] = ($this->state['turn'] ?? 0) + 1;
        $this->lang = $this->language->preferred($this->language->detect($text), $text, $this->state['lang'] ?? null);
        $this->state['lang'] = $this->lang;
        $this->expireContext();
        $this->visitor = $user;
        $this->account = $this->accountFor($user, $session);

        try {
            $reply = $this->replyWithHybrid($text);
        } catch (\Throwable $e) {
            report($e);
            $reply = $this->say('error');
        }

        $reply .= $this->flowReminder();

        // Two misses in a row: the assistant cannot help with this, so it points to the team. It only offers the
        // contact links; nothing is sent and nothing is stored without the customer writing to the team themselves.
        $missed = str_starts_with($reply, $this->say('not_understood'));
        $this->state['misses'] = $missed ? ($this->state['misses'] ?? 0) + 1 : 0;

        // Offered once per run of misses: a customer who keeps rephrasing is not shown the same links under every reply.
        // A useful answer (misses back to 0) re-arms it.
        if ($missed && $this->state['misses'] === 2) {
            $reply .= "\n\n".$this->contact('handoff_offer');
        }

        foreach (['greeting', 'thanks', 'not_understood', 'found_more'] as $key) {
            if (str_starts_with($reply, $this->say($key))) {
                $this->state['said'][$key.$this->lang] = ($this->state['said'][$key.$this->lang] ?? 0) + 1;
            }
        }

        $session->put(self::SESSION_KEY, $this->state);

        return ['reply' => mb_substr($reply, 0, self::MAX_REPLY_CHARACTERS), 'cart' => $this->cart];
    }

    /**
     * Local first. A learned pattern is tried before anything else; Groq is asked only when the engine still did not
     * understand, no conversation is in progress, the switch is on and the budget allows. Groq's answer only supplies
     * plain wording that this same engine then answers from the real catalogue.
     */
    private function replyWithHybrid(string $text): string
    {
        $this->hybridStats->add('messages');
        $this->unknown->forgetReason();
        $inFlow = isset($this->state['flow']) || isset($this->state['pending']) || isset($this->state['awaiting']);
        // Not understood: the plain "I didn't understand" reply, or any answer the engine itself flagged as a guess.
        // "I could not find X, here are other products" is the engine admitting it did not understand a word.
        $unmatched = array_map(fn (string $key): string => '/^'.str_replace(preg_quote('§', '/'), '.+?', preg_quote($this->say($key, ['words' => '§']), '/')).'/us', ['no_match_picks', 'unavailable_product']);
        $missed = fn (string $reply): bool => str_starts_with($reply, $this->say('not_understood')) || array_filter($unmatched, fn (string $pattern): bool => preg_match($pattern, $reply) === 1) !== []
            || in_array($this->unknown->lastReason(), ['not_understood', 'low_confidence', 'product_not_found'], true);

        // The engine's own understanding (built-in vocabulary, approved terms, catalogue) always answers first.
        $reply = $this->reply($text);

        if (! $missed($reply)) {
            $this->hybridStats->add('local_answers');

            return $reply;
        }

        if (! $inFlow) {
            $category = $this->understanding->entities($this->understanding->rewrite($text)['text'])['category'] ?? null;
            $reused = $this->hybrid->reuse($text, is_string($category) ? $category : null);

            $this->unknown->forgetReason();

            if ($reused !== null && ! $missed($understood = $this->reply($reused['text']))) {
                $this->hybrid->reused($reused['term_id']);
                $this->hybridStats->add('local_answers');

                return $understood;
            }
        }

        if ($inFlow || ! InternalAiHybridConfig::enabled() || ($answer = $this->groqInterpreter->interpret($text, (string) $this->session?->getId())) === null) {
            return $reply;
        }

        $rewrite = $this->hybrid->rewriteFor($answer);

        $this->unknown->forgetReason();

        if ($rewrite === null || $missed($understood = $this->reply($rewrite))) {
            return $reply;
        }

        $this->hybrid->learn($text, $answer, $rewrite, $this->lang);

        return $understood;
    }

    /**
     * The customer whose account may be read or changed: the same conditions
     * the account pages require (verified email, not anonymized, and a
     * password that hasn't changed since this session signed in). Anyone else
     * is treated as a guest.
     */
    private function accountFor(?User $user, Session $session): ?User
    {
        if ($user === null || $user->anonymized_at !== null || ! $user->hasVerifiedEmail()) {
            return null;
        }

        $guard = Auth::guard('web');
        $stored = $session->get('password_hash_web');

        if (is_string($stored) && ! hash_equals($guard->hashPasswordForCookie($user->getAuthPassword()), $stored)
            && ! hash_equals((string) $user->getAuthPassword(), $stored)) {
            return null;
        }

        return $user;
    }

    private function reply(string $text): string
    {
        // A conversation in progress (an order, an address, a phone change) answers first.
        $mayConfirmOther = isset($this->state['pending']) && $this->detector->isYes($text, $this->state['pending']['type']);

        if (! $mayConfirmOther && ($flowReply = $this->flowEntry($text)) !== null) {
            unset($this->state['pending'], $this->state['awaiting']);

            return $flowReply;
        }

        $pending = $this->state['pending'] ?? null;
        $awaiting = $this->state['awaiting'] ?? null;
        unset($this->state['pending'], $this->state['awaiting']);
        $prefix = '';

        if (is_array($pending)) {
            $mine = $this->account !== null && $pending['user'] === $this->account->id;
            $yes = $this->detector->isYes($text, $pending['type']);
            $unsure = $this->detector->isHesitantYes($text);

            if ($mine && $pending['expires'] < now()->timestamp) {
                if ($yes || $unsure) {
                    return $this->say('confirm_expired');
                }
            } elseif ($mine) {
                if ($yes) {
                    return $this->execute($pending);
                }

                // "ok" is not a clear yes: ask again, keeping the same deadline.
                if ($unsure) {
                    $this->state['pending'] = $pending;

                    return $this->say('confirm_plainly');
                }
            }

            if ($this->detector->isNo($text)) {
                return $this->say('action_dropped');
            }

            $prefix = $this->say('action_dropped')."\n\n";
        } elseif ($awaiting === null && ($this->detector->isYes($text, 'cancel') || $this->detector->isYes($text, 'return'))) {
            return $this->say('nothing_pending');
        }

        if (is_array($awaiting)) {
            $reply = $this->answer($awaiting, $text);

            if ($reply !== null) {
                return $prefix.$reply;
            }
        }

        // Read-only questions that were asked "which one?" carry on.
        $intent = $this->detector->detect($text);

        // A wait for order details goes on only with a reply that carries some (digits or an email); "I want to buy X" is a new request.
        $givesDetails = ($awaiting['intent'] ?? null) !== 'order_status' || preg_match('/\d|@/u', $text) === 1;

        if (is_array($awaiting) && isset($awaiting['text']) && $givesDetails && ($intent === null || ($awaiting['intent'] === 'order_status' && $intent === 'order_status'))) {
            $this->chosenProductId = $this->pickChoice($awaiting['choices'] ?? [], $text);

            return $prefix.$this->handle($awaiting['intent'], trim($awaiting['text'].' '.$text));
        }

        // Anything that reads as a change goes to the action handlers with
        // the customer's exact words; several requests are looked at first.
        // Something that happened, will happen later or depends on a condition is not a request.
        // "My parcel did not come" is a complaint about an order, not a request that was refused: it asks for the order number.
        // A negation alone is not enough ("do not track my order", "never mind the order status", "order status lagbe na" are
        // refusals): the message must also say that something failed to arrive, be received or happen.
        if ($intent === 'order_status'
            && preg_match('/\b(?:not|never|haven\'t|hasn\'t|didn\'t|did not|has not|have not|nai|ni|nei|na)\b|নাই|নেই|নি\b|না\b/u', $text) === 1) {
            if (preg_match('/\b(?:come|came|coming|arrive|arrived|arriving|reach|reached|receive|received|delivered|ashe|asche|aschhe|ase|asey|pai|paini|pelam|hoy|hoyni)\b|আসে|আসেনি|পাই|পাইনি|পেলাম|হয়|হয়নি/u', $text) === 1) {
                return $prefix.$this->handle('order_status', $text);
            }

            if ($this->understanding->analyse($text)['mode'] === 'refusal' || preg_match('/\bnever ?mind\b|\bforget (?:it|about)\b|\bno need\b|থাক|\bthak\b/u', $text) === 1) {
                return $prefix.$this->say('okay_no');
            }
        }

        if (($note = $this->notARequest($text, $intent)) !== null) {
            return $prefix.$note;
        }

        // A misspelling never turns an information request into a change request: "return polify" is the
        // return policy, so only the exact wording of a change reaches the action handlers.
        if (in_array($intent, InternalAiUnderstanding::ACTION_INTENTS, true) && ! $this->misspeltInformationRequest($text)) {
            return $prefix.($this->severalRequests($text) ?? $this->handle($intent, $text));
        }

        return $prefix.$this->answerFreely($text);
    }

    /**
     * The colours and sizes the products just shown come in, which a short mistyped option can be read as.
     *
     * @return list<string>
     */
    private function optionsOnScreen(): array
    {
        $ids = array_values(array_unique(array_filter([...(array) ($this->state['products'] ?? []), $this->state['focus'] ?? null])));

        if ($ids === []) {
            return [];
        }

        $options = [];

        foreach ($this->catalog->visibleMany(array_slice($ids, 0, 8)) as $product) {
            foreach ($product->variants as $variant) {
                foreach ((array) $variant->attributes as $value) {
                    $value = mb_strtolower(trim((string) $value));

                    if (preg_match('/^[a-z]{2,8}$/', $value) === 1) {
                        $options[] = $value;
                    }
                }
            }
        }

        return array_values(array_unique($options));
    }

    /** Whether corrected spelling shows that a message which read as a change is really a question about information. */
    private function misspeltInformationRequest(string $text): bool
    {
        $analysis = $this->understanding->analyse($text);

        return $analysis['corrected'] !== [] && $analysis['primary'] !== null
            && ! in_array($analysis['primary'], [...InternalAiUnderstanding::ACTION_INTENTS, 'availability', 'details'], true);
    }

    /**
     * A message answering the question the assistant just asked. Null when it
     * should be read as a new request instead.
     *
     * @param  array<string, mixed>  $awaiting
     */
    private function answer(array $awaiting, string $text): ?string
    {
        $kind = $awaiting['intent'];
        $short = preg_match('/^(no|nah|na|no thanks|thak|na thak|stop|cancel|never ?mind|না|থাক|না থাক|লাগবে না)[\s.!।]*$/u', $text) === 1;

        if ($short || (! in_array($kind, ['return_reason', 'order_status'], true) && $this->detector->isNo($text))) {
            return $this->say('action_dropped');
        }

        if ($this->account === null && in_array($kind, ['return_reason', 'return_quantity', 'cancel_number', 'coupon_code', 'draft'], true)) {
            return null;
        }

        $intent = $this->detector->detect($text);

        if ($this->detector->isQuestion($text)) {
            return null;
        }

        // Anything but a different request is the reason, whatever words it uses.
        if ($kind === 'return_reason') {
            return in_array($intent, ['cart', 'coupon', 'wishlist', 'cancel_order', 'list_orders', 'greeting', 'human'], true)
                ? null : $this->confirmReturn($awaiting['order'], $awaiting['lines'], $text);
        }

        if ($kind === 'return_quantity') {
            $line = $awaiting['line'];
            ['quantities' => $quantities, 'rest' => $rest] = $this->numbers->quantities($text);

            if (InternalAiText::has($text, ['all', 'সব', 'সবগুলো', 'sob', 'sobgulo'])) {
                $quantities = [$line['quantity']];
            } elseif ($this->command->unexplained($rest, 'return_request') !== []) {
                return null;
            }

            if (count($quantities) !== 1 || $quantities[0] < 1 || $quantities[0] > $line['quantity']) {
                return $this->askReturnQuantity($awaiting['order'], $line, $awaiting['reason']);
            }

            return $this->askReason($awaiting['order'], [['quantity' => $quantities[0]] + $line], $awaiting['reason']);
        }

        if ($kind === 'cancel_number') {
            $number = $this->orderNumber($text);
            $order = $number !== null ? Order::where('user_id', $this->account->id)->where('order_number', $number)->first() : null;

            return $order !== null ? $this->confirmCancel($order) : null;
        }

        if ($kind === 'coupon_code') {
            return preg_match('/^[a-z0-9][a-z0-9_-]{2,29}$/', $text) === 1 ? $this->applyCoupon($text) : null;
        }

        return $kind === 'draft' && in_array($intent, [null, 'availability', 'details', 'cart', 'wishlist'], true)
            ? $this->answerDraft($awaiting, $text) : null;
    }

    private function handle(?string $intent, string $text): string
    {
        $this->state['last_intent'] = $intent;

        return match ($intent) {
            'greeting' => $this->say('greeting'),
            'thanks' => $this->say('thanks'),
            'help' => $this->say(AiAssistantConfig::internalActions() !== [] ? 'help' : 'help_readonly'),
            'contact_info' => $this->contactInfo($text),
            'profile' => $this->profile($text),
            'about_us' => $this->aboutUs(),
            'human' => $this->contact('human'),
            'complaint' => $this->contact('complaint'),
            'store_info' => preg_match('/address|location|hours|ঠিকানা|thikana|shop|store|showroom|দোকান|dokan/u', $text) === 1 ? $this->contactInfo($text) : $this->contact('store_info'),
            'claim_bonus' => $this->claimBonus($text),
            'return_policy' => $this->policy(preg_match('/refund|রিফান্ড|টাকা ফেরত/u', $text) === 1 ? 'refund' : 'returns', $text),
            'privacy', 'terms', 'faq' => $this->policy($intent, $text),
            'password_help' => $this->say('password_help', ['url' => route('password.request')]),
            'return_request' => preg_match('/who pays|who bears|return (?:shipping|delivery|cost|charge|fee)|(?:shipping|delivery|cost|charge|fee) (?:for|of) (?:the )?return|is (?:the )?return free/u', $text) === 1 ? $this->policy('returns', $text) : (preg_match('/how many days|how long|how much time|kotodin|koto din|কত ?দিন|কয় ?দিন|koydin|within how/u', $text) === 1 && $this->detector->isQuestion($text) ? $this->policy('returns', $text) : $this->requestReturn($text)),
            'cancel_order' => $this->requestCancel($text),
            'coupon' => $this->coupon($text),
            'wishlist' => $this->wishlist($text),
            'cart' => $this->cartRequest($text),
            'list_orders' => $this->listOrders(),
            'checkout' => $this->checkoutAnswer($text),
            'order_status' => $this->orderStatus($text),
            'account' => $this->accountInfo(),
            'addresses' => $this->addresses(),
            'payment' => $this->payment(),
            'shipping' => preg_match('/policy|পলিসি|নীতি/u', $text) === 1 ? $this->policy('shipping', $text) : $this->shipping($text),
            'offers' => $this->offers($text),
            'reviews' => $this->reviews($text),
            'compare' => $this->compare($text),
            'related' => $this->related($text),
            'recommend' => $this->recommend($text),
            'categories' => $this->categoryProducts($text) ?? $this->categories(),
            'brands' => $this->brandOfNamedProduct($text) ?? $this->brandProducts($text) ?? $this->brands(),
            'new_arrivals', 'best_sellers', 'featured' => $this->section($intent),
            'blog' => $this->blog($text),
            'details' => $this->details($text),
            'availability' => $this->availability($text),
            'restock' => $this->availability($text)."\n".$this->say('restock_unknown'),
            default => $this->freeText($text),
        };
    }

    // ---------------------------------------------------------------- products

    private function availability(string $text): string
    {
        // "what kind of shoes do you have": the category, not its first product.
        $named = Category::active()->get(['name'])->first(fn (Category $category): bool => $this->mentions($text, $category->name));

        if ($named !== null && ! $this->namesProduct($text) && ($listing = $this->categoryProducts($text)) !== null) {
            return $listing;
        }

        if (($several = $this->severalProducts($text)) !== null) {
            return $several;
        }

        // "what products do you have" is about the shop, not about the product just viewed.
        if (! $this->namesProduct($text) && ($browse = $this->browse($text)) !== null) {
            return $browse;
        }

        $found = $this->resolve($text);

        if ($found['product'] !== null) {
            return $this->productSummary($found['product']);
        }

        if ($found['choices']->isNotEmpty()) {
            return $this->say('found')."\n".$this->listProducts($found['choices']);
        }

        if (($browse = $this->browse($text)) !== null) {
            return $browse;
        }

        return $this->categoryProducts($text) ?? $this->brandProducts($text)
            ?? ($this->catalog->terms($text) === []
                ? $this->say('which_product')
                : $this->say('unavailable_product', ['words' => implode(' ', $this->typedUnmatchedWords(array_diff($this->catalog->terms($text), self::CONVERSATIONAL)))]));
    }

    /**
     * "What products do you have?": a few products that are on sale and in
     * stock right now, with a way to narrow down. Null for any message that
     * is not a general browsing request.
     */
    private function browse(string $text): ?string
    {
        $browsing = '/\b(what|which|show|list|tell)\b.{0,25}\b(products?|items?|things|stuff|goods|collection)\b|\b(all|your|available) (products?|items?)\b|\bki ki (product|ponno|pronno|jinis|item)|\b(product|ponno|pronno|jinis) (dekhan|dekhao|dekhaw|dekhai|list)|কি কি (পণ্য|প্রোডাক্ট|জিনিস)|কী কী (পণ্য|প্রোডাক্ট|জিনিস)|সব (পণ্য|প্রোডাক্ট)|(পণ্য|প্রোডাক্ট) দেখান|(পণ্য|প্রোডাক্ট) দেখাও/u';

        if (preg_match($browsing, $this->rawMessage.' '.$text) !== 1 || array_diff($this->catalog->terms($text), self::CONVERSATIONAL, ['product', 'products', 'item', 'items']) !== []) {
            return null;
        }

        $products = $this->catalog->suggestions('', [], null, null, 5)['products'];

        if ($products->isEmpty()) {
            return $this->say('none');
        }

        return $this->say('browse_head')."\n".$this->listProducts($products)."\n".$this->say('browse_hint');
    }

    /**
     * Whether the message names a product more closely than a category or
     * brand: its whole name, or two of its words ("smart watches" is two
     * products, not the Watches category).
     */
    private function namesProduct(string $text): bool
    {
        $hit = $this->catalog->search($text, $this->catalog->terms($text))->first();

        return $hit !== null && ($hit['exact'] || $hit['matched'] >= 2);
    }

    /**
     * "price of power bank and puzzle cube": each part that names exactly
     * one product is answered. Null unless at least two parts do.
     */
    private function severalProducts(string $text): ?string
    {
        $parts = preg_split('/\s+(?:and|ar|ebong|vs)\s+|\s+(?:এবং|আর|ও)\s+|\s*,\s*/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($parts) < 2) {
            return null;
        }

        $products = collect($parts)->map(function (string $part): ?Product {
            $hits = $this->catalog->search($part, $this->catalog->terms($part));
            $best = $hits->first();

            return $best !== null && ($best['exact'] || $hits->where('matched', $best['matched'])->count() === 1) ? $best['product'] : null;
        })->filter()->unique('id')->values();

        return $products->count() >= 2
            ? $products->take(3)->map(fn (Product $product): string => $this->productSummary($product))->implode("\n\n")
            : null;
    }

    /** No recognised request: a product, category or brand name, or nothing we handle. */
    private function freeText(string $text): string
    {
        $listing = $this->namesProduct($text) ? null : ($this->categoryProducts($text) ?? $this->brandProducts($text));

        if ($listing !== null) {
            return $listing;
        }

        // "what is 2+2" must not repeat the last product just because it
        // names nothing else.
        if ($this->catalog->terms($text) === [] && ! $this->refersBack($text)) {
            return $this->say('not_understood');
        }

        $found = $this->resolve($text);

        if ($found['product'] !== null) {
            return $this->productSummary($found['product']);
        }

        return $found['choices']->isNotEmpty()
            ? $this->say('found')."\n".$this->listProducts($found['choices'])
            : $this->say('not_understood');
    }

    private function refersBack(string $text): bool
    {
        return $this->chosenProductId !== null || preg_match(self::PRONOUN, $text) === 1
            || collect(self::ORDINALS)->contains(fn (string $pattern): bool => preg_match($pattern, $text) === 1);
    }

    private function productSummary(Product $product): string
    {
        $this->state['focus'] = $product->id;
        $this->state['recent'] = array_slice(array_values(array_unique([$product->id, ...($this->state['recent'] ?? [])])), 0, 4);
        unset($this->state['last_list']);
        $result = $this->tools->forProduct($product->id)->checkProductAvailability($product->name);

        if (! $result['found']) {
            return $this->say('no_products');
        }

        if (! isset($result['variants'])) {
            return $this->productLine($result);
        }

        $variants = $result['variants'];
        $note = '';

        // After "show black ones", the same product keeps showing black.
        $picked = $this->state['colour'] ?? null;

        if ($picked !== null && in_array($product->id, $picked['ids'], true)) {
            $matching = array_values(array_filter($variants, fn (array $variant): bool => in_array(
                $picked['colour'],
                array_map(fn (mixed $value): string => mb_strtolower((string) $value), array_values((array) $variant['attributes'])),
                true,
            )));

            if ($matching !== []) {
                $variants = $matching;
                $note = ' '.$this->say('colour_only', ['colour' => $picked['colour']]);
            }
        }

        // "L", "blue in L", "size 42": the variants that fit what was asked, with their own price and stock.
        $asked = $this->askedOptions($product);
        $missing = '';

        if ($asked['missing'] !== []) {
            $missing = "\n".$this->say('option_missing', ['options' => $this->optionWords($asked['missing'])]);
        } elseif ($asked['by'] !== []) {
            $fitting = array_values(array_filter($variants, fn (array $variant): bool => $this->fitsOptions($variant, $asked['by'])));

            if ($fitting !== []) {
                $variants = $fitting;
                $note .= ' '.$this->say('options_only', ['options' => $this->optionWords(array_values($asked['by']), ', ')]);
                $this->state['asked'] = ['product' => $product->id, 'by' => $asked['by']];
            } else {
                $missing = "\n".$this->say('option_missing', ['options' => $this->optionWords(array_values($asked['by']))]);
            }
        }

        $lines = array_map(
            fn (array $variant): string => '- '.$this->optionLabel((array) $variant['attributes']).': '.$this->priceText($variant).' · '.$this->stockText($variant),
            $variants,
        );

        return "**[{$result['name']}]({$result['url']})**{$note}{$missing}\n".implode("\n", $lines);
    }

    private const CONTRACTION_HEADS = ['i', 'what', 'it', 'that', 'there', 'here', 'he', 'she', 'who', 'let', 'how', 'where', 'when', 'you', 'we', 'they'];

    /**
     * The colours and sizes this message asks for on a product, by attribute name,
     * plus a size or colour it asks for that the product does not offer. A single
     * letter counts as a size only when it is written like one ("size L", "L",
     * "blue in L", a capital), never as the "m" of "I m looking".
     *
     * @return array{by: array<string, string>, missing: list<string>, sizeMissing: bool}
     */
    private function askedOptions(Product $product): array
    {
        $none = ['by' => [], 'missing' => [], 'sizeMissing' => false];

        if ($this->optionText === '' || $product->variants->isEmpty()) {
            return $none;
        }

        $mentioned = array_values(array_filter(
            $this->catalog->variants($product, $this->optionText)['mentioned'],
            fn (string $value): bool => $this->isIntendedOption($value, $product),
        ));
        $offered = [];
        $by = [];

        foreach ($product->variants as $variant) {
            foreach ((array) $variant->attributes as $name => $value) {
                $value = mb_strtolower(trim((string) $value));
                $offered[(string) $name][$value] = true;

                if (in_array($value, $mentioned, true)) {
                    $by[(string) $name] = $value;
                }
            }
        }

        $sizeName = collect(array_keys($offered))->first(fn (string $name): bool => preg_match('/size|সাইজ/iu', $name) === 1);
        $colourName = collect(array_keys($offered))->first(fn (string $name): bool => preg_match('/colou?r|রঙ|রং/iu', $name) === 1);

        // "red" after "size L": the earlier size still applies; a new size replaces it.
        $memory = $this->state['asked'] ?? null;

        if ($by !== [] && is_array($memory) && ($memory['product'] ?? null) === $product->id) {
            $remembered = (array) $memory['by'];

            // "size L" or "colour red" names one kind of option outright: it starts over for the other kinds.
            $label = match (true) {
                $sizeName !== null && array_keys($by) === [$sizeName] && preg_match('/\bsizes?\b|সাইজ/u', $this->optionText) === 1 => $sizeName,
                $colourName !== null && array_keys($by) === [$colourName] && preg_match('/\bcolou?rs?\b|রঙ|রং|কালার/u', $this->optionText) === 1 => $colourName,
                default => null,
            };

            $by = array_merge($label === null ? $remembered : array_intersect_key($remembered, [$label => true]), $by);
        }

        $missing = [];

        foreach ($this->sizesAsked() as $size) {
            if ($sizeName !== null && ! isset($offered[$sizeName][$size]) && $this->isIntendedOption($size, $product)) {
                $missing[] = mb_strtoupper($size);
            }
        }

        foreach (InternalAiText::tokens($this->optionText) as $word) {
            if ($colourName !== null && preg_match('/^[a-z]+$/', $word) === 1 && $this->language->isOption($word) && preg_match('/^(xxl|xl|xs|s|m|l)$/', $word) !== 1
                && ! isset($offered[$colourName][$word]) && ! in_array($word, $missing, true)) {
                $missing[] = $word;
            }
        }

        $missing = array_values(array_unique($missing));

        return ['by' => $missing === [] ? $by : [], 'missing' => $missing, 'sizeMissing' => array_filter($missing, fn (string $value): bool => preg_match('/^(XXXL|XXL|XL|XS|S|M|L|\d{2})$/', $value) === 1) !== []];
    }

    /**
     * Option values for a sentence: letter sizes in capitals ("L"), the rest as written.
     *
     * @param  list<string>  $values
     */
    private function optionWords(array $values, string $glue = ' + '): string
    {
        return implode($glue, array_map(fn (string $value): string => mb_strlen($value) <= 3 && preg_match('/^(xxxl|xxl|xl|xs|s|m|l)$/i', $value) === 1 ? mb_strtoupper($value) : $value, $values));
    }

    /** @return list<string> Sizes (S, XL, 42…) the message writes out, lower-case. */
    private function sizesAsked(): array
    {
        preg_match_all('/(?<![\p{L}\p{N}\'\-])(xxxl|xxl|xl|xs|s|m|l|(?<=size )\d{2}|(?<=number )\d{2}|(?<=no )\d{2}|(?<=সাইজ )\d{2})(?![\p{L}\p{N}\'\-])/u', $this->optionText, $found);

        return array_values(array_unique($found[1]));
    }

    /** Whether a colour or size value is meant as one here, and not an ordinary word or letter. */
    private function isIntendedOption(string $value, Product $product): bool
    {
        if (mb_strlen($value) !== 1) {
            return true;
        }

        $tokens = InternalAiText::tokens($this->optionText);
        $position = array_search($value, $tokens, true);

        if ($position === false) {
            return false;
        }

        if ($position > 0 && in_array($tokens[$position - 1], self::CONTRACTION_HEADS, true)) {
            return false;
        }

        // "size L", "in L", "number L"; or a capital letter in the customer's own message.
        if (($position > 0 && in_array($tokens[$position - 1], ['size', 'in', 'number', 'no', 'সাইজ'], true))
            || preg_match('/(?<![\p{L}\p{N}\'\-])'.preg_quote(mb_strtoupper($value), '/').'(?![\p{L}\p{N}\'\-])/u', $this->original) === 1) {
            return true;
        }

        // Otherwise only when almost nothing else is being said: "blue one L", "L please".
        $own = InternalAiText::tokens($this->language->normalize($product->name));
        $rest = array_diff($this->catalog->terms($this->optionText), $own, [$value, 'size', 'color', 'colour', 'one', 'ones'], array_filter($tokens, fn (string $token): bool => $this->language->isOption($token)));

        return count($rest) <= 1;
    }

    /** @param  array<string, mixed>  $variant  A variant row as AiAssistantTools returns it. @param  array<string, string>  $by */
    private function fitsOptions(array $variant, array $by): bool
    {
        $values = [];

        foreach ((array) $variant['attributes'] as $name => $value) {
            $values[(string) $name] = mb_strtolower(trim((string) $value));
        }

        foreach ($by as $name => $value) {
            if (($values[$name] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    private function details(string $text): string
    {
        $found = $this->resolve($text);

        if ($found['product'] === null) {
            return $found['choices']->isNotEmpty() ? $this->askWhich($found['choices'], 'details', $text) : $this->say('which_product');
        }

        $product = $found['product'];
        $description = $this->excerpt((string) ($product->short_description ?: strip_tags((string) $product->description)), [], 400);
        $description = InternalAiProductFacts::safe($description, 400);
        $specifications = collect((array) $product->specifications)
            ->filter(fn (mixed $row): bool => is_array($row) && filled($row['key'] ?? null))
            ->map(fn (array $row): string => InternalAiProductFacts::safe($row['key'] ?? '', 60).': '.InternalAiProductFacts::safe($row['value'] ?? '', 120))
            ->filter(fn (string $line): bool => ! str_starts_with($line, ':') && ! str_ends_with($line, ': '))
            ->take(10)
            ->map(fn (string $line): string => '- '.$line)
            ->implode("\n");

        return implode("\n", array_filter([
            $this->productSummary($product),
            $description !== '' ? $description : ($specifications === '' ? $this->say('no_description') : ''),
            $specifications,
        ]));
    }

    private function reviews(string $text): string
    {
        $found = $this->resolve($text);

        if ($found['product'] === null) {
            return $found['choices']->isNotEmpty() ? $this->askWhich($found['choices'], 'reviews', $text) : $this->say('which_product');
        }

        $this->state['focus'] = $found['product']->id;
        $result = $this->tools->forProduct($found['product']->id)->getProductReviews($found['product']->name);

        if (($result['reviews_count'] ?? 0) === 0) {
            return $this->say('reviews_none', ['name' => $found['product']->name]);
        }

        $lines = array_map(
            fn (array $review): string => "- {$review['rating']}/5: ".mb_substr(trim((string) ($review['title'] ?: $review['body'])), 0, 120),
            array_slice($result['reviews'], 0, 3),
        );

        return $this->say('reviews_head', ['name' => $result['product'], 'rating' => $result['average_rating'], 'count' => $result['reviews_count']])
            ."\n".implode("\n", $lines);
    }

    private function related(string $text): string
    {
        $found = $this->resolve($text);
        $product = $found['product'] ?? $found['choices']->first();

        if ($product === null) {
            return $this->say('which_product');
        }

        $result = $this->tools->forProduct($product->id)->getRelatedProducts($product->name);

        return $result['found']
            ? $this->say('related_head', ['name' => $product->name])."\n".$this->listToolProducts($result['related_products'])
            : $this->say('related_none');
    }

    /** How to order; or, when the customer asks about ordering without an account, what the shop's guest checkout setting says. */
    private function checkoutAnswer(string $text): string
    {
        if (preg_match('/\bguest\b|\b(?:without|no)\s+(?:a\s+|an\s+)?(?:log\s?in|sign\s?in|sign\s?up|account|registration)\b|\b(?:need|require)\w*\s+(?:an?\s+)?(?:account|log\s?in|registration)\b|(?:লগইন|লগ ইন|অ্যাকাউন্ট|একাউন্ট) ছাড়া/u', $text) === 1) {
            return $this->say((bool) (Setting::find('guest_checkout_enabled')?->value ?? false) ? 'guest_checkout_on' : 'guest_checkout_off', ['cart' => route('cart.index'), 'checkout' => route('checkout.index'), 'login' => route('login')]);
        }

        return $this->say('checkout', ['cart' => route('cart.index'), 'checkout' => route('checkout.index')]);
    }

    private function compare(string $text): string
    {
        $parts = preg_split('/\b(?:vs\.?|versus|and|with|ar|ebong)\b|,| ও | আর | এবং /u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $products = collect($parts)
            ->map(fn (string $part): ?Product => $this->catalog->search(trim($part), $this->catalog->terms($part))->first()['product'] ?? null)
            ->filter()
            ->unique('id')
            ->values();

        // "compare the normal one and the Pro": the base product of the named product's line.
        if ($products->count() === 1 && collect($parts)->contains(fn (string $part): bool => preg_match(self::BASE_WORDS, $part) === 1 && $this->catalog->search(trim($part), $this->catalog->terms($part))->isEmpty())
            && ($base = $this->baseProductOf($products->first())) !== null && $base->id !== $products->first()->id) {
            $products = collect([$base, $products->first()]);
        }

        if ($products->count() < 2) {
            return $this->compareFromContext() ?? $this->say('compare_need');
        }

        return $this->compareFacts($products->take(2)->values());
    }

    private function categories(): string
    {
        $result = $this->tools->listCategories();

        return $result['found'] ? $this->say('categories')."\n".$this->links($result['categories']) : $this->say('none');
    }

    private function brands(): string
    {
        $result = $this->tools->listBrands();

        return $result['found'] ? $this->say('brands')."\n".$this->links($result['brands']) : $this->say('none');
    }

    private function categoryProducts(string $text): ?string
    {
        $category = Category::active()->get(['name'])->first(fn (Category $category): bool => $this->names($text, $category->name));

        if ($category === null) {
            return null;
        }

        $result = $this->tools->listProductsInCategory($category->name, null);

        return $result['found'] ? $this->say('found')."\n".$this->listToolProducts($result['products']) : $this->say('none');
    }

    /** "Which company makes Nova Earbuds": the brand of the product the message names, never the brand list. */
    private function brandOfNamedProduct(string $text): ?string
    {
        $hit = $this->catalog->search($text, $this->catalog->terms($text))->first();

        if ($hit === null || ! ($hit['exact'] || $hit['matched'] >= 2)) {
            return null;
        }

        $product = $hit['product'];
        $product->loadMissing('brand');
        $brand = $product->brand?->name;

        return $this->say($brand !== null ? 'brand_of' : 'brand_none', ['product' => $product->name, 'brand' => (string) $brand]);
    }

    private function brandProducts(string $text): ?string
    {
        $brand = Brand::active()->get(['name'])->first(fn (Brand $brand): bool => $this->names($text, $brand->name));

        if ($brand === null) {
            return null;
        }

        $result = $this->tools->listProductsByBrand($brand->name);

        return $result['found'] ? $this->say('found')."\n".$this->listToolProducts($result['products']) : $this->say('none');
    }

    private function section(string $section): string
    {
        $result = $this->tools->getFeaturedProducts($section);

        return $result['found'] ? $this->say('found')."\n".$this->listToolProducts($result['products']) : $this->say('none');
    }

    /** "any discount on the leather backpack?": about that product, from its price and flash sale. */
    private function discountOfNamedProduct(string $text): ?string
    {
        if (! InternalAiText::has($text, ['discount', 'ছাড়', 'ডিসকাউন্ট', 'chhar', 'discnt', 'offer', 'অফার', 'original', 'asol', 'আসল', 'mrp', 'regular', 'আগের', 'agey', 'percent', 'off'])) {
            return null;
        }

        $product = $this->resolve($text)['product'] ?? null;

        if ($product === null) {
            return null;
        }

        $this->state['focus'] = $product->id;

        return $this->discountOfFocus($text.' discount');
    }

    private function offers(string $text = ''): string
    {
        if (preg_match('/\b(end|ends|ending|ended|expire|expires|expiry|until|till|how long|last|left|deadline|time left)\b|শেষ|কবে পর্যন্ত|কতক্ষণ|কত ?দিন|sesh|seshe|kokhon|kotokhon|koto khon|porjonto/u', $this->rawMessage.' '.$text) === 1 && preg_match('/offer|অফার|flash|sale|ফ্ল্যাশ|সেল/u', $text) === 1) {
            return $this->flashEnd($text);
        }

        $result = $this->tools->getCurrentOffers();
        $named = $this->discountOfNamedProduct($text);

        // A question about one product is answered about that product only; other
        // products' flash prices or promotions are not appended to it.
        if ($named !== null) {
            return $named;
        }

        $own = $this->discountOfFocus($text);

        if (! $result['found']) {
            return implode("\n", array_filter([$own, $this->say('no_offers')]));
        }

        $lines = array_filter([$own, $this->say('offers')]);

        if (filled($result['announcement'])) {
            $lines[] = '- '.$result['announcement'];
        }

        foreach ($result['flash_sale_items'] as $item) {
            // A "flash price" that is not below the regular price is not a discount.
            if ((float) $item['sale_price'] >= (float) $item['original_price']) {
                continue;
            }

            $lines[] = "- [{$item['product_name']}]({$item['url']}): ৳".$this->responses->money($item['sale_price'])
                .' ('.$this->say('flash').', ৳'.$this->responses->money($item['original_price']).')';
        }

        foreach ($result['promotions'] as $promotion) {
            $lines[] = '- '.$promotion['title'];
        }

        foreach ($result['bundle_deals'] as $bundle) {
            $price = $bundle['bundle_price'] !== null ? '৳'.$this->responses->money($bundle['bundle_price']) : $this->say('free_delivery');
            $lines[] = "- {$this->say('bundle')}: [{$bundle['name']}]({$bundle['url']}) · {$price}";
        }

        return implode("\n", $lines);
    }

    /** When the active flash sale ends, from the same rules the storefront uses (dates, status, stock cap). */
    private function flashEnd(string $text): string
    {
        $product = $this->resolve($text)['product'] ?? null;
        $left = function (CarbonInterface $end): string {
            $minutes = max(0, (int) now()->diffInMinutes($end, false));

            return $minutes >= 1440 ? intdiv($minutes, 1440).'d '.intdiv($minutes % 1440, 60).'h' : ($minutes >= 60 ? intdiv($minutes, 60).'h '.($minutes % 60).'m' : $minutes.'m');
        };
        $when = fn (CarbonInterface $end): string => $end->copy()->timezone('Asia/Dhaka')->format('D, j M Y, g:i A').' (Bangladesh time)';

        if ($product !== null) {
            $this->state['focus'] = $product->id;
            $item = FlashSaleItem::findActiveFor($product->id, null);

            return $item === null || (float) $item->sale_price >= (float) $product->price
                ? $this->say('flash_end_none', ['name' => $product->name])
                : $this->say('flash_end', ['name' => $product->name, 'sale' => $this->responses->money((float) $item->sale_price), 'when' => $when($item->flashSale->ends_at), 'left' => $left($item->flashSale->ends_at)]);
        }

        $items = array_values(array_filter(
            $this->tools->getCurrentOffers()['flash_sale_items'] ?? [],
            fn (array $item): bool => (float) $item['sale_price'] < (float) $item['original_price'],
        ));

        if ($items === []) {
            return $this->say('no_offers');
        }

        $lines = [$this->say('flash_end_all')];

        foreach ($items as $item) {
            $end = Carbon::parse($item['ends_at'], config('app.timezone'));
            $lines[] = '- '.$this->say('flash_end_line', ['name' => $item['product_name'], 'when' => $when($end), 'left' => $left($end)]);
        }

        return implode("\n", $lines);
    }

    private function blog(string $text): string
    {
        $terms = array_values(array_diff($this->catalog->terms($text), ['blog', 'blogs', 'article', 'articles', 'ব্লগ']));
        $result = $this->tools->searchBlogPosts(implode(' ', $terms));

        return $result['found'] ? $this->links(array_map(
            fn (array $post): array => ['name' => $post['title'], 'url' => $post['url']],
            $result['posts'],
        )) : $this->say('blog_none');
    }

    // ------------------------------------------------------- shop information

    private function shipping(string $text): string
    {
        if (($free = $this->productFreeDelivery($text)) !== null) {
            return $free;
        }

        $districts = [];

        foreach (BangladeshDistricts::ALL as $name) {
            if ($this->mentions($text, $name)) {
                $districts[$name] = true;
            }
        }

        foreach (InternalAiLexicon::DISTRICT_ALIASES as $alias => $name) {
            if (str_contains($text, $this->language->normalize($alias))) {
                $districts[$name] = true;
            }
        }

        // "outside Dhaka", "ঢাকার বাইরে", "dhakar baire" name the other rate, not the city. Banglish
        // attaches endings to the city's name ("dhakar", "dhakay"), which the district match above misses.
        $dhaka = '(?:dhaka|ঢাকা)(?:r|y|te|e|র|য়|তে|ে)?';
        $outsideDhaka = preg_match('/\b(?:outside|out of|beyond|other than|except|not in|not inside)\s+(?:of\s+)?(?:the\s+)?'.$dhaka.'(?![a-z])|'.$dhaka.'\s*(?:city\s*)?(?:-?\s*)?(?:er\s+|এর\s+)?(?:baire|বাইরে|bahire)/u', $text) === 1;
        $insideDhaka = ! $outsideDhaka && preg_match('/\b(?:inside|within|in side)\s+(?:of\s+)?(?:the\s+)?'.$dhaka.'(?![a-z])|'.$dhaka.'\s*(?:city\s*)?(?:er\s+|এর\s+)?(?:vitore|bhitore|bhetore|ভিতরে|ভেতরে)/u', $text) === 1;
        $others = array_values(array_diff(array_keys($districts), ['Dhaka']));
        $district = $others !== [] ? end($others) : (isset($districts['Dhaka']) ? 'Dhaka' : null);

        $inside = $this->tools->estimateShippingCost('Dhaka', true);
        $outside = $this->tools->estimateShippingCost('Dhaka', false);

        // The rate comes only from the shop's configured rates; a place that cannot be placed inside or
        // outside the city gets both rates, never a guess.
        if ($district !== null && $district !== 'Dhaka') {
            $reply = $this->say('ship_one', ['district' => $district, 'cost' => $this->responses->money($outside['shipping_cost'])]);
        } elseif ($outsideDhaka) {
            $reply = $this->say('ship_outside_dhaka', ['cost' => $this->responses->money($outside['shipping_cost'])]);
        } elseif ($insideDhaka) {
            $reply = $this->say('ship_inside_dhaka', ['cost' => $this->responses->money($inside['shipping_cost'])]);
        } else {
            $reply = $this->say('ship_both', ['inside' => $this->responses->money($inside['shipping_cost']), 'outside' => $this->responses->money($outside['shipping_cost'])]);
        }

        $asksFree = InternalAiText::has($text, ['free', 'ফ্রি', 'sri']) || preg_match('/\bfree\b|ফ্রি/u', $text) === 1;
        $reply .= "\n".($inside['free_delivery_threshold'] !== null
            ? $this->say('ship_free', ['amount' => $this->responses->money($inside['free_delivery_threshold'])])
            : $this->say($asksFree ? 'ship_free_none' : 'ship_note'));

        if (preg_match('/how long|how many days|when|time|কত ?দিন|কতদিন|কবে|সময়|kotodin|koto din|kobe/u', $text) === 1) {
            $reply .= "\n".$this->say('ship_time', ['url' => route('shipping-policy')]);
        }

        return $reply;
    }

    /**
     * "Does this product have free delivery?" / "which products have free delivery?".
     * Mirrors ShippingCostCalculator: a product's own flag (with its minimum quantity)
     * only helps when every item in the order qualifies, and an order over the
     * announcement-bar amount ships free regardless. Never a promise.
     */
    private function productFreeDelivery(string $text): ?string
    {
        if (preg_match('/\bfree\b|ফ্রি|\bfri\b/u', $text) !== 1) {
            return null;
        }

        $asksList = preg_match('/\b(which|what|list|kon|konta|kon kon|show|dekhan|dekhao)\b|কোন|কোনগুলো|কোনটা|তালিকা/u', $text) === 1
            && preg_match('/products?|পণ্য|পণ্যে|প্রোডাক্ট|item/u', $text) === 1;

        if ($asksList) {
            $products = Product::query()->visible()->where('free_delivery', true)->orderByDesc('stock_quantity')->limit(5)->get();

            if ($products->isEmpty()) {
                return $this->say('free_list_none');
            }

            return $this->say('free_list')."\n".$this->listProducts($products->values())."\n".$this->say('free_rule');
        }

        $stripped = preg_replace('/\b(free|delivery|shipping|charge|is|does|have|has|there|any|for|this|these|product|products|ache|achhe|kina|tar|eta|ei|er|e)\b|ফ্রি|ডেলিভারি|শিপিং|চার্জ|এই|পণ্যে|পণ্য|আছে|কি|কী/u', ' ', $text) ?? $text;
        $found = $this->resolve($stripped);

        if ($found['product'] === null) {
            return null;
        }

        $product = $found['product'];
        $this->state['focus'] = $product->id;
        $threshold = $this->tools->estimateShippingCost('Dhaka', false)['free_delivery_threshold'] ?? null;

        if (! $product->free_delivery) {
            return $this->say('free_no', ['name' => $product->name])
                .($threshold !== null ? ' '.$this->say('ship_free', ['amount' => $this->responses->money((float) $threshold)]) : '')
                .' '.$this->say('free_rule');
        }

        return $this->say('free_yes', [
            'name' => $product->name,
            'min' => $product->free_delivery_min_qty !== null ? $this->say('free_min', ['n' => $product->free_delivery_min_qty]) : '',
        ]);
    }

    private function payment(): string
    {
        return $this->say('payment', [
            'mobile' => $this->say(SmsForwarderHeartbeat::isDown() ? 'payment_mobile_down' : 'payment_mobile'),
        ]);
    }

    private function policy(string $topic, string $text): string
    {
        $result = $this->tools->getStorePolicy($topic);
        $lines = [];

        $enforced = ReturnRequestService::ELIGIBILITY_WINDOW_DAYS;
        $window = $result['found'] && $topic === 'returns' ? $this->business->compareReturnWindow($result['content'], $enforced) : null;

        // The published wording and the rule applied to a return request are separate sources.
        // When they disagree, neither is promised: the customer is told to confirm.
        if ($window !== null && $window['status'] === 'conflict') {
            $unit = match ($this->lang) {
                InternalAiLanguage::EN => ' days',
                InternalAiLanguage::BN => ' দিন',
                default => ' din',
            };

            return $this->say('return_conflict', ['page' => implode(' / ', $window['days']).$unit, 'days' => $enforced])."\n"
                .$this->say('policy_link', ['title' => $result['title'], 'url' => $result['url']]);
        }

        if ($topic === 'returns') {
            $lines[] = $this->say('return_window', ['days' => $enforced]);
        }

        if (! $result['found']) {
            $lines[] = $this->say('policy_missing');

            return implode("\n", $lines);
        }

        $link = ['title' => $result['title'], 'url' => $result['url']];

        // A page written in English can't be translated here.
        if ($this->lang !== InternalAiLanguage::EN && preg_match('/\p{Bengali}/u', $result['content']) !== 1) {
            $lines[] = $this->say('policy_english', $link);
        } else {
            $lines[] = $this->excerpt($result['content'], $this->catalog->terms($text), 500);
            $lines[] = $this->say('policy_link', $link);
        }

        return implode("\n", array_filter($lines));
    }

    private function contact(string $introduction): string
    {
        return implode("\n", [$this->say($introduction), ...$this->contactLinks()]);
    }

    /** @return list<string> WhatsApp, Messenger and contact-page links, from the CMS. */
    private function contactLinks(): array
    {
        $settings = Setting::whereIn('key', ['whatsapp_number', 'messenger_link'])->get()->keyBy('key');
        $lines = [];
        $whatsapp = preg_replace('/\D/', '', (string) $settings->get('whatsapp_number')?->value);
        $messenger = (string) $settings->get('messenger_link')?->value;

        if ($whatsapp !== '') {
            $lines[] = "- [WhatsApp](https://wa.me/{$whatsapp})";
        }

        if ($messenger !== '') {
            $lines[] = '- [Messenger]('.(preg_match('#^https?://#', $messenger) === 1 ? $messenger : 'https://m.me/'.$messenger).')';
        }

        $lines[] = "- [{$this->say('contact_page')}](".route('contact').')';

        return $lines;
    }

    /**
     * Contact details the admin saved and allowed to be public. A detail that
     * is not saved is said to be missing; it is never filled in.
     */
    private function contactInfo(string $text): string
    {
        $asks = [
            'phone' => '/phone|number|mobile|hotline|call|ফোন|নম্বর|মোবাইল|হটলাইন|nombor/u',
            'email' => '/e-?mail|ইমেইল|ইমেল|মেইল/u',
            'address' => '/address|location|\bwhere\b|\bshop\b|\bstore\b|showroom|thikana|ঠিকানা|কোথায়|দোকান|dokan|\boffice\b|অফিস/u',
            'hours' => '/hours|timing|\btime\b|\bopen\b|khola|সময়|কখন|খোলা|আওয়ার/u',
            'legal_name' => '/company name|business name|brand name|shop name|store name|legal|registered|কোম্পানির নাম|ব্যবসার নাম|(দোকানের|দোকান|প্রতিষ্ঠানের) নাম|\b(shop|store|dokan|dokaner) (er )?(name|nam|naam)\b/u',
            'licence' => '/licen[cs]e|লাইসেন্স/u',
        ];
        $wanted = array_keys(array_filter($asks, fn (string $pattern): bool => preg_match($pattern, $this->rawMessage.' '.$text) === 1));
        // "দোকানের নাম" asks for the name, not where the shop is.
        if (in_array('legal_name', $wanted, true) && preg_match('/address|location|thikana|ঠিকানা|কোথায়|kothay|\bwhere\b/u', $this->rawMessage.' '.$text) !== 1) {
            $wanted = array_values(array_diff($wanted, ['address']));
        }

        // A bare "number" next to an email word is about the email, not a phone.
        $about = ['phone' => 'phone number', 'email' => 'email address', 'address' => 'address', 'hours' => 'support hours', 'legal_name' => 'business name', 'licence' => 'licence'];
        $whatsapp = preg_match('/whatsapp|messenger|হোয়াটসঅ্যাপ/u', $text) === 1;

        $generic = $wanted === [] && ! $whatsapp;

        // "licence number" or "email number" is about that, not a phone.
        if (array_intersect(['email', 'licence', 'legal_name'], $wanted) !== [] && in_array('phone', $wanted, true) && preg_match('/phone|ফোন|mobile|মোবাইল|hotline/u', $this->rawMessage.' '.$text) !== 1) {
            $wanted = array_values(array_diff($wanted, ['phone']));
        }

        if ($generic) {
            $wanted = ['phone', 'email', 'address', 'hours'];
        }

        $values = $this->business->contact();
        $lines = [];
        $missing = [];
        $withheld = false;

        foreach ($wanted as $field) {
            if ($this->business->isWithheld($field)) {
                $withheld = true;

                continue;
            }

            $key = ['phone' => 'contact_phone', 'email' => 'contact_email', 'address' => 'contact_address', 'hours' => 'contact_hours', 'legal_name' => 'contact_legal', 'licence' => 'contact_licence'][$field];

            if ($values[$field] !== null) {
                $lines[] = $this->say($key, ['value' => $values[$field]]);
            } else {
                $missing[] = $about[$field];
            }
        }

        if ($whatsapp) {
            return implode("\n", [$this->say('contact_lead'), ...$this->contactLinks()]);
        }

        if ($missing !== [] && (! $generic || $lines === [])) {
            $lines[] = $this->say('store_info');
        }

        if ($withheld) {
            $lines[] = $this->say('contact_withheld');
        }

        if ($missing !== [] || $withheld || $generic) {
            array_push($lines, ...$this->contactLinks());
        }

        return implode("\n", $lines);
    }

    /** The About page, quoted only from text the admin saved. */
    private function aboutUs(): string
    {
        $about = $this->business->about();

        if ($about === null) {
            return $this->say('about_none')."\n".$this->say('about_link', ['url' => route('about')]);
        }

        // Admin text cannot be translated here, exactly like a policy page.
        $english = implode(' ', [$about['intro'], $about['mission']]);

        if ($this->lang !== InternalAiLanguage::EN && preg_match('/\p{Bengali}/u', $english) !== 1) {
            return $this->say('policy_english', ['title' => 'About us', 'url' => route('about')]);
        }

        $lines = [$this->say('about_intro')];

        foreach (array_filter([$about['intro'], $about['mission']]) as $paragraph) {
            $lines[] = $paragraph;
        }

        foreach ([...$about['values'], ...$about['stats']] as $item) {
            $lines[] = '- '.$item;
        }

        $lines[] = $this->say('about_link', ['url' => route('about')]);

        return implode("\n", $lines);
    }

    // ------------------------------------------------------------------ orders

    private function orderStatus(string $text): string
    {
        $number = $this->orderNumber($text) ?? $this->state['order'] ?? null;
        $phone = preg_match('/(?<!\d)(?:\+?88)?01[3-9](?:[ -]?\d){8}(?!\d)/', $text, $match) === 1 ? BangladeshiPhone::normalize($match[0]) : null;

        if ($this->account !== null) {
            $result = $this->tools->lookupOrder($this->account, $this->orderNumber($text), null, null);

            return $result['found'] ? $this->orderText($result) : $this->say($this->orderNumber($text) === null ? 'orders_none' : 'order_not_found');
        }

        // Someone signed in whose account may not be used yet (unverified) cannot use the guest lookup to get around that.
        if ($this->visitor !== null) {
            return $this->needAccount();
        }

        if ($number === null) {
            $this->state['awaiting'] = ['intent' => 'order_status', 'text' => ''];

            return $this->say('order_need_number');
        }

        if ($phone === null) {
            // Only the number is remembered, never the contact details.
            $this->state['order'] = $number;
            $this->state['awaiting'] = ['intent' => 'order_status', 'text' => ''];

            return $this->say('order_need_contact');
        }

        unset($this->state['order']);

        return $this->guestLookup($number, $phone);
    }

    /**
     * A guest sees an order only when its number and the mobile number given at
     * checkout both match (the email is deliberately not accepted here). Compared in constant time, attempts are limited per
     * visitor, and every failure reads the same, so a number cannot be probed.
     */
    private function guestLookup(string $number, string $phone): string
    {
        // Per visitor address, and per order number so a spread-out guess is stopped too. A new session does not reset either.
        $keys = ['ai-guest-track:ip:'.sha1((string) request()->ip()) => 6, 'ai-guest-track:order:'.sha1($number) => 15];

        foreach ($keys as $key => $limit) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                return $this->say('order_not_found');
            }
        }

        $order = Order::query()->where('order_number', $number)->first();
        $onFile = (string) ($order?->shipping_address['phone'] ?? '');
        $matches = $order !== null && $onFile !== '' && hash_equals(substr(BangladeshiPhone::normalize($onFile), -10), substr(BangladeshiPhone::normalize($phone), -10));

        if (! $matches) {
            foreach (array_keys($keys) as $key) {
                RateLimiter::hit($key, 900);
            }

            return $this->say('order_not_found');
        }

        $result = $this->tools->lookupOrder(null, $number, null, $phone);

        return $result['found'] ? $this->orderText($result) : $this->say('order_not_found');
    }

    private function listOrders(): string
    {
        if ($this->account === null) {
            return $this->needAccount();
        }

        $result = $this->tools->listMyOrders($this->account);

        if (! $result['found']) {
            return $this->say('orders_none');
        }

        return $this->say('orders_head')."\n".implode("\n", array_map(
            fn (array $order): string => "- {$order['order_number']}: ".$this->responses->status($order['status'], $this->lang)
                .' · ৳'.$this->responses->money($order['total'])." · {$order['placed_at']}",
            array_slice($result['orders'], 0, 5),
        ));
    }

    private function accountInfo(): string
    {
        if ($this->account === null) {
            return $this->needAccount();
        }

        $result = $this->tools->getAccountInfo($this->account);

        return $this->say('account', ['points' => $result['points_balance'], 'code' => $result['referral_code'] ?? '—']);
    }

    private function addresses(): string
    {
        if ($this->account === null) {
            return $this->needAccount();
        }

        $result = $this->tools->listSavedAddresses($this->account);

        return $result['found']
            ? $this->say('addresses_head')."\n".implode("\n", array_map(
                fn (array $address): string => "- {$address['label']}: {$address['name']}, {$address['address_line1']}, {$address['city']}",
                $result['addresses'],
            ))
            : $this->say('addresses_none');
    }

    // ----------------------------------------------------------------- helpers

    /**
     * Which product a question is about (changes use target() instead).
     *
     * @return array{product: ?Product, choices: Collection<int, Product>}
     */
    private function resolve(string $text): array
    {
        $none = ['product' => null, 'choices' => collect()];

        if ($this->chosenProductId !== null) {
            return ['product' => $this->catalog->visible($this->chosenProductId), 'choices' => collect()];
        }

        foreach (self::ORDINALS as $index => $pattern) {
            if (preg_match($pattern, $text) === 1 && isset($this->state['products'][$index])) {
                return ['product' => $this->catalog->visible($this->state['products'][$index]), 'choices' => collect()];
            }

            // "the second one" when fewer were shown: say what was shown, don't guess.
            if (preg_match($pattern, $text) === 1 && ($this->state['products'] ?? []) !== []) {
                return ['product' => null, 'choices' => $this->catalog->visibleMany($this->state['products'])];
            }
        }

        $terms = $this->catalog->terms($text);
        $focus = isset($this->state['focus']) ? $this->catalog->visible($this->state['focus']) : null;
        $hits = $this->catalog->search($text, $terms);

        if ($hits->isEmpty()) {
            if ($focus === null) {
                return $none;
            }

            $options = $this->catalog->variants($focus, $this->language->withEnglishColours($text))['mentioned'];
            $aboutFocus = $terms === [] || preg_match(self::PRONOUN, $text) === 1 || ($options !== [] && array_diff($terms, $options) === []);

            return ['product' => $aboutFocus ? $focus : null, 'choices' => collect()];
        }

        $best = $hits->first();

        if (! $best['exact']) {
            $top = $hits->where('matched', $best['matched']);

            if ($top->count() > 1) {
                // "and the pro?": among equal matches, the one in the line of the product in view.
                $inLine = $focus === null ? collect() : $top->filter(fn (array $hit): bool => $this->sameLine($focus, $hit['product']))->values();

                if ($inLine->count() === 1) {
                    return ['product' => $inLine->first()['product'], 'choices' => collect()];
                }

                return ['product' => null, 'choices' => ($inLine->count() > 1 ? $inLine : $top)->pluck('product')->take(5)->values()];
            }
        }

        return ['product' => $best['product'], 'choices' => collect()];
    }

    /** @param  Collection<int, Product>  $choices */
    private function askWhich(Collection $choices, string $intent, string $text): string
    {
        $list = $this->listProducts($choices);
        $this->state['awaiting'] = ['intent' => $intent, 'text' => $text, 'choices' => $this->state['products']];

        return $this->say('which')."\n".$list;
    }

    /** @param  list<int>  $choices */
    private function pickChoice(array $choices, string $reply): ?int
    {
        foreach (self::ORDINALS as $index => $pattern) {
            if (preg_match($pattern, $reply) === 1 && isset($choices[$index])) {
                return $choices[$index];
            }
        }

        $terms = $this->catalog->terms($reply);
        $named = $this->catalog->visibleMany($choices)->filter(fn (Product $product): bool => $terms !== []
            && collect($terms)->every(fn (string $term): bool => str_contains(mb_strtolower($product->name), $term)));

        return $named->count() === 1 ? $named->first()->id : null;
    }

    private function quantityInCart(int $productId, ?int $variantId): int
    {
        return (int) CartItem::query()
            ->whereHas('cart', fn ($query) => $query->where('user_id', $this->account->id))
            ->where('product_id', $productId)
            ->where('variant_id', $variantId)
            ->whereNull('bundle_id')
            ->sum('quantity');
    }

    /** Whether $name appears in the message as a whole word or phrase. */
    private function mentions(string $text, string $name): bool
    {
        $name = $this->language->normalize($name);

        // A one or two letter name ("A") would match ordinary words; entities() applies the same rule.
        return mb_strlen($name) > 2 && preg_match('/(?<![\p{L}\p{N}])'.preg_quote($name, '/').'(?![a-z0-9])/u', $text) === 1;
    }

    /**
     * Whether a message asks for a category or brand: its whole name, or
     * nothing but words of its name ("toys" for "Toys & Games").
     */
    private function names(string $text, string $name): bool
    {
        if ($this->mentions($text, $name)) {
            return true;
        }

        $words = array_map(
            fn (string $word): string => Str::singular($word),
            preg_split('/[^\p{L}\p{M}\p{N}]+/u', $this->language->normalize($name), -1, PREG_SPLIT_NO_EMPTY) ?: [],
        );
        $terms = $this->catalog->terms($text);

        return $terms !== [] && collect($terms)->every(
            fn (string $term): bool => array_intersect(array_map(Str::singular(...), $this->language->productForms($term)), $words) !== [],
        );
    }

    private function orderNumber(string $text): ?string
    {
        return preg_match('/\bord-[a-z0-9-]{4,}/u', $text, $match) === 1 ? strtoupper(rtrim($match[0], '-')) : null;
    }

    private function needAccount(): string
    {
        if ($this->visitor !== null && ! $this->visitor->hasVerifiedEmail()) {
            return $this->say('verify', ['url' => route('verification.notice')]);
        }

        return $this->say('login', ['url' => route('login')]);
    }

    /** @param  array<string, mixed>  $result  AiAssistantTools::lookupOrder()'s payload. */
    private function orderText(array $result): string
    {
        $text = $this->say('order', [
            'number' => $result['order_number'],
            'status' => $this->responses->status($result['status'], $this->lang),
            'payment' => $this->responses->status($result['payment_status'], $this->lang),
            'date' => (string) $result['placed_at'],
            'total' => $this->responses->money($result['total']),
            'items' => collect($result['items'])->map(fn (array $item): string => "{$item['quantity']} × {$item['product_name']}")->implode(', '),
        ]);

        if ($result['courier'] !== null) {
            $text .= "\n".$this->say('order_courier', ['courier' => $result['courier']]);
        }

        if ($result['return_request_status'] !== null) {
            $text .= "\n".$this->say('order_return', ['status' => $this->responses->status($result['return_request_status'], $this->lang)]);
        }

        return $text;
    }

    /** @param  Collection<int, Product>  $products */
    private function listProducts(Collection $products): string
    {
        $this->state['products'] = $products->pluck('id')->values()->all();
        $products->count() > 1 ? $this->state['last_list'] = $this->state['products'] : $this->state['last_list'] = null;

        if ($products->count() === 1) {
            $this->state['focus'] = $products->first()->id;
        }

        return $products->values()->map(fn (Product $product, int $index): string => ($index + 1).'. '.$this->productLine([
            'name' => $product->name,
            'url' => route('product.show', $product->slug),
            'price' => (float) $product->price,
            'flash_sale_price' => $this->catalog->price($product) < (float) $product->price ? $this->catalog->price($product) : null,
            'in_stock' => $product->available_stock > 0,
            'stock_count' => $product->available_stock,
        ]))->implode("\n");
    }

    /** @param  list<array<string, mixed>>  $products  Product rows as AiAssistantTools returns them. */
    private function listToolProducts(array $products): string
    {
        $products = array_slice($products, 0, 5);
        $ids = Product::query()->whereIn('name', array_column($products, 'name'))->pluck('id', 'name');
        $this->state['products'] = array_values(array_filter(array_map(fn (array $row): ?int => $ids[$row['name']] ?? null, $products)));

        return implode("\n", array_map(
            fn (array $row, int $index): string => ($index + 1).'. '.$this->productLine($row),
            $products,
            array_keys($products),
        ));
    }

    /** @param  array<string, mixed>  $row */
    private function productLine(array $row): string
    {
        return "[{$row['name']}]({$row['url']}): ".$this->priceText($row).' · '.$this->stockText($row);
    }

    /** @param  array<string, mixed>  $row */
    private function priceText(array $row): string
    {
        return ($row['flash_sale_price'] ?? null) !== null
            ? '৳'.$this->responses->money((float) $row['flash_sale_price']).' ('.$this->say('flash').', ৳'.$this->responses->money((float) $row['price']).')'
            : '৳'.$this->responses->money((float) $row['price']);
    }

    /** @param  array<string, mixed>  $row */
    private function stockText(array $row): string
    {
        return $row['in_stock'] ? $this->say('in_stock', ['count' => (int) $row['stock_count']]) : $this->say('out_of_stock');
    }

    /** @param  array<string, mixed>  $attributes */
    private function optionLabel(array $attributes): string
    {
        return collect($attributes)
            ->map(fn (mixed $value, string $name): string => InternalAiProductFacts::safe($name, 60).': '.InternalAiProductFacts::safe($value, 80))
            ->filter(fn (string $label): bool => $label !== ': ' && ! str_starts_with($label, ':') && ! str_ends_with($label, ': '))
            ->implode(', ');
    }

    /** @param  list<array{name: string, url: string}>  $rows */
    private function links(array $rows): string
    {
        return implode("\n", array_map(fn (array $row): string => "- [{$row['name']}]({$row['url']})", array_slice($rows, 0, 12)));
    }

    /**
     * Up to three sentences of published text, preferring those that share
     * words with the question, in their original order.
     *
     * @param  list<string>  $terms
     */
    private function excerpt(string $content, array $terms, int $limit): string
    {
        $sentences = preg_split('/(?<=[.!?।])\s+|\R+/u', html_entity_decode($content), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $picked = collect($sentences)
            ->map(fn (string $sentence, int $index): array => [
                'index' => $index,
                'text' => trim($sentence),
                'score' => count(array_filter($terms, fn (string $term): bool => mb_stripos($sentence, $term) !== false)),
            ])
            // Headings come through as lines without end punctuation.
            ->filter(fn (array $sentence): bool => mb_strlen($sentence['text']) > 20 && preg_match('/[.!?।]$/u', $sentence['text']) === 1)
            ->sortBy([['score', 'desc'], ['index', 'asc']])
            ->take(3)
            ->sortBy('index')
            ->pluck('text')
            ->implode(' ');

        return mb_strlen($picked) > $limit ? mb_substr($picked, 0, $limit).'…' : $picked;
    }

    /** @param  array<string, string|int|float>  $values */
    private function say(string $key, array $values = []): string
    {
        $approved = $this->vocabulary->reply($key, $this->lang);

        // Saying the same sentence again uses another wording.
        $used = $this->state['said'][$key.$this->lang] ?? 0;

        return $approved ?? $this->responses->get($key, $this->lang, $values, $used);
    }
}
