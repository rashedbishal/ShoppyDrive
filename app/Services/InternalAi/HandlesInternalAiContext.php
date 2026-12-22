<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\ReturnRequestService;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Routing by confidence, several questions in one message, and follow-ups on
 * what was just shown ("the black one", "cheaper", "show more").
 */
trait HandlesInternalAiContext
{
    private const CONTEXT_SECONDS = 1800;

    /** Intents that may be answered together. */
    private const COMBINABLE = ['availability', 'shipping', 'return_policy', 'payment', 'offers', 'recommend', 'compare', 'order_status', 'list_orders', 'store_info', 'categories', 'reviews'];

    /** Words around a product name that don't make the match doubtful. */
    /** Words that carry the tone of a message and never name a product ("actually under 500"). */
    private const FILLER = ['actually', 'also', 'just', 'maybe', 'myself', 'yourself', 'something', 'anything', 'everything', 'really', 'well', 'okay', 'then', 'now', 'instead', 'rather', 'still', 'even', 'only', 'sure', 'sorry', 'wait', 'again', 'another', 'other', 'others', 'different', 'else', 'ones', 'those', 'these', 'them', 'there', 'here', 'thing', 'things', 'stuff', 'kindly', 'ahh', 'hmm', 'umm', 'yeah', 'yes', 'nope', 'lets', 'let', 'need', 'looking', 'like', 'would', 'could', 'should'];

    /** Wording that asks for the highest value, or the lowest, of a specification. */
    private const SPEC_UP = '/\b(?:best|better|longest|longer|highest|higher|most|more|max|maximum|largest|bigger|biggest|greater|greatest|beshi|besi|bhalo|valo|sera)\b|ভালো|বেশি|বেশী|সেরা/u';

    private const SPEC_UP_EXPLICIT = '/\b(?:longest|longer|highest|higher|most|more|max|maximum|largest|bigger|biggest|greater|greatest|beshi|besi)\b|বেশি|বেশী/u';

    private const SPEC_DOWN = '/\b(?:lowest|lower|least|less|shortest|shorter|smallest|smaller|lightest|lighter|min|minimum|kom)\b|কম|ছোট/u';

    private const CONVERSATIONAL = ['products', 'product', 'items', 'item', 'want', 'show', 'good', 'cheap', 'more', 'buy', 'it', 'gift', 'hello', 'thanks', 'price', 'bhai', 'apu', 'sir', 'please', 'ki', 'koto', 'available', 'ache', 'ase', 'একটা', 'একটি', 'ভাই', 'আপু', 'কি', 'কী', 'ta', 'ekta', 'kono', 'কোনো'];

    /** What was shown long ago is no longer "this one". */
    private function expireContext(): void
    {
        if (($this->state['at'] ?? now()->timestamp) < now()->timestamp - self::CONTEXT_SECONDS) {
            unset($this->state['focus'], $this->state['products'], $this->state['terms'], $this->state['filter'], $this->state['colour'], $this->state['asked'], $this->state['recent'], $this->state['last_list'], $this->state['order'], $this->state['purpose'], $this->state['recipient'], $this->state['last_intent']);
        }

        $this->state['at'] = now()->timestamp;
    }

    /**
     * A message that tells, rather than asks: it already happened ("I bought
     * a watch"), it did not ("kini nai"), it is put off ("maybe later") or it
     * depends on something ("if it is cheaper"). It is acknowledged and
     * nothing is looked up or changed. Null for anything that is a request.
     */
    private function notARequest(string $text, ?string $strict): ?string
    {
        // "Did you show me a watch?" asks about this chat, not the shop.
        if (preg_match('/\b(did|have) you (show|shown|send|sent|tell|told|give|gave)\b|dekhiy?e?chen?|দেখিয়েছ/u', $text) === 1) {
            $shown = $this->catalog->visibleMany($this->state['products'] ?? []);

            return $shown->isEmpty() ? $this->say('shown_none') : $this->say('shown_before')."\n".$this->listProducts($shown);
        }

        $analysis = $this->understanding->analyse($text);
        $mode = $analysis['mode'];

        if ($analysis['decision'] !== InternalAiDecision::ACKNOWLEDGE || ($analysis['primary'] === null && $strict !== null && ! in_array($strict, [...InternalAiUnderstanding::ACTION_INTENTS, 'availability', 'details', 'related', 'recommend'], true))) {
            return null;
        }

        if ($mode === 'conditional') {
            $found = $this->resolve($analysis['text']);

            return $found['product'] !== null
                ? $this->say('conditional_note')."\n".$this->productSummary($found['product'])
                : $this->say('conditional_note');
        }

        return $this->say(match ($mode) {
            'past' => 'past_note',
            'negation' => 'negation_note',
            default => 'later_note',
        });
    }

    /**
     * "the cheaper one", "the most expensive": a choice by price among what
     * was just shown. "Cheaper" compares two products; with more shown it is
     * unclear than which, so the customer is asked. "Cheapest" and "most
     * expensive" look across the whole search, not only the four shown.
     */
    private function relativeChoice(string $text): ?string
    {
        $shown = $this->state['products'] ?? [];
        $patterns = [
            'lowest' => '/\bcheapest\b|সবচেয়ে (সস্তা|কম দামি)|\b(shobcheye|sobcheye) (sasta|kom dami)\b/u',
            'highest' => '/\bmost expensive\b|সবচেয়ে দামি|\b(shobcheye|sobcheye) dami\b/u',
            'lower' => '/\bcheaper\b|সস্তাটা|সস্তা টা|\b(sasta|sosta) ?ta\b|কম দামিটা/u',
            'higher' => '/\bmore expensive\b|\bcostlier\b|\bdearer\b|দামিটা|দামি টা|\bdami ?ta\b/u',
        ];

        // "Which one is cheaper?" asks for the comparison, not for a choice.
        if (count($shown) < 2 || preg_match('/\b(which|konta|konti|kon)\b|কোনটা|কোনটি/u', $text) === 1) {
            return null;
        }

        foreach ($patterns as $kind => $pattern) {
            if (preg_match($pattern, $text) !== 1) {
                continue;
            }

            $rest = preg_replace($pattern, ' ', $text) ?? $text;

            if (array_diff($this->catalog->terms($rest), self::CONVERSATIONAL, ['one', 'ones', 'the', 'টা', 'টি', 'ta', 'ti', 'কোনটা', 'more', 'most']) !== []) {
                return null;
            }

            $low = in_array($kind, ['lowest', 'lower'], true);
            $products = $this->catalog->visibleMany($shown);

            if (in_array($kind, ['lowest', 'highest'], true) && isset($this->state['filter'])) {
                $filter = $this->state['filter'];
                $products = $this->catalog->suggestions('', $filter['terms'], $filter['max'], $filter['min'], 100, $filter['category'], $filter['brand'], (bool) ($filter['whole'] ?? false))['products'];
            } elseif (in_array($kind, ['lower', 'higher'], true) && $products->count() !== 2) {
                return $this->say('which')."\n".$this->listProducts($products);
            }

            $sorted = $products->sortBy(fn (Product $p): float => $this->catalog->price($p))->values();
            $pick = $low ? $sorted->first() : $sorted->last();

            if ($pick === null) {
                return null;
            }

            $this->state['products'] = [$pick->id];

            return $this->productSummary($pick);
        }

        return null;
    }

    /** The "how to do it yourself" sentence for each change, said when only a rewritten message reads as that change. */
    private function howTo(string $intent): string
    {
        return match ($intent) {
            'cancel_order' => $this->say('cancel_how', ['url' => route('account.orders')]),
            'return_request' => $this->say('return_how', ['url' => route('account.orders'), 'days' => (string) ReturnRequestService::ELIGIBILITY_WINDOW_DAYS]),
            'coupon' => $this->say('coupon_how', ['url' => route('cart.index')]),
            'wishlist' => $this->say('wishlist_how', ['url' => route('account.wishlist')]),
            'claim_bonus' => $this->say('bonus_how', ['url' => route('account.referral')]),
            default => $this->say('cart_how', ['url' => route('cart.index')]),
        };
    }

    /**
     * "toy chai na, bag dekhao": the part that says no is dropped and the rest
     * is answered. Null when nothing is negated or everything is.
     */
    private function withoutNegatedClauses(string $text): ?string
    {
        $clauses = preg_split('/\s*(?:,|;|\bbut\b|\bkintu\b|কিন্তু)\s*/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (count($clauses) < 2) {
            return null;
        }

        $kept = array_values(array_filter($clauses, fn (string $clause): bool => ! $this->detector->isNegated($clause)));

        return $kept === [] || count($kept) === count($clauses) ? null : implode(' ', $kept);
    }

    /** The customer's own wording, before vocabulary rewriting ("how long" must not become "size"). */
    private string $rawMessage = '';

