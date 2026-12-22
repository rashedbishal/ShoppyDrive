<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\SubCategory;
use App\Support\BangladeshDistricts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The read-only understanding layer: rewrites informal, misspelt and mixed
 * wording into words the intent patterns know, and describes a message
 * (intent, confidence, entities). Deterministic; no model, no network.
 *
 * Nothing here may feed a change. Actions are decided from the customer's
 * exact words (HandlesInternalAiActions).
 */
class InternalAiUnderstanding
{
    public const ACTION_INTENTS = ['cart', 'coupon', 'wishlist', 'cancel_order', 'return_request', 'claim_bonus'];

    /** At or above: answer. */
    public const HIGH = 0.7;

    /** At or above: ask what was meant. Below: not understood. */
    public const MEDIUM = 0.4;

    private const COLOURS = ['red', 'blue', 'green', 'black', 'white', 'yellow', 'pink', 'silver', 'gold', 'brown', 'grey', 'gray', 'purple', 'orange'];

    public function __construct(
        private readonly InternalAiVocabulary $vocabulary,
        private readonly InternalAiIntentDetector $detector,
        private readonly InternalAiLanguage $language,
        private readonly InternalAiNumbers $numbers,
        private readonly InternalAiVocabularyLibrary $library,
    ) {}

    /** @var list<string> Option values (colours, sizes) of the products the customer is looking at. */
    private array $contextOptions = [];

    /**
     * Sets the option values of the products on screen for the next messages, so that a short typo
     * such as "rd" can be read as "red" only when what was shown really comes in red.
     *
     * @param  list<string>  $options
     */
    public function useContextOptions(array $options): void
    {
        $this->contextOptions = array_values(array_unique($options));
    }

