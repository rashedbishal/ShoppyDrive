<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use Illuminate\Support\Facades\Cache;

/**
 * The built-in vocabulary library: thousands of ways customers say shopping
 * things, kept as data in `Vocabulary/*.php` (one file per domain) and
 * compiled once into lookup tables, so a request never scans the lists.
 *
 * A group is one meaning. Its expressions are listed per language (en, bn,
 * bl for Banglish, mixed) and its misspellings under `typo`:
 *
 *   ['id' => 'discovery.show', 'canonical' => 'show', 'intent' => null,
 *    'en' => [...], 'bn' => [...], 'bl' => [...], 'mixed' => [...], 'typo' => [...]]
 *
 * (`typo_en` holds English misspellings; `typo` Bengali and Banglish ones.)
 * `canonical` is the word the intent patterns already know (the message is
 * rewritten to it for answering); `intent` is a read-only hint used when the
 * wording itself decides the topic ("sold out?" is a stock question). Both
 * are optional. Nothing here is ever applied to the words that decide a
 * change, a refusal or a confirmation: the library is understanding, not
 * authority (see {@see InternalAiVocabularyLibrary::forbiddenWords()}).
 *
 * Context-dependent words ("light", "charge", "free", "ছাড়া") live in
 * `Vocabulary/contexts.php` and are resolved against the whole message.
 */
class InternalAiVocabularyLibrary
{
    /** Bump when the compiled shape changes. */
    private const VERSION = 1;

    public const LANGUAGES = ['en', 'bn', 'bl', 'mixed'];

    /** Domain files, in priority order: an earlier group wins a clash. */
    public const DOMAINS = [
        'discovery', 'price', 'categories', 'attributes', 'availability', 'recommendation', 'cart',
        'delivery', 'payment', 'support', 'conversation', 'spelling',
    ];

    /** @var array<string, mixed>|null */
    private static ?array $memo = null;

    private static ?string $memoKey = null;

    private static ?array $full = null;

    private static ?string $fullKey = null;

    public function __construct(private InternalAiLanguage $language) {}

    /**
     * What a request needs, and nothing else (about a fifth of the whole table,
     * so loading it from the cache stays cheap on shared hosting): `words`
     * (one word => canonical), `phrases` (several words => canonical), `intents`
     * (expression => intent), `contexts` (rules for words whose meaning depends
     * on the message), `bengali` (Bengali words the library itself uses) and
     * `typos` (single-word misspellings).
     *
     * @return array{words: array<string, string>, phrases: array<string, string>, intents: array<string, string>, contexts: array<string, array<string, mixed>>, bengali: array<string, true>, typos: array<string, true>}
     */
    public function compiled(): array
    {
        $key = self::VERSION.':'.$this->fingerprint();

        if (self::$memo !== null && self::$memoKey === $key) {
            return self::$memo;
        }

        self::$memoKey = $key;

        return self::$memo = Cache::remember('internal-ai:vocabulary-library:'.$key, 86400, function (): array {
            $full = $this->inventoryFull();

            return array_diff_key($full, ['meta' => 0, 'clashes' => 0]);
        });
    }

    /**
     * What each expression is, and the clashes found: for the statistics and the
     * tests, never loaded to answer a customer.
     *
     * @return array{meta: array<string, array{language: string, domain: string, group: string, kind: string}>, clashes: list<string>}
     */
    public function inventory(): array
    {
        $full = $this->inventoryFull();

        return ['meta' => $full['meta'], 'clashes' => $full['clashes']];
    }

    /** @return array<string, mixed> */
    private function inventoryFull(): array
    {
        $key = 'internal-ai:vocabulary-inventory:'.self::VERSION.':'.$this->fingerprint();

        if (self::$fullKey === $key && self::$full !== null) {
            return self::$full;
        }

        self::$fullKey = $key;

        return self::$full = Cache::remember($key, 86400, fn (): array => $this->compile());
    }

    /** Changes whenever the built-in vocabulary files change (used to re-check anything derived from them). */
    public function version(): string
    {
        return self::VERSION.':'.$this->fingerprint();
    }

    /** @return array<string, true> Single words that are misspellings, for reporting a correction. */
    public function typoWords(): array
    {
        return $this->compiled()['typos'];
    }