    private function answerFreely(string $text): string
    {
        $this->rawMessage = $this->language->normalize($text);

        // The refusal also reads the corrected spelling: "track order of my frend" asks for someone else's order.
        if ($this->detector->isPrivacyProbe($text) || $this->detector->isPrivacyProbe($this->understanding->rewrite($text)['text'])) {
            $this->unknown->record($text, $this->lang, 'off_topic');

            return $this->say('refuse_private');
        }

        // A question word where the product's name belongs ("price of what") is not a name: ask which, and
        // never answer for the product on screen, since autocorrect may have swapped the word for another.
        if (preg_match('/\b(?:price|prices|cost|stock|details?|available|availability|dam|daam)\b.*\b(?:of|for|about)\s+(?:what|wat|wht|which)\s*[?!.]*$/u', $this->rawMessage) === 1) {
            return $this->say('which_product');
        }

        // A number of eight digits or more is not a budget, and is not guessed at.
        if (preg_match('/(?:under|below|within|budget|up ?to|less than|max(?:imum)?|বাজেট|moddhe|মধ্যে)\D{0,12}\d{8,}|\d{8,}\D{0,12}(?:taka|tk|টাকা|moddhe|মধ্যে|budget)/u', $text) === 1) {
            return $this->say('budget_range');
        }

        // "return gift ideas": a present for guests, not a return. Only ever removes the word that could start one.
        $text = preg_replace('/\breturn gifts?\b(?=\s+(?:for|ideas?|under|below|within|options?|suggestions?|price|ache|show|dekhao)\b)/u', 'gift', $text) ?? $text;
        $text = $this->withoutNegatedClauses($text) ?? $text;
        $analysis = $this->understanding->analyse($text);

        // "never mind", "থাক": the customer drops the subject. "No wait, under 1000" does not.
        if ($this->detector->isNo($text) && ! isset($analysis['entities']['max_price'], $analysis['entities']['min_price']) && array_diff(array_keys($analysis['entities']), ['quantities']) === []) {
            return $this->say('okay_no');
        }

        $intent = $analysis['primary'];
        $understood = $analysis['text'];
        $entities = $analysis['entities'];
        $this->optionText = $this->language->withEnglishColours($this->rawMessage.' '.$understood);

        if (($combined = $this->severalRequests($text)) !== null) {
            return $combined;
        }

        // Changes are read from the customer's own words only. A rewritten
        // message that merely looks like a command gets a question back.
        if (in_array($intent, InternalAiUnderstanding::ACTION_INTENTS, true)) {
            if (in_array($this->detector->detect($text), InternalAiUnderstanding::ACTION_INTENTS, true)) {
                return $this->handle($this->detector->detect($text), $text);
            }

            return $this->howTo((string) $intent);
        }

        // "size L", "red one price?", "in XL" about the product in view: its own variants, never another product.
        if (in_array($intent, [null, 'availability', 'details'], true) && $analysis['act'] !== 'refusal' && ($variantReply = $this->optionFollowUp($understood)) !== null) {
            return $variantReply;
        }

        if (in_array($intent, [null, 'availability', 'recommend', 'compare'], true) && ($choice = $this->orComparison($understood)) !== null) {
            return $choice;
        }

        if (($comparison = $this->compareRequest($text, $understood, $intent)) !== null) {
            return $comparison;
        }

        if (in_array($intent, [null, 'availability', 'details'], true) && ($base = $this->baseOfLine($understood)) !== null) {
            return $base;
        }

        // "premium speaker battery life": the product's own specification of that name comes first.
        if (in_array($intent, [null, 'availability', 'details'], true) && $analysis['act'] !== 'refusal' && ($specification = $this->specificationAnswer($text, $understood)) !== null) {
            return $specification;
        }

        // The same question across several products ("which speaker has the best battery backup?", "its warranty" with two shown).
        if (in_array($intent, [null, 'availability', 'details', 'recommend'], true) && $analysis['act'] !== 'refusal' && ($across = $this->specificationAcrossProducts($text, $understood)) !== null) {
            return $across;
        }

        // Questions about what a listing says, and requests for a kind of feature ("rechargeable", "waterproof").
        $aboutNamedProduct = $this->storeQuestionAboutProduct($intent, $text, $understood);
        $aboutProductInView = $aboutNamedProduct || (in_array($intent, ['faq', 'store_info'], true) && isset($this->state['focus']) && preg_match(self::PRONOUN, $text) === 1);

        if ((in_array($intent, [null, 'availability', 'details', 'recommend'], true) || $aboutProductInView) && ($listing = $this->listingAnswer($text, $understood, $analysis, $aboutNamedProduct)) !== null) {
            return $listing;
        }

        // "light" or "charge" with nothing else to go on: ask which meaning, never guess.
        if (in_array($intent, [null, 'availability', 'details'], true) && isset($analysis['signals']['ambiguous'])
            && ($question = $this->understanding->clarification((string) $analysis['signals']['ambiguous'], $this->lang)) !== null) {
            $this->unknown->record($text, $this->lang, 'low_confidence');

            return $question;
        }

        if (in_array($intent, [null, 'availability', 'recommend', 'details'], true) && ($relative = $this->relativeChoice($text)) !== null) {
            return $relative;
        }

        if ($analysis['act'] !== 'refusal' && ($followUp = $this->followUp($understood, $intent, $entities)) !== null) {
            return $followUp;
        }

        // "and for outside Dhaka?" after a delivery question.
        if ($intent === null && ($this->state['last_intent'] ?? null) === 'shipping'
            && (isset($entities['district']) || InternalAiText::has($understood, ['outside', 'inside', 'dhaka', 'বাইরে', 'ভিতরে', 'baire', 'vitore', 'bhitore']))) {
            $intent = 'shipping';
        }

        // "size 41?" or "in white?" about the product being discussed.
        if ($intent === null && isset($this->state['focus']) && ($focus = $this->catalog->visible((int) $this->state['focus'])) !== null
            && $this->catalog->variants($focus, $this->language->withEnglishColours($understood))['mentioned'] !== []) {
            return $this->productSummary($focus);
        }

        // "the black one" with nothing shown yet: name the products that are black.
        if (($colourOnly = $this->colourWithoutContext($understood)) !== null) {
            return $colourOnly;
        }

        // "I want to buy TEST Q": the customer typed one product's whole name, so that product is the answer, not a list of its neighbours.
        if (in_array($intent, [null, 'recommend'], true) && $analysis['act'] !== 'refusal' && InternalAiText::has($understood, ['buy', 'want'])
            && ($named = $this->wholeNameOnly($understood, $entities)) !== null) {
            // Remembered like a list is, so "under 600" next still means this product's line.
            $this->state['filter'] = ['terms' => array_values(array_diff($this->catalog->terms($understood), self::CONVERSATIONAL)), 'min' => null, 'max' => null, 'category' => null, 'brand' => null, 'whole' => false, 'seen' => [$named->id]];

            return $this->productSummary($named);
        }

        // "Something for my brother": a gift request, not a product name.
        if (isset($entities['recipient']) && in_array($intent, [null, 'availability', 'recommend'], true)
            && $this->catalog->search($understood, array_values(array_diff($this->catalog->terms($understood), self::CONVERSATIONAL)))->isEmpty()) {
            $this->state['recipient'] = $entities['recipient'];
            $this->state['purpose'] = 'gift';
            $intent = 'recommend';
        }

        // A budget on its own ("500 takar moddhe", or "1000" after being asked).
        if (in_array($intent, [null, 'availability'], true) && (isset($entities['min_price']) || isset($entities['max_price']))) {
            $intent = 'recommend';
        }

        if ($this->detector->isOutOfDomain($understood) || $this->detector->isMarketQuestion($this->rawMessage)) {
            // A product can be called "Toy Story": only refuse when the
            // message names nothing the shop sells.
            $hit = $this->catalog->search($understood, $this->catalog->terms($understood))->first();

            if ($hit === null || (! $hit['exact'] && $hit['matched'] < 2)) {
                $this->unknown->record($text, $this->lang, 'off_topic');

                return $this->say('refuse');
            }
        }

        // "ঘড়ি কিনতে চাই না": a refusal is not a request to show products.
        if ($analysis['act'] === 'refusal' && InternalAiText::has($understood, ['want', 'buy', 'show'])
            && ! InternalAiText::has($understood, ['instead', 'but', 'tobe', 'kintu', 'however'])) {
            return $this->say('okay_no');
        }

        // "পণ্য দেখান": a request to browse, not a product to look up.
        if ($intent === null && $analysis['act'] !== 'refusal' && ($browse = $this->browse($understood)) !== null) {
            return $browse;
        }

        // "show" or "দেখাও" alone: ask what to show rather than give up.
        if ($intent === null && $analysis['act'] !== 'refusal' && InternalAiText::has($understood, ['show', 'want', 'buy', 'more'])
            && array_diff($this->catalog->terms($understood), self::CONVERSATIONAL) === [] && ! isset($this->state['focus'])) {
            return $this->say('what_show');
        }

        // "পাওয়া যাবে?" with no product named and none being discussed.
        if ($intent === null && $analysis['act'] !== 'refusal' && InternalAiText::has($understood, ['পাওয়া', 'যাবে', 'available', 'ache', 'আছে', 'ase'])
            && array_diff($this->catalog->terms($understood), self::CONVERSATIONAL) === [] && ! isset($this->state['focus'])) {
            return $this->say('which_product');
        }

        // "I want a laptop" when nothing of the kind is sold.
        if ($intent === null && in_array($analysis['act'], ['statement', 'command'], true) && InternalAiText::has($understood, ['want', 'show', 'buy'])) {
            $terms = array_values(array_diff($this->catalog->terms($understood), self::CONVERSATIONAL));

            if ($terms !== [] && $this->catalog->search($understood, $terms)->isEmpty() && ! isset($entities['category'], $entities['brand'])
                && ! isset($entities['recipient']) && ! InternalAiText::has($understood, ['gift'])) {
                $this->unknown->record($text, $this->lang, 'product_not_found');

                return $this->say('unavailable_product', ['words' => implode(' ', $this->typedUnmatchedWords($terms))]);
            }
        }

        // Products found, but a word the customer used fits none of them.
        $doubt = in_array($intent, [null, 'availability'], true) ? $this->doubtfulMatch($understood) : null;

        if ($doubt !== null) {
            $this->unknown->record($text, $this->lang, 'low_confidence');

            // "xl tshirt": the only word that fits nothing is a size or colour the product does not come in.
            if ($this->unmatchedWords !== [] && array_filter($this->unmatchedWords, fn (string $word): bool => ! $this->language->isOption($word)) === []
                && $doubt->first()->variants->isNotEmpty()) {
                return $this->productSummary($doubt->first());
            }

            // Say which word matched nothing, so other products are not offered as if they were it.
            return ($this->unmatchedWords !== [] ? $this->say('no_match_picks', ['words' => implode(' ', $this->typedUnmatchedWords())]) : $this->say('did_you_mean'))
                ."\n".$this->listProducts($doubt);
        }

        // Little to go on, and what there is was guessed at: ask rather than answer.
        if ($analysis['decision'] === InternalAiDecision::CLARIFY && $intent === 'recommend' && ! isset($entities['category'], $entities['brand'])) {
            $this->unknown->record($text, $this->lang, 'low_confidence');

            return $this->say('what_show');
        }

        $reply = $this->handle($intent, $understood);

        // A misspelling read as a general kind of product ("umbrela" as an accessory) that matched no
        // product name is only a suggestion; it is not offered as what the customer asked for.
        $found = $this->say('found');

        if ($analysis['corrected'] !== [] && str_starts_with($reply, $found."\n")
            && (($nameHit = $this->catalog->search($understood, $this->catalog->terms($understood))->first()) === null || ($nameHit['listing'] ?? false))) {
            $this->unknown->record($text, $this->lang, 'low_confidence');
            $reply = $this->say('no_match_picks', ['words' => implode(' ', array_keys($analysis['corrected']))]).mb_substr($reply, mb_strlen($found));
        }

        foreach (['not_understood' => 'not_understood', 'no_products' => 'product_not_found'] as $key => $reason) {
            if ($reply === $this->say($key)) {
                $this->unknown->record($text, $this->lang, $reason);
            }
        }

        return $reply;
    }