    /**
     * @param  string  $text  A message from InternalAiLanguage::normalize().
     * @return array{text: string, corrected: array<string, string>}
     */
    public function rewrite(string $text): array
    {
        $vocabulary = $this->vocabulary->all();
        $catalogue = $this->catalogueWords();
        $corrected = [];

        // A budget word typed against its number ("under2000", "budget1500") is two words.
        $text = preg_replace('/(?<![a-z0-9@._\-])((?:[a-z]{2,50})?(?:under|below|within|upto|over|above|around|budget|max|maximum|min|minimum))(\d{2,7})(?![a-z0-9@_\-])/u', '$1 $2', $text) ?? $text;

        foreach (InternalAiLexicon::PHRASES as $phrase => $canonical) {
            $text = $this->replacePhrase($text, $this->language->normalize($phrase), $canonical);
        }

        foreach ([...$vocabulary['synonyms'], ...$vocabulary['corrections']] as $from => $to) {
            $from = (string) $from;

            if (! $this->known($from, $catalogue)) {
                $text = $this->replacePhrase($text, $from, (string) $to);
            }
        }

        // Wording discovered and approved by the vocabulary enrichment: global phrases, then phrases tied to a context word.
        $enriched = $this->vocabulary->enriched();

        foreach ($enriched['synonyms'] as $from => $to) {
            if (! isset($vocabulary['synonyms'][$from]) && ! $this->known((string) $from, $catalogue)) {
                $text = $this->replaceFoldedPhrase($text, (string) $from, (string) $to);
            }
        }

        foreach ($enriched['contextual'] as $rule) {
            if (! $this->known($rule['term'], $catalogue) && array_filter($rule['needs'], fn (string $need): bool => preg_match('/(?<![\p{L}\p{N}])'.preg_quote($need, '/').'(?![\p{L}\p{N}])/u', $text) === 1) !== []) {
                $text = $this->replaceFoldedPhrase($text, $rule['term'], $rule['canonical']);
            }
        }

        $text = $this->applyLibraryPhrases($text, $catalogue);
        $text = $this->applyContexts($text, $catalogue);

        $synonyms = $this->synonyms();
        $libraryTypos = $this->library->typoWords();
        $sounds = null;

        // Whole words only; never inside an order number, email or code.
        $text = preg_replace_callback(
            '/(?<![\p{L}\p{M}\p{N}@._\-])[\p{L}\p{M}]+(?![\p{L}\p{M}\p{N}@_\-])/u',
            function (array $match) use ($synonyms, $catalogue, $libraryTypos, &$corrected, &$sounds): string {
                $word = $match[0];

                // The same word typed without its hyphen ("tshirt") is the listed spelling.
                if (is_string($catalogue[$word] ?? null)) {
                    $corrected[$word] = $catalogue[$word];

                    return $catalogue[$word];
                }

                // A word the catalogue uses, in the singular or the plural, keeps its own meaning.
                if ($this->known($word, $catalogue)) {
                    return $word;
                }

                // A key held down ("traaack", "priiice"): three or more of a letter are two.
                if (preg_match('/([a-z])\1{2,}/', $word) === 1) {
                    $word = (string) preg_replace('/([a-z])\1{2,}/', '$1$1', $word);
                    $single = (string) preg_replace('/([a-z])\1+/', '$1', $word);

                    if ($this->known($single, $catalogue) || isset($synonyms[$single])) {
                        $word = $single;
                    }

                    if ($this->known($word, $catalogue)) {
                        $corrected[$match[0]] = $word;

                        return $word;
                    }
                }

                // Words run together ("trackmyorder", "deliverycharge"): split only into whole known words.
                if (strlen($word) >= 7 && ! $this->known($word, $catalogue) && ! isset($synonyms[$word]) && ! InternalAiEnglishWords::has($word) && ($parts = $this->segment($word, $catalogue, $synonyms)) !== null) {
                    $corrected[$word] = implode(' ', $parts);

                    return implode(' ', $parts);
                }

                // A Bengali word with one letter or vowel sign dropped, added or wrong ("ছতা" for "ছাতা"): the one
                // known word that is a single edit away, or nothing. Tried first: a known word beats a loose sound match
                // with a catalogue word ("ঘড়র" is not "good").
                if (! isset($synonyms[$word]) && preg_match('/^\p{Bengali}{3,}$/u', $word) === 1) {
                    if (($near = InternalAiBengali::nearest($word, $this->bengaliVocabulary($synonyms))) !== null) {
                        $corrected[$word] = $near;
                        $word = $near;
                    }
                }

                // A Bengali spelling of a word this shop's own products use ("স্পিকার"
                // for "Speaker") means that product word, not a generic category.
                if (preg_match('/\p{Bengali}/u', $word) === 1) {
                    $sounds ??= InternalAiBengali::soundIndex(array_keys($catalogue));

                    if (($own = $this->catalogueEnglish($word, $catalogue, $sounds, ! $this->isBengaliWord($word))) !== null) {
                        $corrected[$word] = $own;

                        return $own;
                    }
                }

                // A Bengali word with a case ending ("ছাতার" for "ছাতা") is the word the vocabulary knows.
                if (! isset($synonyms[$word]) && preg_match('/\p{Bengali}/u', $word) === 1) {
                    foreach (InternalAiText::forms($word) as $form) {
                        if ($form !== $word && isset($synonyms[$form])) {
                            $word = $form;

                            break;
                        }
                    }
                }

                // A Bengali word spelt another way ("দাম্ম", "কিন্তে").
                if (! isset($synonyms[$word]) && ($bengali = InternalAiBengali::canonical($word)) !== null) {
                    $corrected[$word] = $bengali;
                    $word = $bengali;
                }

                // A misspelling of a word this shop's products use is that word ("umbrela" for
                // "Umbrella"), not the generic category the library files the misspelling under.
                if (isset($synonyms[$word]) && ($libraryTypos[$word] ?? false) && ($own = $this->correct($word, $catalogue, true)) !== null) {
                    $corrected[$word] = $own;

                    return $own;
                }

                if (isset($synonyms[$word])) {
                    if (($libraryTypos[$word] ?? false) && ! in_array($word, InternalAiLexicon::SYNONYMS[$synonyms[$word]] ?? [], true)) {
                        $corrected[$word] = $synonyms[$word];
                    }

                    return $synonyms[$word];
                }

                // An English product word in Bengali letters ("ব্যাংক" for "bank").
                if (preg_match('/\p{Bengali}/u', $word) === 1 && ! $this->isBengaliWord($word)) {
                    $sounds ??= InternalAiBengali::soundIndex(array_keys($catalogue));
                    $english = null;

                    // "ফ্যানের" is "ফ্যান" with a case ending.
                    foreach (InternalAiText::forms($word) as $form) {
                        $english = InternalAiBengali::englishWord($form, $sounds);

                        if ($english !== null) {
                            break;
                        }
                    }

                    if ($english !== null) {
                        $corrected[$word] = $english;

                        return $english;
                    }
                }

                // "rd one" while a T-shirt that comes in Red is on screen: only the options of what was just shown.
                if (($option = $this->correctOption($word)) !== null) {
                    $corrected[$word] = $option;

                    return $option;
                }

                $fixed = $this->correct($word, $catalogue)
                    ?? (in_array($word, InternalAiLexicon::REAL_WORDS, true) || in_array($word, InternalAiLexicon::SHOP_WORDS, true) ? null : InternalAiBengali::banglish($word));

                // A word the shop's own products use stays that word, even if the library files the same
                // spelling under a general category ("eatbuds" is "earbuds", not "electronic").
                if ($fixed !== null && $this->known($fixed, $catalogue)) {
                    $corrected[$word] = $fixed;

                    return $fixed;
                }

                // A Banglish spelling becomes the listed spelling, then its meaning.
                if ($fixed !== null && isset($synonyms[$fixed])) {
                    $corrected[$word] = $synonyms[$fixed];

                    return $synonyms[$fixed];
                }

                if ($fixed !== null) {
                    $corrected[$word] = $fixed;
                }

                return $fixed ?? $word;
            },
            $text,
        ) ?? $text;

        return ['text' => trim(preg_replace('/\s+/u', ' ', $text) ?? $text), 'corrected' => $corrected];
    }