    /** @return list<array<string, mixed>> */
    public function groups(): array
    {
        $groups = [];

        foreach (self::DOMAINS as $domain) {
            foreach ((array) require __DIR__.'/Vocabulary/'.$domain.'.php' as $group) {
                $groups[] = ['domain' => $domain] + $group;
            }
        }

        return $groups;
    }

    /** @return array<string, array<string, mixed>> term => rule */
    public function contexts(): array
    {
        return $this->compiled()['contexts'];
    }

    /**
     * Words the library may never define: they decide a refusal, a confirmation
     * or a change. (Question words are allowed; they only read the original message.)
     *
     * @return list<string>
     */
    public static function forbiddenWords(): array
    {
        return array_values(array_unique([...InternalAiIntentDetector::actionWords(), ...InternalAiCommand::verbs()]));
    }

    /**
     * What is in the library, counted on normalized unique expressions.
     *
     * @return array<string, mixed>
     */
    public function statistics(): array
    {
        $compiled = $this->compiled() + $this->inventory();
        $byLanguage = array_fill_keys(self::LANGUAGES, 0);
        $byKind = ['expression' => 0, 'typo' => 0];
        $byDomain = [];
        $byIntent = [];

        foreach ($compiled['meta'] as $expression => $meta) {
            $byLanguage[$meta['language']]++;
            $byKind[$meta['kind']]++;
            $byDomain[$meta['domain']] = ($byDomain[$meta['domain']] ?? 0) + 1;

            if (isset($compiled['intents'][$expression])) {
                $byIntent[$compiled['intents'][$expression]] = ($byIntent[$compiled['intents'][$expression]] ?? 0) + 1;
            }
        }

        ksort($byDomain);
        ksort($byIntent);

        $contexts = $compiled['contexts'];

        return [
            'unique_expressions' => count($compiled['meta']),
            'by_language' => $byLanguage,
            'typo_variations' => $byKind['typo'],
            'synonym_groups' => count(array_unique([...array_values($compiled['words']), ...array_values($compiled['phrases'])])),
            'groups' => count($this->groups()),
            'by_domain' => $byDomain,
            'by_intent' => $byIntent,
            'contextual_terms' => count($contexts),
            'contextual_expressions' => array_sum(array_map(fn (array $rule): int => count($rule['cases']), $contexts)),
            'ambiguous_terms' => count(array_filter($contexts, fn (array $rule): bool => isset($rule['ask']))),
            'clashes' => $compiled['clashes'],
        ];
    }