    /**
     * A message made only of options ("size L", "the red one", "in XL") answers for the
     * product in view, whatever else those letters could match elsewhere.
     */
    private function optionFollowUp(string $understood): ?string
    {
        $focus = isset($this->state['focus']) ? $this->catalog->visible((int) $this->state['focus']) : null;

        if ($focus === null || $focus->variants->isEmpty()) {
            return null;
        }

        $asked = $this->askedOptions($focus);

        // A colour the product lacks ("the green one") is answered by the colour follow-up.
        if ($asked['by'] === [] && ! $asked['sizeMissing']) {
            return null;
        }

        $own = InternalAiText::tokens($this->language->normalize($focus->name));
        $rest = array_diff(
            $this->catalog->terms($understood),
            $own,
            self::CONVERSATIONAL,
            ['size', 'color', 'colour', 'one', 'ones', 'টা', 'টি', 'is', 'it', 'its'],
            array_filter(InternalAiText::tokens($this->optionText), fn (string $token): bool => $this->language->isOption($token)),
        );

        return $rest === [] ? $this->productSummary($focus) : null;
    }

    private const COMPARE_ASK = '/\bwhich (one |product |model )?(is|are|would be|will be|should i (buy|choose|pick|get|take))?\s*(better|best|good|worth)\b|\bwhich (one )?(is )?(the )?(better|best)\b|\bbetter (one|option|choice)\b|\bwhat(\'s| is) the difference\b|\b(any )?differences?\b|\bhow (do|are|is) (they|these|those|the two|it) (differ|different)\b|কোনটা (ভালো|ভাল|সেরা)|কোনটি (ভালো|ভাল|সেরা)|পার্থক্য|\bkon ?ta (bhalo|valo|better|best)\b|\bkonta (bhalo|valo)\b|\bpar?thokko\b|\bpoartokko\b/u';

    /**
     * Whether two products belong to one line ("Nova Earbuds" and "Nova Earbuds Pro"): the shorter
     * name is the start of the longer one, or both begin with the same two words. One shared first
     * word is not enough: a shop may start every name with the same word.
     */
    private function sameLine(Product $a, Product $b): bool
    {
        if ($a->id === $b->id) {
            return false;
        }

        $first = InternalAiText::tokens($this->language->normalize($a->name));
        $second = InternalAiText::tokens($this->language->normalize($b->name));

        if ($first === [] || $second === []) {
            return false;
        }

        $shorter = count($first) <= count($second) ? $first : $second;
        $longer = $shorter === $first ? $second : $first;

        if (array_slice($longer, 0, count($shorter)) === $shorter) {
            return true;
        }

        return count($first) >= 2 && count($second) >= 2 && array_slice($first, 0, 2) === array_slice($second, 0, 2);
    }