    /**
     * @return array{primary: ?string, confidence: float, act: string, mode: string, text: string, corrected: array<string, string>, entities: array<string, mixed>, signals: array<string, mixed>, decision: string}
     */
    public function analyse(string $text): array
    {
        $rewritten = $this->rewrite($text);
        $understood = $rewritten['text'];
        $strict = $this->detector->detect($text);
        $approved = $this->approvedIntent($text);
        $loose = $this->detector->detect($understood);
        $library = $this->libraryIntent($understood);

        [$primary, $confidence, $source] = match (true) {
            // "bitcoin price today": a market question is no topic of this shop, whatever "price" suggests.
            in_array($strict, [null, 'availability', 'details'], true) && $this->detector->isMarketQuestion($text) => [null, 0.2, 'none'],
            // "return polify" read literally is a return; once the typo is fixed it asks about the policy.
            // A misspelling is never allowed to turn an information request into a change request.
            $strict !== null && in_array($strict, self::ACTION_INTENTS, true) && $rewritten['corrected'] !== []
                && $loose !== null && ! in_array($loose, [...self::ACTION_INTENTS, 'availability', 'details'], true) => [$loose, 0.8, 'loose'],
            $strict !== null && ! in_array($strict, ['availability', 'details'], true) => [$strict, 0.9, 'strict'],
            $approved !== null => [$approved, 0.8, 'approved'],
            // "show", "want" or "cheap" plus something to shop for.
            in_array($loose, [null, 'availability'], true) && $this->isShoppingRequest($understood) => ['recommend', 0.7, 'inferred'],
            // Curated wording for a topic ("sold out", "restock hobe", "ordered item is wrong").
            $library !== null && in_array($loose, [null, 'availability', 'details'], true) => [$library, 0.75, 'library'],
            // "koto" alone looks like a price question; "dlvry charge koto"
            // is about delivery once the word is understood.
            $strict !== null && ($loose === null || in_array($loose, ['availability', 'details'], true)) => [$strict, 0.9, 'strict'],
            $loose !== null => [$loose, 0.7, 'loose'],
            default => [null, 0.2, 'none'],
        };

        $mode = $this->detector->mode($text, $understood, $primary);

        // Looking for a product is not what "I don't want a bag" or "I bought a watch" says.
        if ($primary === 'recommend' && $source === 'inferred' && in_array($mode, ['refusal', 'negation', 'past', 'future', 'conditional'], true)) {
            [$primary, $confidence, $source] = [null, 0.2, 'none'];
        }

        // "Have you shown me any bags?" asks about this chat, not the shop.
        if (preg_match('/\b(did|have) you (show|shown)\b/u', $text) === 1) {
            [$primary, $confidence, $source] = [null, 0.2, 'none'];
        }

        $entities = $this->entities($understood);
        $signals = ['intent' => $primary, 'source' => $source, 'mode' => $mode, 'entities' => count($entities), 'corrections' => count(array_intersect_key($rewritten['corrected'], array_flip(InternalAiText::tokens($text)))), 'anchored' => $this->namesShopWordAsTyped($understood, $rewritten['corrected'])];
        $ambiguous = in_array($primary, [null, 'availability', 'details'], true) && $entities === [] ? $this->ambiguousTerm($text) : null;

        if ($ambiguous !== null) {
            $signals['ambiguous'] = $ambiguous;
        }

        return [
            'primary' => $primary,
            'confidence' => $confidence,
            'act' => match (true) {
                $this->detector->isNegated($text) => 'refusal',
                $this->detector->isQuestion($text) => 'question',
                $this->detector->isYes($text, 'cancel') || $this->detector->isYes($text, 'return') => 'confirmation',
                in_array($primary, self::ACTION_INTENTS, true) => 'command',
                default => 'statement',
            },
            'mode' => $mode,
            'text' => $understood,
            'corrected' => $rewritten['corrected'],
            'entities' => $entities,
            'signals' => $signals,
            'decision' => InternalAiDecision::decide($signals),
        ];
    }

