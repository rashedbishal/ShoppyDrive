<?php

declare(strict_types=1);

namespace App\Services\InternalAi\Hybrid;

use App\Models\Category;
use App\Models\InternalAiLearningObservation;
use App\Models\InternalAiVocabularyTerm;
use App\Services\InternalAi\InternalAiIntentDetector;
use App\Services\InternalAi\InternalAiVocabulary;
use App\Services\InternalAi\InternalAiVocabularyLibrary;
use App\Support\InternalAiHybridConfig;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The learning half of the hybrid: turns a validated Groq interpretation into a reusable local pattern (a set of
 * rare words plus the category they were used with), reuses such patterns before Groq is ever considered, and promotes
 * or retires them from the evidence. A pattern is data, not code: words + context -> a plain rewrite the existing
 * engine already understands ("water resistant watch").
 */
final class HybridLearning
{
    private const CACHE_KEY = 'internal-ai:hybrid:patterns';

    public function __construct(
        private readonly GroqInterpreter $groq,
        private readonly HybridStats $stats,
        private readonly InternalAiVocabularyLibrary $library,
        private readonly InternalAiVocabulary $vocabulary,
    ) {}

    /**
     * A learned pattern that explains the message, with no Groq call: [rewritten text, term id], or null.
     *
     * @return array{text: string, term_id: int}|null
     */
    public function reuse(string $message, ?string $category): ?array
    {
        $tokens = array_flip($this->groq->significantTokens($message));
        $best = [];
        $builtIn = $this->library->compiled()['words'];
        $floor = (float) InternalAiHybridConfig::get('min_confidence');
        $rare = null;

        foreach ($this->patterns() as $pattern) {
            if ($pattern['tokens'] === [] || array_diff($pattern['tokens'], array_keys($tokens)) !== []) {
                continue;
            }

            // The built-in vocabulary always wins: a pattern whose word it now understands is never used.
            if (array_intersect($pattern['tokens'], array_keys($builtIn)) !== []) {
                continue;
            }

            // Only an admin's approval may outweigh a low stored confidence.
            if (! $pattern['reviewed'] && $pattern['confidence'] < $floor) {
                continue;
            }

            // The same words in another context (a different category) are another meaning: not reused.
            if ($pattern['category'] !== null && ($category === null || Str::lower($category) !== $pattern['category'])) {
                continue;
            }

            // A trial pattern (one Groq answer so far) covers only its own phrase: a message that adds another unfamiliar
            // word is a different question and is not read through it. Only repeat evidence widens a pattern.
            if ($pattern['status'] === InternalAiVocabularyTerm::PROVISIONAL && ! $pattern['reviewed']) {
                $rare ??= $this->patternTokens($message, $category !== null ? $this->groq->realCategory($category) : null);

                if (array_diff($rare, $pattern['tokens']) !== []) {
                    continue;
                }
            }

            $best[count($pattern['tokens'])][] = $pattern;
        }

        if ($best === []) {
            return null;
        }

        krsort($best);
        $top = reset($best);

        if (count(array_unique(array_column($top, 'text'))) !== 1) {
            return null;
        }

        return ['text' => $top[0]['text'], 'term_id' => $top[0]['id']];
    }

    /**
     * The plain wording the existing engine should answer instead, built only from validated parts, or null when Groq's
     * answer cannot be used (unsure, unsupported intent, a category or attribute the shop does not have).
     *
     * @param  array<string, mixed>  $answer
     */
    public function rewriteFor(array $answer): ?string
    {
        if ($answer['confidence'] < (float) InternalAiHybridConfig::get('min_confidence') || $answer['clarify']) {
            return null;
        }

        if (isset(GroqInterpreter::FIXED_INTENTS[$answer['intent']])) {
            return GroqInterpreter::FIXED_INTENTS[$answer['intent']];
        }

        if (! in_array($answer['intent'], ['product_search', 'product_detail'], true)) {
            return null;
        }

        $category = $this->groq->realCategory($answer['category']);

        if ($category === null) {
            return null;
        }

        $attribute = $answer['attribute'] !== null ? Str::lower($answer['attribute']) : null;

        if ($attribute !== null && (preg_match('/^[\p{L} ]{3,40}$/u', $attribute) !== 1 || $this->vocabulary->rejection($attribute) !== null || ! $this->groq->attributeInCatalogue($attribute))) {
            return null;
        }

        return trim(($attribute !== null ? $attribute.' ' : '').Str::lower($category->name));
    }

