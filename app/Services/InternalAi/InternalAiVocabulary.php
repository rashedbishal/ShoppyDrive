<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use App\Models\InternalAiVocabularyTerm;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Wording the shop owner approved in Admin > AI Assistant > Internal AI
 * language. Stored in one Setting row. It can add ways of asking for
 * information; it cannot add an action, a confirmation or a refusal, because
 * it is only applied to the read-only understanding of a message.
 */
class InternalAiVocabulary
{
    public const SETTING_KEY = 'internal_ai_vocabulary';

    public const MAX_ENTRIES = 100;

    /** Intents an approved example phrase may point to: all read-only. */
    public const INTENTS = [
        'availability' => 'Price and stock', 'details' => 'Product details', 'recommend' => 'Suggestions', 'shipping' => 'Delivery',
        'payment' => 'Payment', 'return_policy' => 'Return policy', 'offers' => 'Offers', 'order_status' => 'Order status',
        'store_info' => 'Shop information', 'contact_info' => 'Contact details', 'about_us' => 'About the shop', 'human' => 'Contact a person', 'categories' => 'Categories', 'greeting' => 'Greeting',
        'thanks' => 'Thanks', 'help' => 'What can you do',
    ];

    /** Fixed replies that may be reworded (none carries live data). */
    public const REPLIES = ['greeting' => 'Greeting', 'thanks' => 'Thanks', 'not_understood' => 'Not understood', 'store_info' => 'Shop information'];

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    /** A draft being previewed in Admin: used instead of the saved wording, never stored. */
    private static ?array $draft = null;

    /** @return array{synonyms: array<string, string>, corrections: array<string, string>, examples: array<string, string>, replies: array<string, array{en?: string, bn?: string}>} */
    public function all(): array
    {
        $stored = self::$draft ?? $this->data ??= (array) (Setting::where('key', self::SETTING_KEY)->first()?->value ?? []);

        return [
            'synonyms' => (array) ($stored['synonyms'] ?? []),
            'corrections' => (array) ($stored['corrections'] ?? []),
            'examples' => (array) ($stored['examples'] ?? []),
            'replies' => (array) ($stored['replies'] ?? []),
        ];
    }

    private const ENRICHED_VERSION_KEY = 'internal-ai:enriched-vocabulary-version';

    /**
     * Wording found by the self-enrichment (Admin > AI Assistant > Vocabulary discovery) and approved, automatically or by
     * an admin: `synonyms` (phrase => the catalogue name it means) and `contextual` (the same, applied only when the message
     * also holds one of `needs`). Read-only understanding like the rest; it cannot add an action. Empty, never an error,
     * when the table or cache is unavailable, so the assistant keeps working on its built-in and admin-approved wording.
     *
     * @return array{synonyms: array<string, string>, contextual: list<array{term: string, canonical: string, needs: list<string>}>}
     */
    public function enriched(): array
    {
        try {
            $library = app(InternalAiVocabularyLibrary::class);
            $key = 'internal-ai:enriched-vocabulary:'.Cache::get(self::ENRICHED_VERSION_KEY, '0').':'.$library->version();

            return Cache::rememberForever($key, function () use ($library): array {
                $synonyms = [];
                $contextual = [];
                // The built-in vocabulary always wins: a word it learned after a term was approved is dropped here, whatever the term's status.
                $builtIn = [];

                $compiled = $library->compiled();

                foreach ([...array_keys($compiled['words']), ...array_keys($compiled['phrases']), ...array_values($compiled['words']), ...array_values($compiled['phrases'])] as $word) {
                    $builtIn[InternalAiText::foldBengali((string) $word)] = true;
                }

                foreach (InternalAiVocabularyTerm::query()->where('status', InternalAiVocabularyTerm::ACTIVE)->where('vocabulary_type', '!=', 'learned_pattern')->orderByDesc('confidence')->get(['normalized_term', 'canonical_key', 'context_words']) as $term) {
                    if (isset($builtIn[InternalAiText::foldBengali($term->normalized_term)])) {
                        continue;
                    }

                    $needs = array_values(array_filter((array) $term->context_words, 'is_string'));
                    $needs === []
                        ? $synonyms[$term->normalized_term] ??= $term->canonical_key
                        : $contextual[] = ['term' => $term->normalized_term, 'canonical' => $term->canonical_key, 'needs' => $needs];
                }

                return ['synonyms' => $synonyms, 'contextual' => $contextual];
            });
        } catch (\Throwable) {
            return ['synonyms' => [], 'contextual' => []];
        }
    }

    public static function flushEnriched(): void
    {
        try {
            Cache::forever(self::ENRICHED_VERSION_KEY, (string) hrtime(true));
        } catch (\Throwable) {
            // The next cache expiry picks the change up.
        }
    }

    public function reply(string $key, string $language): ?string
    {
        $text = $this->all()['replies'][$key][$language] ?? null;

        return is_string($text) && $text !== '' ? $text : null;
    }

    /**
     * Runs $callback with this wording in place of the saved wording.
     *
     * @param  array<string, mixed>  $draft
     */
    public function previewing(array $draft, \Closure $callback): mixed
    {
        self::$draft = $draft;

        try {
            return $callback();
        } finally {
            self::$draft = null;
        }
    }

    public function forget(): void
    {
        $this->data = null;
    }

    /**
     * Why a word or phrase cannot be approved, or null when it can. An example
     * phrase may contain question words ("pathate koto"); it redefines none.
     */
    public function rejection(string $phrase, bool $example = false): ?string
    {
        if (preg_match('/^[\p{L}\p{M}\p{N} ]{2,60}$/u', $phrase) !== 1) {
            return 'Use 2 to 60 letters, numbers and spaces.';
        }

        $tokens = InternalAiText::tokens($phrase);

        if (count($tokens) > 6 || preg_match('/\p{L}/u', $phrase) !== 1) {
            return 'Use at most 6 words, with letters.';
        }

        $words = $example ? InternalAiIntentDetector::actionWords() : InternalAiIntentDetector::reservedWords();
        $reserved = array_intersect($tokens, [...$words, ...InternalAiCommand::verbs()]);

        return $reserved === [] ? null : 'These words decide actions or refusals and cannot be redefined: '.implode(', ', $reserved).'.';
    }
}