    /** @return array<string, mixed> */
    private function compile(): array
    {
        $words = [];
        $phrases = [];
        $intents = [];
        $meta = [];
        $owner = [];
        $clashes = [];
        $forbidden = self::forbiddenWords();

        foreach ($this->groups() as $group) {
            $canonical = isset($group['canonical']) ? $this->language->normalize((string) $group['canonical']) : null;
            $intent = $group['intent'] ?? null;

            foreach ([...self::LANGUAGES, 'typo', 'typo_en'] as $kind) {
                foreach ((array) ($group[$kind] ?? []) as $expression) {
                    $expression = $this->language->normalize((string) $expression);

                    if ($expression === '') {
                        continue;
                    }

                    $isTypo = str_starts_with($kind, 'typo');
                    // The script decides Bengali / mixed; the list only tells English from Banglish.
                    $script = $this->languageOf($expression);
                    $language = match (true) {
                        $kind === 'typo_en' => 'en',
                        $isTypo, in_array($script, ['bn', 'mixed'], true) => $script,
                        default => $kind === 'mixed' ? 'bl' : $kind,
                    };
                    $signature = ($canonical ?? '').'|'.($intent ?? '');

                    // An expression that changes nothing is not vocabulary. A one-word expression
                    // names a topic only when the group says it is distinctive enough to.
                    $hint = $intent !== null && (str_contains($expression, ' ') || ($group['single_word_intent'] ?? false));

                    if ($canonical === null && ! $hint) {
                        continue;
                    }

                    if (isset($owner[$expression])) {
                        if ($owner[$expression] !== $signature) {
                            $clashes[] = $expression.' ('.$owner[$expression].' / '.$signature.')';
                        }

                        continue;
                    }

                    $owner[$expression] = $signature;
                    $meta[$expression] = ['language' => $language, 'domain' => (string) $group['domain'], 'group' => (string) $group['id'], 'kind' => $isTypo ? 'typo' : 'expression'];

                    // Never rewrite wording that carries a refusal, a yes, or a command: the rewrite would drop it.
                    if ($canonical !== null && $canonical !== $expression && array_intersect(InternalAiText::tokens($expression), $forbidden) === []) {
                        if (str_contains($expression, ' ')) {
                            $phrases[$expression] = $canonical;
                        } else {
                            $words[$expression] = $canonical;
                        }
                    }

                    if ($hint) {
                        $intents[$expression] = (string) $intent;
                    }
                }
            }
        }

        // A phrase that would swallow a word with a meaning of its own ("aro valo kichu dekhao"
        // would lose "show") is left to the word-level rewrite, which keeps each meaning.
        $known = [];

        foreach (InternalAiLexicon::SYNONYMS as $canonicalWord => $list) {
            foreach ($list as $listed) {
                $known[$this->language->normalize($listed)] = $canonicalWord;
            }
        }

        // Question words ("কত", "koto", "kobe") also steer the answer ("কত দিন" asks about time), so a phrase never swallows one.
        $questionWords = array_diff(InternalAiIntentDetector::reservedWords(), InternalAiIntentDetector::actionWords());

        foreach ($phrases as $phrase => $canonicalWord) {
            if (array_intersect(InternalAiText::tokens($phrase), $questionWords) !== []) {
                unset($phrases[$phrase]);

                if (! isset($intents[$phrase])) {
                    unset($meta[$phrase]);
                }

                continue;
            }

            foreach (InternalAiText::tokens($phrase) as $token) {
                $meaning = preg_match('/^\d+$/', $token) === 1 ? '#number' : ($known[$token] ?? $words[$token] ?? null);

                if ($meaning !== null && $meaning !== $canonicalWord) {
                    unset($phrases[$phrase]);

                    if (! isset($intents[$phrase])) {
                        unset($meta[$phrase]);
                    }

                    break;
                }
            }
        }

        // Longest phrase first, so "looking to buy" wins over "looking".
        uksort($phrases, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        // Bengali words the library itself uses: real Bengali, so never read as English in Bengali letters ("কবে" is not "cube").
        $bengali = [];

        foreach ($meta as $expression => $info) {
            if (in_array($info['language'], ['bn', 'mixed'], true) && $info['kind'] === 'expression') {
                foreach (InternalAiText::tokens((string) $expression) as $token) {
                    if (preg_match('/^\p{Bengali}+$/u', $token) === 1) {
                        $bengali[$token] = true;
                    }
                }
            }
        }

        $typos = [];

        foreach ($meta as $expression => $info) {
            if ($info['kind'] === 'typo' && ! str_contains((string) $expression, ' ')) {
                $typos[(string) $expression] = true;
            }
        }

        return ['bengali' => $bengali, 'words' => $words, 'phrases' => $phrases, 'intents' => $intents, 'contexts' => $this->contextRules(), 'meta' => $meta, 'clashes' => $clashes, 'typos' => $typos];
    }

    /** @return array<string, array<string, mixed>> */
    private function contextRules(): array
    {
        $rules = [];

        foreach ((array) require __DIR__.'/Vocabulary/contexts.php' as $rule) {
            $rules[$this->language->normalize((string) $rule['term'])] = $rule;
        }

        return $rules;
    }

    private function languageOf(string $expression): string
    {
        $bengali = preg_match('/\p{Bengali}/u', $expression) === 1;
        $latin = preg_match('/[a-z]/', $expression) === 1;

        return match (true) {
            $bengali && $latin => 'mixed',
            $bengali => 'bn',
            default => 'bl',
        };
    }

    /** Changes whenever a vocabulary file does, so the cache never serves an old list. */
    private function fingerprint(): string
    {
        $times = [(string) @filemtime(__FILE__), (string) @filemtime(__DIR__.'/InternalAiLexicon.php')];

        foreach ([...self::DOMAINS, 'contexts'] as $file) {
            $times[] = (string) @filemtime(__DIR__.'/Vocabulary/'.$file.'.php');
        }

        return md5(implode('-', $times));
    }
}