    /** Evidence for a pattern that has just been reused. */
    public function reused(int $termId): void
    {
        $this->stats->add('learned_reused');
        $observation = InternalAiLearningObservation::where('term_id', $termId)->first();

        if ($observation !== null) {
            $this->touch($observation);
        }
    }

    /**
     * Stores what a Groq answer taught, once the local engine has really answered with it.
     *
     * @param  array<string, mixed>  $answer  GroqInterpreter::interpret()
     */
    public function learn(string $message, array $answer, string $rewrite, string $language): void
    {
        $cfg = InternalAiHybridConfig::all();
        $category = $answer['category'] !== null ? $this->groq->realCategory($answer['category']) : null;
        $tokens = $this->patternTokens($message, $category);
        $reason = match (true) {
            $answer['confidence'] < $cfg['min_confidence'] || $answer['clarify'] => 'Groq was not sure enough.',
            count($tokens) < 2 => 'Too few distinctive words to make a safe pattern.',
            $this->hasActionWord($tokens) => 'Contains a word that means an action.',
            default => null,
        };

        if ($reason !== null) {
            $this->stats->add('learned_rejected');

            return;
        }

        $hash = sha1(implode(' ', $tokens));
        try {
            // The unique key cannot stop two requests creating the same row when category or attribute is empty
            // (empty values never collide), so one phrase is recorded by one request at a time.
            Cache::lock('internal-ai:hybrid:learn:'.$hash, 15)->block(5, fn () => $this->record($answer, $rewrite, $language, $message, $tokens, $category, $hash, $cfg));
        } catch (LockTimeoutException) {
            // Learning is optional: the customer already has their answer.
        }
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  list<string>  $tokens
     * @param  array<string, mixed>  $cfg
     */
    private function record(array $answer, string $rewrite, string $language, string $message, array $tokens, ?Category $category, string $hash, array $cfg): void
    {
        $key = ['phrase_hash' => $hash, 'intent' => $answer['intent'], 'category' => $category?->name, 'attribute' => $answer['attribute'] !== null ? Str::lower($answer['attribute']) : null];
        $observation = InternalAiLearningObservation::firstWhere($key);
        $isNew = $observation === null;

        if ($isNew) {
            try {
                $observation = InternalAiLearningObservation::create($key + [
                    'phrase' => mb_substr($this->groq->sanitise($message) ?? implode(' ', $tokens), 0, 160), 'language' => $language, 'interpretation' => $rewrite,
                    'context_terms' => $category !== null ? [Str::lower($category->name)] : [], 'seen_days' => [now()->toDateString()], 'confidence' => $answer['confidence'], 'status' => InternalAiLearningObservation::PROVISIONAL,
                    'tokens_in' => $answer['tokens_in'], 'tokens_out' => $answer['tokens_out'], 'first_seen_at' => now(), 'last_seen_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                $observation = InternalAiLearningObservation::firstWhere($key);
                $isNew = false;
            }
        }

        if (! $isNew) {
            $observation->forceFill(['groq_calls' => $observation->groq_calls + 1, 'tokens_in' => $observation->tokens_in + $answer['tokens_in'], 'tokens_out' => $observation->tokens_out + $answer['tokens_out']]);
            $this->touch($observation);
        }

        // Two meanings for the same words are a conflict: neither may be used until an admin picks one.
        $rivals = InternalAiLearningObservation::where('phrase_hash', $hash)->where('category', $category?->name)->where('id', '!=', $observation->id)->whereIn('status', [InternalAiLearningObservation::PROVISIONAL, InternalAiLearningObservation::ACTIVE])->get()
            ->filter(fn (InternalAiLearningObservation $row): bool => $row->intent !== $answer['intent'] || $row->attribute !== $key['attribute']);

        if ($rivals->isNotEmpty() && $observation->status !== InternalAiLearningObservation::REJECTED) {
            foreach ($rivals->push($observation) as $row) {
                $this->setStatus($row, InternalAiLearningObservation::PENDING, 'The same words were read two different ways.');

                if ($row->term_id !== null) {
                    // The pattern stops being used straight away, not at the next daily review.
                    InternalAiVocabularyTerm::whereKey($row->term_id)->update(['status' => InternalAiVocabularyTerm::PENDING, 'status_reason' => 'The same words were read two different ways.', 'expires_at' => null]);
                }
            }

            $this->flush();

            return;
        }

        if ($observation->term_id !== null || $observation->status !== InternalAiLearningObservation::PROVISIONAL) {
            return;
        }

        $term = InternalAiVocabularyTerm::query()->firstOrCreate(
            ['normalized_term' => mb_substr(implode(' ', $tokens), 0, 60), 'canonical_key' => mb_substr(Str::lower($rewrite), 0, 100), 'language' => $language],
            [
                'term' => mb_substr(implode(' ', $tokens), 0, 60), 'canonical' => mb_substr($rewrite, 0, 100), 'vocabulary_type' => 'learned_pattern', 'pattern_tokens' => $tokens,
                'context_words' => $category !== null ? [Str::lower($category->name)] : [], 'category_id' => $category?->id, 'source' => 'groq_assist', 'source_ref' => 'observation:'.$observation->id,
                'license' => 'internal', 'confidence' => $answer['confidence'], 'status' => InternalAiVocabularyTerm::PROVISIONAL, 'status_reason' => 'On trial: needs repeat evidence.',
                'expires_at' => now()->addDays((int) $cfg['provisional_days']),
            ],
        );
        $observation->forceFill(['term_id' => $term->id])->save();
        $this->stats->add('learned_created');
        $this->flush();
    }

    /**
     * The daily review: lapse old trials, promote what the evidence supports, send conflicts and stale patterns back to review.
     *
     * @return array<string, int>
     */
    public function review(): array
    {
        $cfg = InternalAiHybridConfig::all();
        $out = ['lapsed' => 0, 'promoted' => 0, 'returned' => 0, 'checked' => 0];

        foreach (InternalAiLearningObservation::whereIn('status', [InternalAiLearningObservation::PROVISIONAL, InternalAiLearningObservation::ACTIVE])->get() as $row) {
            $out['checked']++;
            $term = $row->term;

            if ($term === null) {
                $this->setStatus($row, InternalAiLearningObservation::LAPSED, 'Its pattern is gone.');

                continue;
            }

            $problem = $this->problem($row, $term);

            if ($problem !== null) {
                $this->setStatus($row, InternalAiLearningObservation::PENDING, $problem);
                $term->forceFill(['status' => InternalAiVocabularyTerm::PENDING, 'status_reason' => $problem, 'expires_at' => null])->save();
                $out['returned']++;

                continue;
            }

            if ($row->status === InternalAiLearningObservation::PROVISIONAL) {
                $days = count((array) $row->seen_days);

                if ($row->occurrences >= $cfg['promote_min_occurrences'] && $days >= $cfg['promote_min_days'] && $term->reviewed_at === null) {
                    $term->forceFill(['status' => InternalAiVocabularyTerm::ACTIVE, 'status_reason' => 'Seen '.$row->occurrences.' times on '.$days.' days.', 'expires_at' => null, 'last_verified_at' => now()])->save();
                    $this->setStatus($row, InternalAiLearningObservation::ACTIVE, 'Promoted by repeat evidence.');
                    $this->stats->add('learned_promoted');
                    $out['promoted']++;
                } elseif ($term->expires_at !== null && $term->expires_at->isPast()) {
                    $term->forceFill(['status' => InternalAiVocabularyTerm::DEACTIVATED, 'status_reason' => 'Trial ended without enough evidence.'])->save();
                    $this->setStatus($row, InternalAiLearningObservation::LAPSED, 'Trial ended without enough evidence.');
                    $out['lapsed']++;
                }
            } else {
                $term->forceFill(['last_verified_at' => now()])->save();
            }
        }

        InternalAiLearningObservation::whereIn('status', [InternalAiLearningObservation::LAPSED, InternalAiLearningObservation::REJECTED])->where('updated_at', '<', now()->subDays(90))->delete();
        $this->flush();

        return $out;
    }

    public function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * Words of the message that are not already understood: these identify the phrase.
     *
     * @return list<string>
     */
    public function patternTokens(string $message, ?Category $category): array
    {
        $compiled = $this->library->compiled();
        $known = array_flip(array_merge(array_keys($compiled['words']), array_values($compiled['words']), $category !== null ? $this->groq->significantTokens($category->name) : []));
        $stop = array_flip(['ache', 'ase', 'kono', 'ki', 'na', 'er', 'te', 'ta', 'ar', 'a', 'an', 'the', 'is', 'are', 'do', 'you', 'have', 'any', 'for', 'me', 'my', 'i', 'to', 'of', 'in', 'on', 'with', 'emon', 'kache', 'apnader', 'apnar', 'amar', 'hoy', 'ase', 'আছে', 'কি', 'না', 'এমন', 'আপনাদের', 'কাছে', 'কোনো']);
        $tokens = [];

        foreach ($this->groq->significantTokens($message) as $token) {
            if (! isset($known[$token]) && ! isset($stop[$token]) && ! is_numeric($token) && mb_strlen($token) >= 3) {
                $tokens[$token] = true;
            }
        }

        return array_slice(array_keys($tokens), 0, 6);
    }

    /** @param list<string> $tokens */
    private function hasActionWord(array $tokens): bool
    {
        $actions = array_flip(array_map('mb_strtolower', InternalAiIntentDetector::reservedWords()));

        foreach ($tokens as $token) {
            if (isset($actions[$token]) || $this->vocabulary->rejection($token) !== null) {
                return true;
            }
        }

        return false;
    }

    /** Why a stored pattern can no longer be trusted, or null. */
    private function problem(InternalAiLearningObservation $row, InternalAiVocabularyTerm $term): ?string
    {
        if ($row->category !== null && ! Category::where('name', $row->category)->where('is_active', true)->exists()) {
            return 'Its category no longer exists.';
        }

        if ($row->attribute !== null && ! $this->groq->attributeInCatalogue($row->attribute)) {
            return 'No product mentions this attribute any more.';
        }

        $compiled = $this->library->compiled();

        foreach ((array) $term->pattern_tokens as $token) {
            if (isset($compiled['words'][$token])) {
                return 'The built-in vocabulary now understands "'.$token.'".';
            }
        }

        $clash = InternalAiLearningObservation::where('phrase_hash', $row->phrase_hash)->where('category', $row->category)->where('id', '!=', $row->id)->whereIn('status', [InternalAiLearningObservation::PROVISIONAL, InternalAiLearningObservation::ACTIVE])->exists();

        return $clash ? 'The same words were read two different ways.' : null;
    }

    private function touch(InternalAiLearningObservation $row): void
    {
        $days = (array) $row->seen_days;
        $today = now()->toDateString();

        if (! in_array($today, $days, true)) {
            $days[] = $today;
        }

        $row->forceFill(['occurrences' => $row->occurrences + 1, 'last_seen_at' => now(), 'seen_days' => array_slice($days, -30)])->save();
    }

    private function setStatus(InternalAiLearningObservation $row, string $status, string $reason): void
    {
        $row->forceFill(['status' => $status, 'status_reason' => mb_substr($reason, 0, 190)])->save();
    }

    /** @return list<array{id: int, tokens: list<string>, category: ?string, text: string, status: string, confidence: float, reviewed: bool}> */
    private function patterns(): array
    {
        try {
            return $this->loadPatterns();
        } catch (\Throwable) {
            // Missing tables must never stop a customer being answered.
            return [];
        }
    }

    /** @return list<array{id: int, tokens: list<string>, category: ?string, text: string, status: string, confidence: float, reviewed: bool}> */
    private function loadPatterns(): array
    {
        return Cache::remember(self::CACHE_KEY, 300, fn (): array => InternalAiVocabularyTerm::query()->where('vocabulary_type', 'learned_pattern')
            ->where(fn ($q) => $q->where('status', InternalAiVocabularyTerm::ACTIVE)->orWhere(fn ($t) => $t->where('status', InternalAiVocabularyTerm::PROVISIONAL)->where('expires_at', '>', now())))
            ->get(['id', 'pattern_tokens', 'context_words', 'canonical', 'status', 'confidence', 'reviewed_at'])
            ->map(fn (InternalAiVocabularyTerm $t): array => ['id' => $t->id, 'tokens' => array_values(array_filter((array) $t->pattern_tokens, 'is_string')), 'category' => ((array) $t->context_words)[0] ?? null, 'text' => $t->canonical, 'status' => $t->status, 'confidence' => (float) $t->confidence, 'reviewed' => $t->reviewed_at !== null])->all());
    }
}