    /** @return Collection<int, Product> The product and the visible products of its line, the product first. */
    private function lineOf(Product $product): Collection
    {
        $first = InternalAiText::tokens($this->language->normalize($product->name))[0] ?? '';

        if ($first === '') {
            return collect([$product]);
        }

        $related = Product::query()->visible()->with('variants')->where('id', '!=', $product->id)
            ->where('name', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], $first).'%')->orderByRaw('LENGTH(name)')->orderBy('id')->limit(60)->get()
            ->filter(fn (Product $other): bool => $this->sameLine($product, $other))->values();

        return collect([$product])->concat($related)->values();
    }

    /**
     * The products "which one is better?" is about: the short list just shown, or the product
     * in view with the rest of its line, or the two viewed last when they belong together.
     *
     * @return array{compare?: Collection<int, Product>, ask?: Collection<int, Product>}
     */
    private function comparisonContext(): array
    {
        $listed = $this->catalog->visibleMany(array_values((array) ($this->state['last_list'] ?? [])));

        if ($listed->count() >= 2 && $listed->count() <= 3) {
            return ['compare' => $listed];
        }

        $recent = $this->catalog->visibleMany(array_values((array) ($this->state['recent'] ?? [])));

        // The two products viewed last, when they belong together ("TEST Buds", then "TEST Buds Pro").
        if ($recent->count() >= 2 && $this->sameLine($recent[0], $recent[1])) {
            return ['compare' => $recent->take(2)->values()];
        }

        $focus = isset($this->state['focus']) ? $this->catalog->visible((int) $this->state['focus']) : null;

        if ($focus !== null && ($line = $this->lineOf($focus))->count() >= 2) {
            return ['compare' => $line->take(3)->values()];
        }

        if ($listed->count() > 3) {
            return ['ask' => $listed->take(5)->values()];
        }

        return $recent->count() >= 2 ? ['ask' => $recent->take(4)->values()] : [];
    }

    private function compareFromContext(): ?string
    {
        $context = $this->comparisonContext();

        if (isset($context['compare'])) {
            return $this->compareFacts($context['compare']);
        }

        return isset($context['ask']) ? $this->say('compare_which')."\n".$this->listProducts($context['ask']) : null;
    }

    /**
     * What the listings say differently about these products: price, stock and the
     * specifications that differ. Facts only; nothing here picks a winner.
     *
     * @param  Collection<int, Product>  $products
     */
    private function compareFacts(Collection $products): string
    {
        $blocks = $products->map(fn (Product $product): string => $this->productSummary($product))->implode("\n\n");
        $name = fn (Product $product): string => InternalAiProductFacts::safe($product->name, 80);
        $lines = [];

        $prices = $products->map(fn (Product $product): float => $this->catalog->price($product));

        if ($prices->unique()->count() > 1) {
            $lines[] = '- '.$this->say('compare_price').': '.$products->map(fn (Product $product, int $index): string => $name($product).' ৳'.$this->responses->money($prices[$index]))->implode('; ');
        }

        $stock = $products->map(fn (Product $product): bool => $product->available_stock > 0);

        if ($stock->unique()->count() > 1) {
            $lines[] = '- '.$this->say('compare_stock').': '.$products->map(fn (Product $product, int $index): string => $name($product).' '.($stock[$index] ? $this->say('in_stock', ['count' => $product->available_stock]) : $this->say('out_of_stock')))->implode('; ');
        }

        $rows = $products->map(function (Product $product): array {
            $own = [];

            foreach ((array) $product->specifications as $row) {
                if (is_array($row) && filled($row['key'] ?? null) && filled($row['value'] ?? null)) {
                    $own[mb_strtolower(trim((string) $row['key']))] = ['label' => InternalAiProductFacts::safe($row['key'], 60), 'value' => InternalAiProductFacts::safe($row['value'], 120)];
                }
            }

            return $own;
        });

        foreach ($rows->flatMap(fn (array $own): array => array_keys($own))->unique() as $key) {
            $values = $rows->map(fn (array $own): string => isset($own[$key]) ? $own[$key]['value'] : $this->say('compare_not_listed'));

            if ($values->map(fn (string $value): string => mb_strtolower($value))->unique()->count() > 1) {
                $label = $rows->map(fn (array $own): ?string => $own[$key]['label'] ?? null)->filter()->first();
                $lines[] = '- '.$label.': '.$products->map(fn (Product $product, int $index): string => $name($product).' — '.$values[$index])->implode('; ');
            }
        }

        return $blocks."\n\n".$this->say('compare_head')."\n".($lines === [] ? $this->say('compare_same') : implode("\n", $lines));
    }

    /** "which one is better?", "what is the difference?": answered from the products in view, or asked, never guessed. */
    /** "Nova Earbuds or Nova Earbuds Pro, which is better?": two products joined by "or" are compared. */
    private function orComparison(string $understood): ?string
    {
        $parts = preg_split('/\s+(?:or|naki|nakki|ba|বা|নাকি|অথবা)\s+/u', $understood, 2) ?: [];

        if (count($parts) !== 2) {
            return null;
        }

        $products = collect($parts)->map(function (string $part): ?Product {
            $hits = $this->catalog->search($part, $this->catalog->terms($part));
            $best = $hits->first();

            return $best !== null && ($best['exact'] || $hits->where('matched', $best['matched'])->count() === 1) ? $best['product'] : null;
        });

        if ($products->contains(null) || $products[0]->id === $products[1]->id) {
            return null;
        }

        return $this->compareFacts($products->values());
    }

    private function compareRequest(string $text, string $understood, ?string $intent): ?string
    {
        if (! in_array($intent, [null, 'compare', 'recommend', 'availability'], true) || preg_match(self::COMPARE_ASK, $text.' '.$understood) !== 1) {
            return null;
        }

        $left = array_diff($this->catalog->terms($understood), self::CONVERSATIONAL, ['better', 'differ', 'different', 'worth', 'them', 'these', 'those', 'both', 'two', 'differences']);

        if ($left !== [] && $intent !== 'compare') {
            return null;
        }

        return $intent === 'compare' && $left !== [] ? null : ($this->compareFromContext() ?? $this->say('compare_need'));
    }

    private const BASE_WORDS = '/\b(normal|regular|basic|standard|base|plain|simple)( one| ones| version| model)?\b|সাধারণ|নরমাল|রেগুলার|বেসিক/u';

    /** "and the normal one?": the base product of the line in view. */
    private function baseOfLine(string $text): ?string
    {
        $focus = isset($this->state['focus']) ? $this->catalog->visible((int) $this->state['focus']) : null;

        if ($focus === null || preg_match(self::BASE_WORDS, $text) !== 1) {
            return null;
        }

        $base = $this->baseProductOf($focus);

        if ($base === null) {
            return null;
        }

        return $base->id === $focus->id ? $this->say('base_is_this')."\n".$this->productSummary($focus) : $this->productSummary($base);
    }

    /** The standard product of a line (the shortest name), or null when the product has no line. */
    private function baseProductOf(Product $product): ?Product
    {
        $line = $this->lineOf($product);

        return $line->count() < 2 ? null : $line->sortBy(fn (Product $other): int => count(InternalAiText::tokens($this->language->normalize($other->name))))->first();
    }

    /**
     * "does the quantum widget have warranty": the shop-level intents ("warranty",
     * "guarantee", "original") also ask about a product. When the message names a
     * product, or the product in view says something on the subject, the product's
     * own listing answers first; otherwise the shop information still does.
     */
    private function storeQuestionAboutProduct(?string $intent, string $text, string $understood): bool
    {
        if ($intent !== 'store_info' || ($concepts = InternalAiFeatureConcepts::detect($text.' '.$understood)) === []) {
            return false;
        }

        if ($this->namesProduct($understood)) {
            return true;
        }

        // "your store warranty policy", "do you give warranty on products": about the shop, whatever is in view.
        // Without such wording a warranty question still goes to the product in view.
        if (preg_match(self::SHOP_MARKERS, $text.' '.$understood) === 1
            || (preg_match(self::SHOP_SOFT_MARKERS, $text.' '.$understood) === 1 && preg_match(self::PRONOUN, $text) !== 1)) {
            return false;
        }

        $focus = isset($this->state['focus']) ? $this->catalog->visible((int) $this->state['focus']) : null;

        return $focus !== null && $this->facts->evidence($focus, $concepts, [])['found'] !== [];
    }

    /** Words that make a question about the shop itself: "your store", "the shop's policy". */
    private const SHOP_MARKERS = '/\b(your|ur|store|shop|company|policy|policies|terms)\b|আপনাদের|আপনার দোকান|দোকান|পলিসি|নীতি|apnader|dokan/u';

    /** Wording that is about the shop unless the customer points at the product ("it", "this"). */
    private const SHOP_SOFT_MARKERS = '/\b(do you (give|offer|provide)|you give|you offer|on (all |your |the )?products|on (all |your )?items)\b/u';

    /**
     * A question that names a specification of the product it is about ("battery
     * life", "material") is answered with that specification's value. The keys
     * come from the product's own data, matched in English, or in Bengali letters
     * by sound, so a new product needs no vocabulary. Null when no key is asked.
     */
    private function specificationAnswer(string $text, string $understood): ?string
    {
        $product = $this->resolve($understood)['product'] ?? null;
        $focus = isset($this->state['focus']) ? $this->catalog->visible((int) $this->state['focus']) : null;
        $messageTokens = array_flip(InternalAiText::tokens($this->rawMessage.' '.$understood));

        // The product in view comes first when it has the specification that was asked ("battery life?",
        // "water resistance" must not turn into another product just because "water" is in its name).
        if ($focus !== null && $focus->id !== $product?->id && $this->askedSpecifications($focus, $understood)->isNotEmpty()) {
            $shared = $product === null ? [] : array_filter($this->facts->nameWords($product), fn (string $word): bool => isset($messageTokens[$word]));
            $keyWords = $this->askedSpecifications($focus, $understood)->flatMap(fn (array $row): array => InternalAiText::tokens(mb_strtolower((string) $row['key'])))->all();

            if (array_diff($shared, $keyWords) === []) {
                $product = $focus;
            }
        }

        if ($product === null) {
            return null;
        }

        // The product is the one named (or the one being discussed), not one found only because a spec word matched it.
        $named = array_filter($this->facts->nameWords($product), fn (string $word): bool => isset($messageTokens[$word]));

        if ($named === [] && (int) ($this->state['focus'] ?? 0) !== $product->id) {
            return null;
        }

        $asked = $this->askedSpecifications($product, $understood);

        if ($asked->isEmpty()) {
            return null;
        }

        // Other lines of the listing that speak about the same feature may disagree with it: the full evidence answer shows them all.
        $concepts = InternalAiFeatureConcepts::detect($this->rawMessage.' '.$understood);

        if ($concepts !== [] && count($this->facts->evidence($product, $concepts, [])['found']) > 1) {
            return null;
        }

        $this->state['focus'] = $product->id;
        $lines = $asked->map(fn (array $row): string => InternalAiProductFacts::safe($row['key'], 60).': '.InternalAiProductFacts::safe($row['value'], 120))->implode('; ');

        return $this->say('spec_value', ['name' => $product->name, 'lines' => $lines]);
    }

    /**
     * "Which speaker has the best battery backup?", "battery backup koto?", "what about its warranty?" with
     * several products in view: what each listing's own specification says, side by side. The products come from
     * the category the message names, else from what was just shown, else from the whole shop; a winner is named
     * only when the wording asks for a ranking and every value has the same unit. A listing that does not state
     * the specification is shown as not specified, never guessed. Null unless a specification is asked.
     */
    private function specificationAcrossProducts(string $text, string $understood): ?string
    {
        $both = $this->rawMessage.' '.$understood;
        $ranking = preg_match(self::SPEC_UP, $both) === 1 || preg_match(self::SPEC_DOWN, $both) === 1;
        $asks = preg_match('/[?？]|\b(?:which|what|how|koto|kon|konta|compare|difference|about)\b|কত|কোন|কোনটা|কী|কি/u', $both) === 1;

        // A statement that merely contains a specification word ("light weight bag") is a search, not a question.
        if (! $asks && ! $ranking) {
            return null;
        }

        if (($this->resolve($understood)['product'] ?? null) !== null) {
            return null;
        }

        $category = $this->understanding->entities($understood)['category'] ?? null;
        $shown = $this->catalog->visibleMany(array_slice((array) ($this->state['products'] ?? []), 0, 8));
        $reference = preg_match(self::PRONOUN, $both) === 1 || preg_match('/\b(?:which one|which of|these|those|them|both|each|ogulo|egulo|konta|kon ta)\b|এগুলো|ওগুলো|কোনটা|দুটো/u', $both) === 1;

        if ($category !== null) {
            $pool = Product::query()->visible()->with('variants', 'category')->whereHas('category', fn ($query) => $query->where('name', $category))->limit(12)->get();
            $scoped = true;
        } elseif ($shown->count() >= 2 && $reference) {
            $pool = $shown;
            $scoped = true;
        } elseif (! $reference && ! isset($this->state['focus'])) {
            $pool = Product::query()->visible()->with('variants', 'category')->limit(60)->get();
            $scoped = false;
        } else {
            return null;
        }

        $rows = [];

        foreach ($pool as $product) {
            $rows[] = ['product' => $product, 'spec' => $this->askedSpecifications($product, $understood)->first()];
        }

        $withSpec = array_values(array_filter($rows, fn (array $row): bool => $row['spec'] !== null));

        if ($withSpec === [] || ($scoped && count($pool) < 2) || (! $scoped && count($withSpec) < 1)) {
            return null;
        }

        $shownRows = array_slice($scoped ? $rows : $withSpec, 0, 6);
        $key = InternalAiProductFacts::safe($withSpec[0]['spec']['key'], 60);
        $lines = array_map(fn (array $row): string => '- ['.$row['product']->name.']('.route('product.show', $row['product']->slug).'): '
            .($row['spec'] === null ? $this->say('spec_unspecified') : InternalAiProductFacts::safe($row['spec']['value'], 120)), $shownRows);
        $reply = $this->say('spec_compare', ['key' => $key])."\n".implode("\n", $lines);
        $winner = $this->specificationWinner($withSpec, $both, $ranking);

        $this->state['products'] = array_map(fn (array $row): int => $row['product']->id, $shownRows);
        unset($this->state['focus']);

        if ($winner !== null) {
            $this->state['focus'] = $winner['product']->id;
            $reply .= "\n".$this->say($winner['highest'] ? 'spec_top' : 'spec_low', ['name' => $winner['product']->name, 'key' => $key, 'value' => InternalAiProductFacts::safe($winner['spec']['value'], 120)]);

            if ($winner['product']->available_stock <= 0) {
                $reply .= ' '.$this->say('spec_out_note');
            }
        }

        return $reply;
    }

    /**
     * The product whose numeric value is highest (or lowest) when the message asks for a ranking, every value is a
     * number with the same unit, and "better" has a clear direction for this specification. Null otherwise.
     *
     * @param  list<array{product: Product, spec: array{key: string, value: string}|null}>  $withSpec
     * @return array{product: Product, spec: array{key: string, value: string}, highest: bool}|null
     */
    private function specificationWinner(array $withSpec, string $message, bool $ranking): ?array
    {
        if (! $ranking || count($withSpec) < 2) {
            return null;
        }

        $explicitUp = preg_match(self::SPEC_UP_EXPLICIT, $message) === 1;
        $explicitDown = preg_match(self::SPEC_DOWN, $message) === 1;
        $key = mb_strtolower((string) $withSpec[0]['spec']['key']);
        $goodIsHigh = preg_match('/battery|backup|capacity|storage|memory|ram|life|hours?|range|runtime|power|speed|resolution|zoom|mah|watt|output/u', $key) === 1;

        if (! $explicitUp && ! $explicitDown && ! ($goodIsHigh && preg_match(self::SPEC_UP, $message) === 1)) {
            return null;
        }

        $units = [];
        $numbers = [];

        foreach ($withSpec as $index => $row) {
            $value = (string) $row['spec']['value'];

            if (preg_match('/\d+(?:[.,]\d+)?/', $value, $number) !== 1) {
                return null;
            }

            $numbers[$index] = (float) str_replace(',', '.', $number[0]);
            $units[] = rtrim(trim(mb_strtolower(preg_replace('/[\d.,\s]+/u', ' ', $value) ?? '')), 's');
        }

        if (count(array_unique($units)) !== 1 || count(array_unique($numbers)) < 2) {
            return null;
        }

        $highest = ! $explicitDown;
        $pick = $highest ? array_keys($numbers, max($numbers))[0] : array_keys($numbers, min($numbers))[0];

        return ['product' => $withSpec[$pick]['product'], 'spec' => $withSpec[$pick]['spec'], 'highest' => $highest];
    }

    /**
     * Products of one category whose own listing states every feature asked (and fit a budget given with it).
     * Nothing is listed that does not say so, and a category with none says that instead of showing everything.
     *
     * @param  array<string, list<string>>  $concepts
     * @param  array<string, mixed>  $entities
     */
    private function categoryWithFeature(string $category, array $concepts, array $entities): ?string
    {
        $maxPrice = isset($entities['max_price']) ? (float) $entities['max_price'] : null;
        $minPrice = isset($entities['min_price']) ? (float) $entities['min_price'] : null;
        $inCategory = Product::query()->visible()->with('variants', 'category', 'brand')->whereHas('category', fn ($query) => $query->where('name', $category))->limit(30)->get();
        $statesFeature = fn (Product $product): bool => ($evidence = $this->facts->evidence($product, $concepts, []))['found'] !== [] && $evidence['missing'] === [];

        // When every product of the category states the feature (or the feature is just another name for the product, "bluetooth speaker"), it narrows nothing: the normal search answers.
        if ($inCategory->isEmpty() || $inCategory->every($statesFeature)) {
            return null;
        }

        $matches = $inCategory
            ->filter(fn (Product $product): bool => ($maxPrice === null || $this->catalog->price($product) <= $maxPrice) && ($minPrice === null || $this->catalog->price($product) >= $minPrice))
            ->filter(function (Product $product) use ($concepts): bool {
                $evidence = $this->facts->evidence($product, $concepts, []);

                return $evidence['found'] !== [] && $evidence['missing'] === [];
            })
            ->sortByDesc(fn (Product $product): int => $product->available_stock > 0 ? 1 : 0)->values();

        $this->state['last_intent'] = 'recommend';
        $what = implode(', ', array_keys($concepts));

        if ($matches->isEmpty()) {
            $this->unknown->record($what.' '.$category, $this->lang, 'product_not_found');

            return $this->say($maxPrice !== null || $minPrice !== null ? 'category_feature_none_budget' : 'category_feature_none', ['category' => $category, 'what' => $what]);
        }

        unset($this->state['focus'], $this->state['colour']);

        return $this->say('concept_found', ['what' => $what])."\n".$this->listProducts($matches->take(4)->values());
    }

    /**
     * The specifications of a product that the message asks for by name: every word of the key
     * is in the message (in English, or in Bengali letters by sound) and the key is more than
     * the product's own name.
     *
     * @return Collection<int, array{key: string, value: string}>
     */
    private function askedSpecifications(Product $product, string $understood): Collection
    {
        $rows = collect((array) $product->specifications)
            ->filter(fn (mixed $row): bool => is_array($row) && filled($row['key'] ?? null) && filled($row['value'] ?? null))
            ->values();

        if ($rows->isEmpty()) {
            return $rows;
        }

        $keyWords = fn (string $key): array => array_values(array_diff(InternalAiText::tokens(mb_strtolower($key)), ['of', 'the', 'and', 'a', 'in']));
        $sounds = InternalAiBengali::soundIndex($rows->flatMap(fn (array $row): array => $keyWords((string) $row['key']))->unique()->values()->all());
        $tokens = [];

        foreach (InternalAiText::tokens($this->rawMessage.' '.$understood) as $token) {
            array_push($tokens, ...$this->language->productForms($token), ...InternalAiText::forms($token));

            if (preg_match('/\p{Bengali}/u', $token) === 1) {
                foreach (InternalAiText::forms($token) as $form) {
                    ($english = InternalAiBengali::englishWord($form, $sounds)) !== null && $tokens[] = $english;
                }
            }
        }

        $tokens = array_flip($tokens);
        $name = array_flip(InternalAiText::tokens(mb_strtolower((string) $product->name)));

        return $rows->filter(function (array $row) use ($keyWords, $tokens, $name): bool {
            $words = $keyWords((string) $row['key']);

            return $words !== [] && array_diff($words, array_keys($tokens)) === [] && array_diff($words, array_keys($name)) !== [];
        })->take(3)->values();
    }

    /**
     * Products matched by name whose own listing also says the other words of the message
     * ("earbuds" + "noise cancelling"). Null unless some words name no product and a listing has them.
     *
     * @param  list<string>  $others
     */
    private function namedProductsWithListingWords(string $understood, array $others): ?string
    {
        $hits = $this->catalog->search($understood, $others);

        if ($hits->isEmpty() || $hits->contains(fn (array $hit): bool => ($hit['listing'] ?? false) === true)) {
            return null;
        }

        $products = $hits->pluck('product');
        $nameWords = $products->flatMap(fn (Product $product): array => $this->facts->nameWords($product))->unique()->all();
        $extra = array_values(array_filter($others, fn (string $term): bool => ! $this->language->isOption($term)
            && ! in_array($term, InternalAiCatalog::OPTION_LABELS, true)
            && array_filter($nameWords, fn (string $word): bool => str_starts_with($word, $term) || str_starts_with($term, $word)) === []));

        if ($extra === []) {
            return null;
        }

        $with = $products->filter(function (Product $product) use ($extra): bool {
            $evidence = $this->facts->evidence($product, [], $extra);

            return $evidence['found'] !== [] && $evidence['missing'] === [];
        })->values();

        if ($with->isEmpty()) {
            return null;
        }

        $this->state['last_intent'] = 'recommend';

        // Options the products really come in ("strap leather") are shown as they are everywhere else.
        if (($byOptions = $this->listingWithOptions($with->values(), $extra)) !== null) {
            return $byOptions;
        }

        unset($this->state['focus'], $this->state['colour']);

        return $this->say('concept_found', ['what' => implode(' ', $extra)])."\n".$this->listProducts($with->take(4));
    }

    /** The unmatched words as the customer typed them ("eerbuds"), not as the vocabulary expanded them ("electronic"). */
    private function typedUnmatchedWords(?array $words = null): array
    {
        $typed = array_flip($this->catalog->terms($this->rawMessage));
        $kept = array_values(array_filter($words ?? $this->unmatchedWords, fn (string $word): bool => isset($typed[$word])));

        if ($kept === []) {
            $kept = array_values(array_filter(array_keys($typed), fn (string $word): bool => preg_match('/^[a-z]{3,}$/', $word) === 1 && ! in_array(Str::singular($word), self::CONVERSATIONAL, true)));
        }

        // Never an empty quote: with nothing typed in Latin letters, the words as the assistant read them.
        return $kept !== [] ? $kept : array_values($words ?? $this->unmatchedWords);
    }

    /** @var list<string> The words of the last doubtful message that no product has. */
    private array $unmatchedWords = [];

    /** @return Collection<int, Product>|null */
    private function doubtfulMatch(string $text): ?Collection
    {
        $terms = array_values(array_diff($this->catalog->terms($text), self::CONVERSATIONAL));
        $hits = $this->catalog->search($text, $terms);

        if ($terms === [] || $hits->isEmpty() || $hits->first()['exact']) {
            return null;
        }

        $best = $hits->first()['product'];
        $options = $this->catalog->variants($best, $this->language->translateColours($text))['mentioned'];
        $words = array_values(array_diff($terms, $options, ['red', 'blue', 'green', 'black', 'white', 'yellow', 'pink', 'size', 'color', 'colour']));

        // As many words missed as matched: it is probably something else.
        $unknown = $this->command->against($best, $words)['unknown'];
        $this->unmatchedWords = array_values(array_filter($unknown, fn (string $word): bool => preg_match('/^[a-z]{2,}$/', $word) === 1));

        return count($unknown) >= $hits->first()['matched'] ? $hits->pluck('product')->take(3)->values() : null;
    }

    /**
     * Two questions in one message are both answered. A change mixed with a
     * question is not carried out.
     */
    private function severalRequests(string $text): ?string
    {
        // "between 1000 and 2000" is one range, not two requests.
        $text = preg_replace('/(?<=\d)\s+(and|ar|আর|এবং)\s+(?=\d)/u', ' ¦$1¦ ', $text) ?? $text;
        // "compare the normal one and the Pro. Which is better?": the "and" joins the two products.
        $text = preg_replace_callback(
            '/\b(compare|comparison|difference between|differences? of)\b[^?.।]*/iu',
            // Not when another request follows ("compare them and tell me the delivery charge").
            fn (array $match): string => preg_replace('/\s+(and|ar|আর|এবং)\s+(?!(?:also\s+|then\s+)?(?:tell|track|show|check|give|what|how|when|where|can|do|is|please|my|ami|amar|আমার)\b)/u', ' ¦$1¦ ', $match[0], 1) ?? $match[0],
            $text,
        ) ?? $text;
        $clauses = preg_split('/\s+(?:and then|and also|and|then|ebong|arr|ar)\s+|\s+(?:এবং|আর)\s+|(?<=[?।])\s+|\s*;\s*/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $clauses = array_map(fn (string $clause): string => preg_replace('/ ¦(\S+)¦ /u', ' $1 ', $clause) ?? $clause, $clauses);

        if (count($clauses) < 2) {
            return null;
        }

        $parts = [];
        $change = false;

        foreach ($clauses as $clause) {
            $analysis = $this->understanding->analyse($clause);

            if ($analysis['primary'] === 'return_request' && $analysis['act'] === 'question') {
                // "return koto dine?" asks about the policy; it changes nothing.
                $parts['return_policy'] ??= $analysis['text'];
            } elseif (in_array($analysis['primary'], InternalAiUnderstanding::ACTION_INTENTS, true)) {
                $change = true;
            } elseif (in_array($analysis['primary'], self::COMBINABLE, true)) {
                $parts[$analysis['primary']] ??= $analysis['text'];
            } elseif (InternalAiText::has($analysis['text'], ['compare'])) {
                $parts['compare'] = $analysis['text'];
            }
        }

        if ($parts === [] || (count($parts) < 2 && ! $change)) {
            return null;
        }

        $replies = [];

        foreach (array_slice($parts, 0, 2, true) as $intent => $clause) {
            // "... and compare the best two": compare what was just listed.
            if ($intent === 'compare' && isset($parts['recommend'])) {
                $two = $this->catalog->visibleMany(array_slice($this->state['products'] ?? [], 0, 2));
                $replies[] = $two->count() === 2
                    ? $this->say('compare_first_two')."\n\n".$two->map(fn (Product $p): string => $this->productSummary($p))->implode("\n\n")
                    : $this->say('compare_need');

                continue;
            }

            $replies[] = $this->handle($intent, $clause);
        }

        if ($change) {
            $replies[] = $this->say('change_separately');
        }

        return implode("\n\n", $replies);
    }

    /**
     * A message about what was shown before, or null when it is not one.
     *
     * @param  array<string, mixed>  $entities
     */
    private function followUp(string $text, ?string $intent, array $entities): ?string
    {
        if (! in_array($intent, [null, 'availability', 'recommend', 'details'], true)) {
            return null;
        }

        $shown = $this->state['products'] ?? [];
        $filter = $this->state['filter'] ?? null;

        // "which one is cheaper?": compared from the prices, not judged.
        if (InternalAiText::has($text, ['cheap', 'expensive']) && preg_match('/\b(which|konta|konti|kon)\b|কোনটা|কোনটি/u', $text) === 1) {
            // After two single products were looked at, "those" are the last two of them.
            $compared = count($shown) > 1 ? $shown : array_slice($this->state['recent'] ?? [], 0, 2);

            if (count($compared) > 1) {
                return $this->priceOrder($compared);
            }
        }

        // Words that name a product make this a new request.
        $productWords = array_values(array_diff($this->catalog->terms($text), self::CONVERSATIONAL, ['one', 'ones', 'টা', 'টি', 'color', 'colour', 'size', 'is', 'red', 'blue', 'green', 'black', 'white', 'yellow', 'pink']));
        $names = $productWords !== [] && $this->catalog->search($text, $productWords)->isNotEmpty();
        $colour = $this->colourIn($text);

        if ($colour !== null && ! $names && ($shown !== [] || isset($this->state['focus']))) {
            // The product being talked about, when it comes in that colour.
            $focus = isset($this->state['focus']) ? $this->catalog->visible($this->state['focus']) : null;
            $inFocus = $focus !== null && ($shown === [] || $this->coloured($focus, $colour)->isNotEmpty());

            return $this->byColour($colour, $inFocus ? [$focus->id] : $shown);
        }

        if ($filter !== null && ! $names && InternalAiText::has($text, ['more'])) {
            return $this->moreResults($filter, InternalAiText::has($text, ['cheap']));
        }

        if ($filter !== null && ! $names && InternalAiText::has($text, ['cheap']) && ! isset($entities['max_price'])) {
            return $this->moreResults($filter, true);
        }

        // "what about its price?" with several shown and none chosen.
        if (! $names && ! isset($this->state['focus']) && count($shown) > 1 && preg_match(self::PRONOUN, $text) === 1
            && ! collect(self::ORDINALS)->contains(fn (string $p): bool => preg_match($p, $text) === 1)) {
            return $this->say('which')."\n".$this->listProducts($this->catalog->visibleMany($shown));
        }

        return null;
    }

    /** @param  list<int>  $shown */
    private function priceOrder(array $shown): string
    {
        $products = $this->catalog->visibleMany($shown)->sortBy(fn (Product $p): float => $this->catalog->price($p))->values();

        if ($products->count() < 2) {
            return $this->say('which');
        }

        $low = $products->first();
        $high = $products->last();

        return $this->say('price_order', [
            'low' => $low->name, 'lowprice' => $this->responses->money($this->catalog->price($low)),
            'high' => $high->name, 'highprice' => $this->responses->money($this->catalog->price($high)),
            'diff' => $this->responses->money($this->catalog->price($high) - $this->catalog->price($low)),
        ]);
    }

    /** A line on the discount of the product being talked about, if the message asks about discounts. */
    private function discountOfFocus(string $text): ?string
    {
        $focus = isset($this->state['focus']) ? $this->catalog->visible((int) $this->state['focus']) : null;

        if ($focus === null || ! InternalAiText::has($text, ['discount', 'ছাড়', 'ডিসকাউন্ট', 'chhar', 'discnt', 'original', 'asol', 'আসল', 'mrp', 'regular', 'আগের', 'agey', 'percent', 'off'])) {
            return null;
        }

        $price = $this->catalog->price($focus);
        $listed = (float) $focus->price;
        $compare = (float) ($focus->compare_price ?? 0);
        $lines = [];

        // Three different things, never merged: a flash-sale price, the product's own
        // reduced listing (compare price), and coupons/bundles (not a product discount).
        if ($price < $listed) {
            $lines[] = $this->say('discount_flash', ['name' => $focus->name, 'sale' => $this->responses->money($price), 'price' => $this->responses->money($listed)]);
        }

        if ($compare > $listed && $listed > 0) {
            $lines[] = $this->say('discount_compare', [
                'name' => $focus->name, 'original' => $this->responses->money($compare), 'price' => $this->responses->money($listed),
                'amount' => $this->responses->money($compare - $listed), 'percent' => (string) round(($compare - $listed) / $compare * 100),
            ]);
        }

        return $lines === [] ? $this->say('discount_none', ['name' => $focus->name]) : implode("\n", $lines);
    }

    /** A message that is only a colour ("the black one") when nothing was shown. */
    private function colourWithoutContext(string $text): ?string
    {
        $colour = $this->colourIn($text);

        if ($colour === null || ($this->state['products'] ?? []) !== [] || isset($this->state['focus'])
            || array_diff($this->catalog->terms($this->language->translateColours($text)), self::CONVERSATIONAL, ['one', 'ones', 'টা', 'টি', 'colour', 'color', $colour]) !== []) {
            return null;
        }

        $matching = Product::query()->visible()->with('variants')->limit(200)->get()
            ->filter(fn (Product $p): bool => $this->coloured($p, $colour)->isNotEmpty() || InternalAiText::contains(mb_strtolower($p->name), $colour))
            ->take(4)->values();

        return $matching->isEmpty()
            ? $this->say('which_product')
            : $this->say('did_you_mean')."\n".$this->listProducts($matching);
    }

    private function colourIn(string $text): ?string
    {
        return preg_match('/\b(red|blue|green|black|white|yellow|pink|silver|gold|brown|grey|purple|orange)\b/', $this->language->translateColours($text), $m) === 1 ? $m[1] : null;
    }

    /** @param  list<int>  $shown */
    private function byColour(string $colour, array $shown): string
    {
        $matching = $this->catalog->visibleMany($shown)->filter(fn (Product $product): bool => $this->coloured($product, $colour)->isNotEmpty()
            || InternalAiText::contains(mb_strtolower($product->name), $colour))->values();

        if ($matching->isEmpty()) {
            return $this->say('no_colour', ['colour' => $colour]);
        }

        $this->state['colour'] = ['colour' => $colour, 'ids' => $matching->pluck('id')->all()];

        if ($matching->count() > 1) {
            return $this->say('found')."\n".$this->listProducts($matching);
        }

        $product = $matching->first();
        $this->state['focus'] = $product->id;
        $this->state['products'] = [$product->id];
        $this->state['colour'] = ['colour' => $colour, 'ids' => $shown];
        $options = $this->coloured($product, $colour);

        if ($options->isEmpty()) {
            return $this->productSummary($product);
        }

        return "**[{$product->name}](".route('product.show', $product->slug).")**\n".$options->map(
            fn (ProductVariant $v): string => '- '.$this->optionLabel((array) $v->attributes).': ৳'.$this->responses->money((float) $v->price)
                .' · '.($v->stock_quantity > 0 ? $this->say('in_stock', ['count' => $v->stock_quantity]) : $this->say('out_of_stock')),
        )->implode("\n");
    }

    /** @return Collection<int, ProductVariant> */
    private function coloured(Product $product, string $colour): Collection
    {
        return $product->variants->filter(fn (ProductVariant $variant): bool => in_array(
            $colour,
            array_map(fn (mixed $value): string => mb_strtolower((string) $value), array_values((array) $variant->attributes)),
            true,
        ));
    }

    /** @param  array<string, mixed>  $filter */
    private function moreResults(array $filter, bool $cheaper): string
    {
        $seen = $filter['seen'];
        $maximum = $filter['max'];
        $pool = $this->catalog->suggestions('', $filter['terms'], $maximum, $filter['min'], 100, $filter['category'], $filter['brand'], (bool) ($filter['whole'] ?? false))['products'];

        if ($cheaper && $seen !== []) {
            $lowest = $this->catalog->visibleMany($seen)->map(fn (Product $p): float => $this->catalog->price($p))->min();
            $pool = $pool->filter(fn (Product $p): bool => $this->catalog->price($p) < $lowest)
                ->sortBy(fn (Product $p): float => $this->catalog->price($p));
        }

        $next = $pool->reject(fn (Product $p): bool => in_array($p->id, $seen, true))->take(4)->values();

        if ($next->isEmpty()) {
            return $this->say($cheaper ? 'no_cheaper' : 'no_more');
        }

        $this->state['filter']['seen'] = [...$seen, ...$next->pluck('id')->all()];
        unset($this->state['focus']);

        return $this->say($cheaper ? 'found' : 'found_more')."\n".$this->listProducts($next);
    }

    /**
     * @param  list<string>  $lines
     * @return list<array{0: string, 1: string, 2: string}> number and unit pairs found in the lines
     */
    private function measurements(array $lines): array
    {
        preg_match_all('/(\d+(?:\.\d+)?)\s*(kg|g|gm|gram|grams|cm|mm|m|mah|w|watt|watts|ml|l|litre|liter)\b/i', implode(' ', $lines), $found, PREG_SET_ORDER);

        return $found;
    }

    /**
     * Products found only through their listings, when the message also asks for a colour or size:
     * a product that has the option is shown with that option's own price and stock; one that lacks it
     * says so and lists what it does come in. Null when no option was asked, so the plain listing stays.
     *
     * @param  Collection<int, Product>  $products
     * @param  list<string>  $words  The product words of the message, without options.
     */
    private function listingWithOptions(Collection $products, array $words): ?string
    {
        $asked = $products->mapWithKeys(fn (Product $product): array => [$product->id => $product->variants->isEmpty() ? null : $this->askedOptions($product)]);

        if ($asked->filter()->every(fn (array $options): bool => $options['by'] === [] && $options['missing'] === [])) {
            return null;
        }

        $keep = $products->filter(fn (Product $product): bool => $asked[$product->id] === null || ($asked[$product->id]['missing'] === [] && $asked[$product->id]['by'] !== []))->values();

        if ($keep->isEmpty()) {
            return $products->take(3)->map(fn (Product $product): string => $this->productSummary($product))->implode("\n\n");
        }

        if ($keep->count() === 1) {
            return $this->productSummary($keep->first());
        }

        return $this->say('concept_found', ['what' => implode(' ', $words)])."\n".$this->listProducts($keep->take(4)->values());
    }

    /**
     * Answers from what the shop wrote about a product, or finds products whose
     * own data speaks about a feature. Null when the message is about neither.
     * Only what the record contains is ever stated; a feature it does not
     * mention is reported as not specified. Price and stock are read live.
     *
     * @param  array<string, mixed>  $analysis
     */
    private function listingAnswer(string $text, string $understood, array $analysis, bool $aboutNamedProduct = false): ?string
    {
        if ($analysis['act'] === 'refusal') {
            return null;
        }

        $both = $text.' '.$understood;
        $concepts = InternalAiFeatureConcepts::detect($both);

        // "বাচ্চাদের জন্য" names who it is for, not a feature the listing must state: the gift flow answers it.
        if (array_keys($concepts) === ['kids'] && ! $aboutNamedProduct && preg_match(self::PRONOUN, $both) !== 1 && $this->understanding->recipient($text) !== null) {
            $concepts = [];
        }

        // "light weight" is one feature (lightweight), not also a question about the product's weight.
        if (isset($concepts['portable'], $concepts['weight']) && preg_match('/\blight[\s-]?weight\b/u', $both) === 1) {
            unset($concepts['weight']);
        }

        $asked = InternalAiFeatureConcepts::askWords($both);
        $others = array_values(array_diff($this->catalog->terms($understood), self::CONVERSATIONAL, $asked));
        $question = $analysis['act'] === 'question';
        $target = null;
        $fromFocus = false;

        // "do you have anything waterproof?" searches; "is it waterproof?" asks about the product in view.
        $searching = ! $aboutNamedProduct && preg_match('/\b(do you (have|sell|stock)|have you|is there|are there|any|ache|achhe)\b|আছে|আছেন|পাওয়া যাবে|pawa jabe/u', $understood) === 1
            && preg_match(self::PRONOUN, $both) !== 1;
        $focus = isset($this->state['focus']) ? $this->catalog->visible((int) $this->state['focus']) : null;

        // "battery life?" right after a product was shown is about that product, asked or not as a full question.
        $aboutFocusOnly = $others === [] && $concepts !== [] && ! $searching && ! $aboutNamedProduct && $focus !== null;

        if (($question || $aboutFocusOnly) && ! $searching) {
            $hits = $others === [] ? collect() : $this->catalog->search($understood, $others);
            $best = $hits->first();

            if ($best !== null && ($best['exact'] || $hits->where('matched', $best['matched'])->count() === 1)) {
                $target = $best['product'];
            } elseif ($hits->isEmpty()) {
                // Words that name nothing (verbs, fillers) do not matter when a product is being discussed.
                $target = $focus;
                $fromFocus = $focus !== null;
            }
        }

        if ($target !== null) {
            $own = $this->facts->nameWords($target);
            $extra = $concepts !== [] ? [] : array_values(array_filter($others, fn (string $term): bool => ! $this->language->isOption($term) && array_filter($own, fn (string $word): bool => str_starts_with($word, $term) || str_starts_with($term, $word)) === []));

            if ($concepts === [] && $extra === []) {
                return null;
            }

            $evidence = $this->facts->evidence($target, $concepts, $extra);

            // Words that name no feature and that the listing never mentions are not a question about it ("who won the football match").
            if ($concepts === [] && $evidence['found'] === []) {
                return null;
            }
            $lines = [$this->productSummary($target)];

            if ($evidence['found'] !== []) {
                $lines[] = $this->say('facts_found');
                array_push($lines, ...array_map(fn (string $line): string => '- '.$line, $evidence['found']));
            }

            if (in_array(true, array_map(fn (string $concept): bool => in_array($concept, ['weight', 'dimensions', 'capacity', 'power'], true), array_keys($concepts)), true)
                && count(array_unique(array_map('strtolower', array_map(fn (array $m): string => $m[1].$m[2], $this->measurements($evidence['found']))))) > 1) {
                $lines[] = $this->say('facts_conflict');
            }

            if ($evidence['missing'] !== []) {
                $lines[] = $this->say('facts_missing', ['what' => implode(', ', $evidence['missing'])]);
            }

            return implode("\n", $lines);
        }

        // A category or brand named in full ("office accessories") is a catalogue lookup, not a feature.
        $named = $this->understanding->entities($understood);

        if (isset($named['category']) || isset($named['brand'])) {
            // "waterproof watch", "lightweight backpacks": the category's own listings that state the feature, never the whole category.
            if ($concepts !== [] && isset($named['category']) && ! isset($named['brand']) && ! isset($concepts['kids'])) {
                if (($featured = $this->categoryWithFeature((string) $named['category'], $concepts, $named)) !== null) {
                    return $featured;
                }
            }

            return null;
        }

        // "earbuds with noise cancelling": the product words find the line, the rest is looked up in each listing.
        if ($concepts === [] && $others !== [] && ($byListing = $this->namedProductsWithListingWords($understood, $others)) !== null) {
            return $byListing;
        }

        // A word no concept list knows ("fold", "adjust", "heat resistant"): looked up, by spelling
        // only, in what the listings say. It is reported as a mention, never as a verified feature.
        if ($concepts === [] && $others !== [] && ! $question || ($concepts === [] && $others !== [] && $searching)) {
            $hits = $this->catalog->search($understood, $others);

            if ($hits->isNotEmpty() && $hits->every(fn (array $hit): bool => ($hit['listing'] ?? false) === true)) {
                $this->state['last_intent'] = 'recommend';
                $words = array_values(array_filter($others, fn (string $term): bool => ! $this->language->isOption($term) && ! in_array($term, InternalAiCatalog::OPTION_LABELS, true)));

                // "red t-shirt in size L": the options asked are checked against each product's real variants.
                if (($byOptions = $this->listingWithOptions($hits->pluck('product')->values(), $words)) !== null) {
                    return $byOptions;
                }

                unset($this->state['focus'], $this->state['colour']);

                return $this->say('concept_found', ['what' => implode(' ', $words === [] ? $others : $words)])."\n".$this->listProducts($hits->take(4)->pluck('product')->values());
            }
        }

        if ($concepts === [] || ! in_array($analysis['primary'], [null, 'availability', 'details', 'recommend'], true)) {
            return null;
        }

        // "is it rechargeable?" with no product in the conversation.
        if ($question && $others === [] && preg_match(self::PRONOUN, $both) === 1) {
            return $this->say('which_product');
        }

        // "something rechargeable", "do you have anything waterproof?": products whose own data says so.
        $limit = null;

        if ($others !== []) {
            $named = $this->catalog->search($understood, $others);

            if ($named->isEmpty()) {
                // "waterproof bag" in a shop with no bags: the product word is what is missing, so say that instead of the generic reply.
                if (in_array($analysis['primary'], [null, 'availability', 'recommend'], true) && count($others) <= 2) {
                    $this->unknown->record($text, $this->lang, 'product_not_found');

                    // The customer's own noun ("cable"), not the words the engine rewrote it into.
                    $typed = array_values(array_diff($this->catalog->terms($this->rawMessage), self::CONVERSATIONAL, $asked, ['long', 'size', 'length', 'lamba']));

                    return $this->say('unavailable_product', ['words' => implode(' ', $typed !== [] ? $typed : $others)]);
                }

                return null;
            }

            $limit = $named->pluck('product.id');
        }

        $what = implode(', ', array_keys($concepts));
        $products = $this->facts->productsWith($concepts, $limit)->take(4);

        if ($products->isEmpty()) {
            $this->unknown->record($text, $this->lang, 'product_not_found');
            $this->state['last_intent'] = 'recommend';

            return $this->say('concept_none', ['what' => $what]);
        }

        $this->state['last_intent'] = 'recommend';
        unset($this->state['focus'], $this->state['colour']);

        return $this->say('concept_found', ['what' => $what])."\n".$this->listProducts($products->values());
    }

    /**
     * The one product whose full name (two words or more) is in the message, when nothing
     * else in it asks for a list: no budget, gift, recipient, category or brand.
     *
     * @param  array<string, mixed>  $entities
     */
    private function wholeNameOnly(string $understood, array $entities): ?Product
    {
        if (array_intersect_key($entities, array_flip(['min_price', 'max_price', 'cheap', 'recipient', 'category', 'brand'])) !== []
            || InternalAiText::has($understood, ['gift', 'cheap', 'budget', 'under', 'below', 'above', 'over', 'between'])) {
            return null;
        }

        $best = $this->catalog->search($understood, $this->catalog->terms($understood))->first();

        if ($best === null || ! $best['exact'] || count(InternalAiText::tokens($this->language->normalize($best['product']->name))) < 2) {
            return null;
        }

        return $best['product'];
    }

    private function recommend(string $text): string
    {
        ['min' => $min, 'max' => $max] = $this->numbers->budget($text);
        $text = $this->numbers->expand($text);

        // "1000 taka gift" names an amount without saying under or over.
        if ($min === null && $max === null && preg_match('/(?<!\d)(\d{1,7})(?!\d)\s*(?:৳|tk|taka|takar|takay|টাকা|টাকায়)/u', $text, $match) === 1) {
            $max = (float) $match[1];
        }

        $entities = $this->understanding->entities($text);
        $previous = $this->state['filter'] ?? null;
        $category = isset($entities['category']) ? Category::active()->where('name', $entities['category'])->value('id') : null;
        $brand = isset($entities['brand']) ? Brand::active()->where('name', $entities['brand'])->value('id') : null;
        $terms = array_values(array_diff($this->catalog->terms($text), self::CONVERSATIONAL));
        $ownWords = $terms !== [];
        $named = $this->catalog->search($text, $terms)->isNotEmpty();
        $gift = InternalAiText::has($text, ['gift']);

        if (! $named && $category === null && $brand === null) {
            // "under 300" after "suggest a watch" still means watches.
            // "products under 400" asks about the whole shop, not about the last search.
            $wholeShop = InternalAiText::has($text, ['products', 'product', 'items', 'item', 'anything', 'everything', 'thing', 'things', 'stuff', 'jinis', 'jinish', 'পণ্য', 'জিনিস']);
            // A gift for someone is a new request, not a narrowing of the last search ("earbuds under 2000" then "gift for my mother").
            $newRequest = $gift || isset($entities['recipient']);
            // A product word of its own the shop does not have ("earbuds under 2000" after umbrellas) is a new search, never a narrowing.
            $narrowing = ($max !== null || $min !== null || isset($entities['cheap'])) && $previous !== null && ! $wholeShop && ! $newRequest && array_diff($terms, self::FILLER) === [];
            $terms = $narrowing ? $previous['terms'] : [];
            $category = $narrowing ? $previous['category'] : null;
            $brand = $narrowing ? $previous['brand'] : null;
        }

        // What the customer is buying for is remembered for the next message.
        if ($gift || isset($entities['recipient'])) {
            $this->state['purpose'] = 'gift';
        }

        if (isset($entities['recipient'])) {
            $this->state['recipient'] = $entities['recipient'];
        }

        // A new subject of its own ("cheap products under 400", a named product) ends an earlier gift search.
        if (! $gift && ! isset($entities['recipient']) && ($ownWords || $named || $category !== null || $brand !== null || InternalAiText::has($text, ['products', 'product', 'items', 'item', 'jinis', 'jinish', 'পণ্য', 'জিনিস']))) {
            unset($this->state['purpose'], $this->state['recipient']);
        }

        $gift = $gift || ($this->state['purpose'] ?? null) === 'gift';
        // A recipient on its own repeats the last budget.
        if ($max === null && $min === null && isset($entities['recipient']) && $previous !== null) {
            $max = $previous['max'];
            $min = $previous['min'];
        }

        // "shoes under 2000" means the whole Shoes category; "robot toy" means that product.
        $whole = ($category !== null || $brand !== null) && $this->wordsOfGroup($terms, $category, $brand);
        $result = $this->catalog->suggestions($text, $terms, $max, $min, 100, $category, $brand, $whole);
        $sorted = isset($entities['cheap']) || $max !== null || $min !== null;
        $byPrice = fn (Collection $list): Collection => $list->sortBy(fn (Product $p): float => $this->catalog->price($p))->values();
        // "cheap" picks the cheapest four; a budget lists its first four from low to high.
        $products = isset($entities['cheap']) ? $byPrice($result['products'])->take(4)->values() : $result['products']->take(4)->values();
        $products = $sorted ? $byPrice($products) : $products;
        $this->state['filter'] = ['terms' => $terms, 'min' => $min, 'max' => $max, 'category' => $category, 'brand' => $brand, 'whole' => $whole, 'seen' => $products->pluck('id')->all()];
        unset($this->state['focus'], $this->state['colour']);

        if ($products->isEmpty()) {
            // Named, but out of stock: say so instead of "nothing fits".
            $named = $terms === [] ? null : $this->catalog->search($text, $terms)->first();

            if ($named !== null && $named['product']->available_stock <= 0 && ($named['exact'] || $named['matched'] >= max(1, count($terms)))) {
                return $this->productSummary($named['product']);
            }

            // A budget that leaves nothing, while products of that kind exist.
            if ($max !== null || $min !== null) {
                $without = $this->catalog->suggestions($text, $terms, null, null, 1, $category, $brand, $whole);

                if ($without['products']->isNotEmpty()) {
                    return $this->say('no_price_match');
                }
            }

            return $this->say('suggest_none');
        }

        // "looking for TEST Tee": a product named in full, with options, is shown with its own variants,
        // not as a list line with the parent's price and stock.
        if ($named && $max === null && $min === null && ! $gift) {
            $top = $this->catalog->search($text, $terms)->first();
            $target = $top !== null && $top['exact'] ? $top['product'] : ($result['matchedTerms'] && $products->count() === 1 ? $products->first() : null);

            if ($target !== null && $target->variants->isNotEmpty()) {
                return $this->productSummary($target);
            }
        }

        $heading = $result['matchedTerms'] || $category !== null || $brand !== null ? 'found' : 'suggest_picks';
        $about = $category !== null ? (string) Category::whereKey($category)->value('name') : ($brand !== null ? (string) Brand::whereKey($brand)->value('name') : (string) ($terms[0] ?? ''));
        $intro = null;

        // "1000 takar moddhe gift chai": say what was understood.
        if ($max !== null && $max > 0 && ($result['matchedTerms'] || $category !== null || $brand !== null || $gift || ! $ownWords)) {
            $about = $about === '' && $gift ? 'gift' : $about;
            $budget = (string) (int) $max;
            $intro = $about === ''
                ? $this->say('found_budget_plain', ['budget' => $budget])
                : $this->say('found_budget', ['budget' => $budget, 'what' => $about]);
        }

        // Never present other products as if they were what was asked for.
        $missing = ! $result['matchedTerms'] && $category === null && $brand === null && ! $gift
            ? array_values(array_filter($this->catalog->terms($text), fn (string $t): bool => preg_match('/^[a-z]{3,}$/', $t) === 1
                && ! in_array(Str::singular($t), self::CONVERSATIONAL, true))) : [];

        // Quote what the customer typed, not a vocabulary word added by understanding ("earbuds" is not "electronic").
        if ($missing !== []) {
            $typed = array_flip($this->catalog->terms($this->rawMessage));
            $kept = array_values(array_filter($missing, fn (string $t): bool => isset($typed[$t])));
            $missing = $kept !== [] ? $kept : array_values(array_filter(
                array_keys($typed),
                fn (string $t): bool => preg_match('/^[a-z]{3,}$/', $t) === 1 && ! in_array(Str::singular($t), self::CONVERSATIONAL, true),
            ));
        }

        $recipient = $this->state['recipient'] ?? null;
        $tail = $recipient !== null && isset($entities['recipient'])
            ? "\n".$this->say('recipient_note', ['who' => $this->recipientName($recipient)])
            : ($max === null && $min === null ? "\n".$this->say('suggest_more') : '');

        return ($missing !== [] ? $this->say('no_match_picks', ['words' => implode(' ', $missing)]) : ($intro ?? $this->say($heading)))
            ."\n".$this->listProducts($products)
            ."\n".$this->whyThese($products, $min, $max, $category, $brand, $sorted)
            .$tail;
    }

    /**
     * Whether every word names the category or brand itself ("shoes"), not a
     * product within it ("robot toy").
     *
     * @param  list<string>  $terms
     */
    private function wordsOfGroup(array $terms, ?int $category, ?int $brand): bool
    {
        $name = $category !== null ? Category::whereKey($category)->value('name') : Brand::whereKey($brand)->value('name');
        $words = array_map(Str::singular(...), InternalAiText::tokens(mb_strtolower((string) $name)));

        return array_diff(array_map(fn (string $term): string => Str::singular($term), $terms), $words) === [];
    }

    private function recipientName(string $role): string
    {
        $names = InternalAiLexicon::RECIPIENTS[$role] ?? null;

        return match (true) {
            $names === null => $role,
            $this->lang === InternalAiLanguage::BN => $names[3],
            $this->lang === InternalAiLanguage::BL => $names[4],
            default => $role,
        };
    }

    /**
     * Why these products were chosen, from facts the catalogue shows and
     * nothing else. No rating, popularity or suitability is claimed.
     *
     * @param  Collection<int, Product>  $products
     */
    private function whyThese(Collection $products, ?float $min, ?float $max, ?int $category, ?int $brand, bool $sorted): string
    {
        $facts = [$this->say('why_stock')];

        if ($max !== null) {
            $facts[] = $this->say('why_max', ['max' => (string) (int) $max]);
        }

        if ($min !== null) {
            $facts[] = $this->say('why_min', ['min' => (string) (int) $min]);
        }

        if ($category !== null) {
            $facts[] = $this->say('why_in', ['name' => (string) Category::whereKey($category)->value('name')]);
        }

        if ($brand !== null) {
            $facts[] = $this->say('why_brand', ['name' => (string) Brand::whereKey($brand)->value('name')]);
        }

        $prices = $products->map(fn (Product $p): float => $this->catalog->price($p));

        if ($sorted && $products->count() > 1) {
            $facts[] = $this->say('why_sorted', ['low' => $this->responses->money($prices->min()), 'high' => $this->responses->money($prices->max())]);
        }

        return $this->say('why', ['facts' => implode(', ', $facts)]);
    }
}