    /** @return array<string, mixed> Only what the message actually says. */
    public function entities(string $text): array
    {
        $budget = $this->numbers->budget($text);
        $tokens = InternalAiText::tokens($this->language->translateColours($text));
        $district = null;

        foreach (BangladeshDistricts::ALL as $name) {
            if (InternalAiText::contains($text, mb_strtolower($name))) {
                $district = $name;
            }
        }

        // Bengali spellings take endings ("চট্টগ্রামে"), so they match as a prefix.
        foreach (InternalAiLexicon::DISTRICT_ALIASES as $alias => $name) {
            if (str_contains($text, $this->language->normalize($alias))) {
                $district = $name;
            }
        }

        // "ব্যাগ" is the "bag" of the Bags category.
        $words = $text.' '.implode(' ', array_merge(...array_map(fn (string $token): array => $this->language->productForms($token), InternalAiText::tokens($text) ?: [''])));
        $named = fn (string $model): ?string => collect($this->names($model))->first(
            // A one or two letter name would match ordinary words ("a").
            fn (string $name): bool => mb_strlen($name) > 2 && (InternalAiText::contains($words, mb_strtolower($name))
                || InternalAiText::contains($words, Str::singular(mb_strtolower($name)))),
        );

        return array_filter([
            'recipient' => $this->recipient($text),
            'min_price' => $budget['min'],
            'max_price' => $budget['max'],
            // Numbers inside a budget ("under 1000") are money, not a quantity.
            'quantities' => $this->numbers->quantities(preg_replace('/\d+\s*(?:৳|tk\b|taka|টাকা)|(?:৳|tk\b)\s*\d+/u', ' ', $this->numbers->withoutBudget($text)) ?? '')['quantities'],
            'coupon' => preg_match('/(?:\b(?:coupon|promo ?code|voucher|code)|কুপন|কোড|\b(?:apply|use))\s*(?:code\s*)?[:#-]?\s*((?=[a-z0-9]*[a-z])(?=[a-z0-9]*\d)[a-z0-9]{3,})(?![\p{L}\p{M}])/u', $text, $c) === 1 ? strtoupper($c[1]) : null,
            'colour' => array_values(array_intersect($tokens, self::COLOURS))[0] ?? null,
            'size' => preg_match('/(?<![\p{L}\p{N}\-])(xxxl|xxl|xl|xs|(?<=size |সাইজ |saiz |sayz )(?:s|m|l|\d{2}))(?![\p{L}\p{N}\-])/u', $text, $m) === 1 ? $m[1] : null,
            'cheap' => in_array('cheap', $tokens, true) ?: null,
            'category' => $named(Category::class),
            'brand' => $named(Brand::class),
            'district' => $district,
            'order_number' => preg_match('/\bord-[a-z0-9-]{4,}/u', $text, $m) === 1 ? strtoupper($m[0]) : null,
        ], fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /** The role a gift is for ("for my brother", "bhai er jonno", "ভাইয়ের জন্য"), or null. */
    public function recipient(string $text): ?string
    {
        foreach (InternalAiLexicon::RECIPIENTS as $role => [$english, $banglish, $bengali]) {
            if (preg_match('/\b(?:for|to)\s+(?:my|our|a|an|the|his|her)?\s*(?:'.$english.')\b|\bmy\s+(?:'.$english.')\b/u', $text) === 1
                || preg_match('/(?<![a-z])(?:amar|amader)?\s*(?:'.$banglish.')\s*(?:er|r|ke)?\s+(?:jonno|jonne)\b/u', $text) === 1
                || preg_match('/(?:'.$bengali.')(?:র|কে|ের|য়ের|দের)?\s*(?:জন্য|জন্যে)/u', $text) === 1) {
                return $role;
            }
        }

        return null;
    }

    /**
     * A Bengali word the engine already knows (a shop word, a place, a number
     * word), with or without an ending. Such words are never read as an
     * English product name that happens to sound like them.
     */
    /**
     * The English word of a live product, category or brand that a Bengali
     * spelling stands for, by the shop-word list or, for a word that is not an everyday Bengali one, by sound. Null when the
     * shop's catalogue has no such word.
     *
     * @param  array<string, true>  $catalogue
     * @param  array<string, list<string>>  $sounds
     */
    private function catalogueEnglish(string $word, array $catalogue, array $sounds, bool $bySound): ?string
    {
        foreach ($this->language->productForms($word) as $form) {
            if ($form !== $word && isset($catalogue[$form])) {
                return $form;
            }
        }

        foreach ($bySound ? InternalAiText::forms($word) : [] as $form) {
            $english = InternalAiBengali::englishWord($form, $sounds);

            if ($english !== null && isset($catalogue[$english])) {
                return $english;
            }
        }

        return null;
    }

    private function isBengaliWord(string $word): bool
    {
        foreach (InternalAiText::forms($word) as $form) {
            if (in_array($form, InternalAiBengali::TARGETS, true) || in_array($form, InternalAiBengali::NEVER, true)) {
                return true;
            }
        }

        foreach (array_keys(InternalAiLexicon::DISTRICT_ALIASES) as $alias) {
            if (str_starts_with($word, (string) $alias)) {
                return true;
            }
        }

        // Short everyday words only ('কবে' is not 'cube'); longer ones may be English written in Bengali ('ব্যাংক').
        return mb_strlen($word) <= 4 && isset($this->library->compiled()['bengali'][$word]);
    }

    private function approvedIntent(string $text): ?string
    {
        foreach ($this->vocabulary->all()['examples'] as $phrase => $intent) {
            if (InternalAiText::contains($text, (string) $phrase) && array_key_exists((string) $intent, InternalAiVocabulary::INTENTS)) {
                return (string) $intent;
            }
        }

        return null;
    }

    private function isShoppingRequest(string $text): bool
    {
        if (! InternalAiText::has($text, ['show', 'want', 'good', 'cheap', 'buy', 'gift', 'suggest', 'recommend'])) {
            return false;
        }

        $catalogue = $this->catalogueWords();

        foreach (InternalAiText::tokens($text) as $token) {
            foreach ([$token, Str::singular($token), ...$this->language->productForms($token)] as $form) {
                if ($form === 'gift' || isset($catalogue[$form])) {
                    return true;
                }
            }
        }

        return InternalAiText::has($text, ['cheap']);
    }

    /**
     * Whether the shop's own products, categories or brands use this word, as
     * written or as its plural ("lamps" for a "Lamp"). Plain English plurals only.
     *
     * @param  array<string, true>  $catalogue
     */
    private function known(string $word, array $catalogue): bool
    {
        return isset($catalogue[$word])
            || (preg_match('/^[a-z]{4,}s$/', $word) === 1 && isset($catalogue[Str::singular($word)]));
    }

    /**
     * The one word within a typo's distance: one edit for words of 4 to 7
     * letters, two from 8, same first letter. Two candidates mean no change.
     *
     * @param  array<string, true>  $catalogue
     */
    /**
     * The one option of the products on screen that a short mistyped word is a single edit from: "rd" for
     * "red", "bule" for "blue". Real words, and a tie between two options, are left alone.
     */
    private function correctOption(string $word): ?string
    {
        $length = strlen($word);

        if ($this->contextOptions === [] || $length < 2 || $length > 8 || preg_match('/^[a-z]+$/', $word) !== 1
            || in_array($word, $this->contextOptions, true) || in_array($word, ['me', 'my', 'to', 'of', 'in', 'is', 'it', 'do', 'on', 'or', 'an', 'at', 'no', 'we', 'us', 'as', 'be', 'by', 'go', 'he', 'if', 'so', 'up', 'am', 'hi', 'ok', 'ki', 'ke', 'er', 'te', 'na'], true)
            || in_array($word, InternalAiLexicon::SHOP_WORDS, true) || InternalAiEnglishWords::has($word)) {
            return null;
        }

        $found = [];

        foreach ($this->contextOptions as $option) {
            if (strlen($option) >= 3 && $option[0] === $word[0] && abs(strlen($option) - $length) <= 1 && $this->distance($word, $option) === 1) {
                $found[$option] = true;
            }
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    private function correct(string $word, array $catalogue, bool $catalogueOnly = false): ?string
    {
        $length = strlen($word);

        if ($length < 3 || preg_match('/^[a-z]+$/', $word) !== 1 || in_array($word, InternalAiLexicon::REAL_WORDS, true)
            || in_array($word, InternalAiLexicon::SHOP_WORDS, true) || in_array(Str::singular($word), InternalAiLexicon::SHOP_WORDS, true)
            || in_array($word, InternalAiIntentDetector::reservedWords(), true) || in_array($word, InternalAiCommand::verbs(), true)
            || (! $catalogueOnly && InternalAiEnglishWords::has($word)) || ($catalogueOnly && InternalAiEnglishWords::has($word) && ! isset($catalogue[$word]))) {
            return null;
        }

        $allowed = $length >= 8 ? 2 : 1;
        $best = [];

        foreach ($catalogueOnly ? array_keys($catalogue) : [...InternalAiLexicon::SHOP_WORDS, ...InternalAiLexicon::REQUEST_WORDS, ...$this->placeWords(), ...$this->specificationWords(), ...array_keys($catalogue)] as $candidate) {
            $candidate = (string) $candidate;

            if (strlen($candidate) < 4 || $candidate[0] !== $word[0] || abs(strlen($candidate) - $length) > $allowed
                || ($length === 3 && strlen($candidate) !== 4)
                || preg_match('/^[a-z]+$/', $candidate) !== 1) {
                continue;
            }

            $distance = $this->distance($word, $candidate);

            if ($distance <= $allowed) {
                $best[$distance][$candidate] = true;
            }
        }

        if ($best === []) {
            return null;
        }

        ksort($best);
        $closest = array_keys(reset($best));

        // "earbusd" is one edit from "earbuds" and from "earbud": the singular and plural are one word.
        if (count($closest) > 1 && count(array_unique(array_map(fn (string $candidate): string => Str::singular($candidate), $closest))) === 1) {
            usort($closest, fn (string $a, string $b): int => strlen($a) <=> strlen($b));
        } elseif (count($closest) !== 1) {
            return null;
        }

        return Str::singular($word) !== $closest[0] ? (string) $closest[0] : null;
    }

    /**
     * The words of the specification names the shop's products carry ("Battery life", "Water resistance"),
     * so that "batery lyfe" and "resistnce" are read as them. Names only, never the values.
     *
     * @return list<string>
     */
    private function specificationWords(): array
    {
        return Cache::remember('internal-ai:specification-words:'.InternalAiCatalogVersion::current(), 600, function (): array {
            $words = [];

            foreach (Product::query()->visible()->whereNotNull('specifications')->limit(3000)->pluck('specifications') as $specifications) {
                foreach ((array) $specifications as $row) {
                    foreach (InternalAiText::tokens($this->language->normalize((string) (is_array($row) ? ($row['key'] ?? '') : ''))) as $word) {
                        if (preg_match('/^[a-z]{4,}$/', $word) === 1) {
                            $words[$word] = true;
                        }
                    }
                }
            }

            return array_keys($words);
        });
    }

    /**
     * @param  array<string, string>  $synonyms
     * @return list<array{word: string, letters: list<string>, surface: string}> The Bengali words the vocabulary knows, prepared once per vocabulary.
     */
    private function bengaliVocabulary(array $synonyms): array
    {
        static $prepared = [];

        $stamp = count($synonyms).':'.crc32(implode("\n", array_keys($synonyms)));

        return $prepared[$stamp] ??= InternalAiBengali::prepare(array_values(array_filter(array_unique([...array_keys($synonyms), ...InternalAiBengali::TARGETS, ...$this->language->productWords()]), fn (string|int $word): bool => preg_match('/^\p{Bengali}{3,}$/u', (string) $word) === 1)));
    }

    /** @return list<string> One-word district names, lower case, five letters or more. */
    private function placeWords(): array
    {
        static $places = null;

        return $places ??= array_values(array_filter(array_map(
            fn (string $name): string => $this->language->normalize($name),
            [...BangladeshDistricts::ALL, ...array_values(InternalAiLexicon::DISTRICT_ALIASES)],
        ), fn (string $name): bool => preg_match('/^[a-z]{5,}$/', $name) === 1));
    }

    /**
     * The only way a run-together token is read: split into two to four whole words that the assistant
     * already knows (shop, request and catalogue words). The split with the fewest words, then the longest
     * first word wins; two equally good splits mean no split.
     *
     * @param  array<string, true>  $catalogue
     * @param  array<string, string>  $synonyms  Unused: a vocabulary synonym is not a whole word to split on.
     * @return list<string>|null
     */
    private function segment(string $token, array $catalogue, array $synonyms): ?array
    {
        if (preg_match('/^[a-z]{7,60}$/', $token) !== 1) {
            return null;
        }

        static $small = ['me', 'my', 'to', 'of', 'in', 'is', 'it', 'do', 'on', 'or', 'an', 'at', 'no', 'we', 'us', 'i', 'a', 'for', 'the', 'you', 'and', 'can', 'how', 'what', 'all', 'buy', 'any', 'see', 'get', 'tell', 'want', 'need', 'have', 'show', 'give', 'find', 'about', 'with', 'red', 'blue', 'black', 'white', 'green', 'pay', 'much', 'many', 'are', 'was', 'does', 'did', 'got', 'one', 'two', 'its', 'has', 'not', 'dont', 'yes', 'ok', 'please', 'hello', 'under', 'over'];
        $valid = fn (string $part): bool => in_array($part, $small, true)
            || (strlen($part) >= 3 && ($this->known($part, $catalogue) || isset($catalogue[$part]) || in_array($part, InternalAiLexicon::SHOP_WORDS, true)
                || in_array($part, InternalAiLexicon::REQUEST_WORDS, true) || in_array(Str::singular($part), InternalAiLexicon::SHOP_WORDS, true)
                || in_array($part, $this->placeWords(), true) || in_array($part, $this->specificationWords(), true)));

        // Fewest whole words first; for each end of the token, the best splits of what follows (memoised, at most three kept).
        $length = strlen($token);
        $memo = [$length => [[]]];
        $splits = function (int $from) use (&$splits, &$memo, $token, $length, $valid): array {
            if (isset($memo[$from])) {
                return $memo[$from];
            }

            $options = [];

            for ($end = $length; $end > $from; $end--) {
                $part = substr($token, $from, $end - $from);

                if (! $valid($part)) {
                    continue;
                }

                foreach ($splits($end) as $rest) {
                    $options[] = [$part, ...$rest];
                }
            }

            usort($options, fn (array $a, array $b): int => [count($a), -strlen($a[0])] <=> [count($b), -strlen($b[0])]);

            return $memo[$from] = array_slice($options, 0, 3);
        };

        // A split that ends in a one- or two-letter word is more likely a real word cut up than run-together words.
        $options = array_values(array_filter($splits(0), fn (array $parts): bool => count($parts) >= 2 && count($parts) <= 8 && strlen($parts[count($parts) - 1]) >= 3));

        if ($options === []) {
            return null;
        }

        // Two equally good splits mean no split.
        if (isset($options[1]) && count($options[1]) === count($options[0]) && strlen($options[1][0]) === strlen($options[0][0])) {
            return null;
        }

        return $options[0];
    }

    /** Edit distance in which swapping two neighbouring letters counts once. */
    private function distance(string $a, string $b): int
    {
        $rows = [range(0, strlen($b))];

        for ($i = 1; $i <= strlen($a); $i++) {
            $rows[$i] = [$i];

            for ($j = 1; $j <= strlen($b); $j++) {
                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $rows[$i][$j] = min($rows[$i - 1][$j] + 1, $rows[$i][$j - 1] + 1, $rows[$i - 1][$j - 1] + $cost);

                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $rows[$i][$j] = min($rows[$i][$j], $rows[$i - 2][$j - 2] + 1);
                }
            }
        }

        return $rows[strlen($a)][strlen($b)];
    }

    /** @return array<string, string> word => canonical */
    private function synonyms(): array
    {
        $map = [];

        foreach (InternalAiLexicon::SYNONYMS as $canonical => $words) {
            foreach ($words as $word) {
                $map[$this->language->normalize($word)] = $canonical;
            }
        }

        // The curated library ranks below the built-in list: it only adds spellings.
        foreach ($this->library->compiled()['words'] as $word => $canonical) {
            $map[$word] ??= $map[$canonical] ?? $canonical;
        }

        return $map;
    }

    /**
     * Multi-word library wording to its canonical meaning. A phrase made only of
     * words the shop's products use is left alone: it may be a product name.
     *
     * @param  array<string, true>  $catalogue
     */
    private function applyLibraryPhrases(string $text, array $catalogue): string
    {
        $sounds = null;

        $folded = InternalAiText::foldBengali($text);

        foreach ($this->library->compiled()['phrases'] as $phrase => $canonical) {
            $needle = InternalAiText::foldBengali((string) $phrase);

            if (! str_contains($folded, $needle)) {
                continue;
            }

            if (array_filter(InternalAiText::tokens($phrase), fn (string $token): bool => ! $this->known($token, $catalogue)) === []) {
                continue;
            }

            // A phrase that would swap a word of this shop's own products for a general one ("backpack আছে" for
            // "bag") is not applied: the product the customer named is what is looked for.
            $named = array_filter(InternalAiText::tokens($phrase), fn (string $token): bool => strlen($token) >= 4 && $this->known($token, $catalogue)
                && ! in_array($token, InternalAiLexicon::SHOP_WORDS, true));

            if ($named !== [] && array_diff($named, InternalAiText::tokens((string) $canonical)) !== []) {
                continue;
            }

            // A single Bengali word that spells one of this shop's own product words is handled word by word.
            if (! str_contains($phrase, ' ') && preg_match('/\p{Bengali}/u', $phrase) === 1
                && $this->catalogueEnglish($phrase, $catalogue, $sounds ??= InternalAiBengali::soundIndex(array_keys($catalogue)), ! $this->isBengaliWord($phrase)) !== null) {
                continue;
            }

            // The same for a Bengali phrase with several words ("ব্লুটুথ স্পিকার"): when one of its words is how a
            // customer spells a word of this shop's own products, the product word is looked for, not a general topic.
            if (str_contains($phrase, ' ') && $this->spellsShopWord($phrase, $catalogue, $sounds)) {
                continue;
            }

            $text = $this->replaceFoldedPhrase($text, $needle, (string) $canonical);
            $folded = InternalAiText::foldBengali($text);
        }

        return $text;
    }

    /**
     * Whether a Bengali word of the phrase spells a word that the shop's own products, categories or brands use.
     *
     * @param  array<string, true>  $catalogue
     * @param  array<string, list<string>>|null  $sounds
     */
    private function spellsShopWord(string $phrase, array $catalogue, ?array &$sounds): bool
    {
        foreach (InternalAiText::tokens($phrase) as $token) {
            if (preg_match('/\p{Bengali}/u', $token) !== 1) {
                continue;
            }

            if ($this->catalogueEnglish($token, $catalogue, $sounds ??= InternalAiBengali::soundIndex(array_keys($catalogue)), ! $this->isBengaliWord($token)) !== null) {
                return true;
            }
        }

        return false;
    }

    /** Replaces a phrase found in the folded text, at the same place in the text as typed. */
    private function replaceFoldedPhrase(string $text, string $foldedPhrase, string $to): string
    {
        $pattern = '/(?<![\p{L}\p{M}\p{N}@._\-])'.preg_quote($foldedPhrase, '/').'(?![\p{L}\p{M}\p{N}@_\-])/u';

        if (preg_match_all($pattern, InternalAiText::foldBengali($text), $found, PREG_OFFSET_CAPTURE) === 0) {
            return $text;
        }

        foreach (array_reverse($found[0]) as [$match, $offset]) {
            $text = substr_replace($text, $to, $offset, strlen($match));
        }

        return $text;
    }

    /**
     * A word with several meanings takes the one the rest of the message supports.
     *
     * @param  array<string, true>  $catalogue
     */
    private function applyContexts(string $text, array $catalogue): string
    {
        foreach ($this->library->contexts() as $term => $rule) {
            if ($this->known((string) $term, $catalogue) || ! $this->mentionsTerm($text, (string) $term)) {
                continue;
            }

            $case = $this->contextCase($text, $rule);

            if ($case !== null && ($case['canonical'] ?? null) !== null) {
                $text = $this->replacePhrase($text, (string) $term, (string) $case['canonical']);
            }
        }

        return $text;
    }

    /**
     * @param  array<string, mixed>  $rule
     * @return ?array<string, mixed>
     */
    private function contextCase(string $text, array $rule): ?array
    {
        foreach ((array) $rule['cases'] as $case) {
            if (preg_match((string) $case['when'], $text) === 1) {
                return $case;
            }
        }

        return null;
    }

    /** A context term may be one word ("light") or a phrase ("how long"). */
    private function mentionsTerm(string $text, string $term): bool
    {
        return str_contains($term, ' ') ? InternalAiText::contains($text, $term) : InternalAiText::has($text, [$term]);
    }

    /** The topic a message's wording points to, from the curated library. */
    private function libraryIntent(string $text): ?string
    {
        $intents = $this->library->compiled()['intents'];

        if ($intents === []) {
            return null;
        }

        $folded = [];

        foreach ($intents as $phrase => $intent) {
            $folded[InternalAiText::foldBengali((string) $phrase)] ??= $intent;
        }

        $tokens = InternalAiText::tokens(InternalAiText::foldBengali($text));
        $count = count($tokens);

        for ($length = min($count, 8); $length >= 1; $length--) {
            for ($start = 0; $start + $length <= $count; $start++) {
                $phrase = implode(' ', array_slice($tokens, $start, $length));

                if (isset($folded[$phrase])) {
                    return $folded[$phrase];
                }
            }
        }

        return null;
    }

    /** The question that asks which meaning of an ambiguous word was intended. */
    public function clarification(string $term, string $language): ?string
    {
        $ask = $this->library->contexts()[$term]['ask'] ?? null;

        return is_array($ask) ? (string) ($ask[$language] ?? $ask['en'] ?? '') ?: null : null;
    }

    /** An ambiguous word the message gives no context for ("light", "charge"), or null. */
    private function ambiguousTerm(string $text): ?string
    {
        $catalogue = $this->catalogueWords();

        foreach ($this->library->contexts() as $term => $rule) {
            if (isset($rule['ask']) && ! isset($catalogue[$term]) && $this->mentionsTerm($text, (string) $term) && $this->contextCase($text, $rule) === null) {
                return (string) $term;
            }
        }

        return null;
    }

    private function replacePhrase(string $text, string $from, string $to): string
    {
        return preg_replace('/(?<![\p{L}\p{M}\p{N}@._\-])'.preg_quote($from, '/').'(?![\p{L}\p{M}\p{N}@_\-])/u', addcslashes($to, '\\$'), $text) ?? $text;
    }

    /**
     * Whether the customer typed a word of the shop's own products, categories or brands correctly, so
     * that the message is anchored to something real and not wholly guessed at.
     *
     * @param  array<string, string>  $corrected  What was changed: typed word => word used.
     */
    private function namesShopWordAsTyped(string $text, array $corrected): bool
    {
        $catalogue = $this->catalogueWords();
        $guessed = array_flip($corrected);

        foreach (InternalAiText::tokens($text) as $word) {
            if (strlen($word) >= 3 && isset($catalogue[$word]) && ! isset($guessed[$word]) && ! in_array($word, InternalAiLexicon::SHOP_WORDS, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, true> Words of visible products, categories and brands, cached ten minutes. */
    private function catalogueWords(): array
    {
        // Keyed by the catalogue stamp, so an admin edit shows up on the next message; the
        // ten-minute expiry only covers writes that fire no model event.
        return Cache::remember('internal-ai:catalogue-words:'.InternalAiCatalogVersion::current(), 600, function (): array {
            // Names and keywords only: every extra word is another candidate for the spelling
            // corrector, so descriptions, specifications and variant values are searched
            // (InternalAiCatalog::searchListings) but not fed to it.
            $texts = Product::query()->visible()->limit(3000)->get(['name', 'meta_keywords'])
                ->map(fn (Product $product): string => $product->name.' '.$product->meta_keywords)
                ->concat($this->names(Category::class))
                ->concat($this->names(SubCategory::class))
                ->concat($this->names(Brand::class));
            $words = [];

            foreach ($texts as $text) {
                foreach (InternalAiText::tokens($this->language->normalize((string) $text)) as $word) {
                    $words[$word] = true;
                    $words[Str::singular($word)] = true;

                    // "tshirt" is the shop's "t-shirt": the listed spelling is kept as the value.
                    if (str_contains($word, '-') && preg_match('/^[a-z]+(-[a-z]+)+$/', $word) === 1) {
                        $words[str_replace('-', '', $word)] ??= $word;
                    }
                }
            }

            return $words;
        });
    }

    /** @return list<string> */
    private function names(string $model): array
    {
        return Cache::remember('internal-ai:names:'.class_basename($model).':'.InternalAiCatalogVersion::current(), 600, fn (): array => $model::query()->active()->limit(500)->pluck('name')->all());
    }
}
