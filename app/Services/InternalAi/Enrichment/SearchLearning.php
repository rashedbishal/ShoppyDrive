<?php

declare(strict_types=1);

namespace App\Services\InternalAi\Enrichment;

use App\Models\Brand;
use App\Models\Category;
use App\Models\InternalAiVocabularyTerm;
use App\Models\Product;
use App\Models\SubCategory;
use App\Services\InternalAi\InternalAiUnknownLog;
use App\Services\InternalAi\InternalAiVocabularyLibrary;
use Illuminate\Support\Str;

/**
 * Suggests spellings customers keep using for a catalogue word. The only input is the assistant's existing
 * anonymised "not understood" log (no account, session, IP, contact detail or whole message is kept there, and
 * entries expire in 30 days); only single words seen at least N times are considered, and only when exactly one
 * catalogue word is a close spelling of them. A suggestion is always PENDING: customer text is never trusted.
 */
final class SearchLearning
{
    public function __construct(
        private readonly InternalAiUnknownLog $log,
        private readonly InternalAiVocabularyLibrary $library,
        private readonly CandidateValidator $validator,
    ) {}

    /** @return int number of suggestions stored or refreshed */
    public function learn(): int
    {
        $counts = [];

        foreach ($this->log->entries() as $entry) {
            foreach (array_unique(preg_split('/[^\p{L}]+/u', mb_strtolower((string) $entry['message']), -1, PREG_SPLIT_NO_EMPTY) ?: []) as $word) {
                if (preg_match('/^[a-z]{5,20}$/', $word) === 1) {
                    $counts[$word] = ($counts[$word] ?? 0) + (int) $entry['count'];
                }
            }
        }

        $counts = array_filter($counts, fn (int $count): bool => $count >= (int) config('internal_ai_enrichment.learning_min_count', 3));

        if ($counts === []) {
            return 0;
        }

        $targets = $this->targets();
        $known = $this->library->compiled();
        $stored = 0;

        foreach ($counts as $word => $count) {
            if (isset($targets[Str::singular($word)]) || isset($known['words'][$word]) || isset($known['typos'][$word])) {
                continue;
            }

            $near = array_keys(array_filter($targets, fn (array $row, string $target): bool => $target[0] === $word[0]
                && levenshtein($word, $target) <= (strlen($target) >= 8 ? 2 : 1), ARRAY_FILTER_USE_BOTH));

            if (count($near) !== 1) {
                continue;
            }

            $target = $targets[$near[0]];
            $verdict = $this->validator->assess(
                ['term' => $word, 'language' => 'en', 'match' => 'customer', 'top_matches_query' => true, 'top_label' => $target['name'], 'entities' => 1, 'source' => 'customer_search'],
                ['canonical' => $target['name'], 'query' => $target['name'], 'type' => $target['type'], 'category_id' => $target['category_id']],
            );

            if (in_array($verdict['action'], ['skip', 'reject'], true)) {
                continue;
            }

            $key = ['normalized_term' => $verdict['normalized'], 'canonical_key' => $this->validator->normalize($target['name']), 'language' => 'en'];

            // Only ever adds: a word already known (found by discovery, or decided by an admin) is left exactly as it is.
            if (InternalAiVocabularyTerm::query()->where($key)->exists()) {
                continue;
            }

            InternalAiVocabularyTerm::query()->create($key + [
                'term' => $word, 'canonical' => Str::limit($target['name'], 100, ''), 'vocabulary_type' => $verdict['type'], 'category_id' => $target['category_id'],
                'source' => 'customer_search', 'source_ref' => 'seen '.$count.' times (anonymised)', 'license' => null, 'confidence' => 0.4,
                'status_reason' => 'Customers keep typing this; needs an admin to confirm.', 'last_verified_at' => now(), 'status' => InternalAiVocabularyTerm::PENDING],
            );
            $stored++;
        }

        return $stored;
    }

    /** @return array<string, array{name: string, type: string, category_id: int|null}> catalogue word => where it comes from */
    private function targets(): array
    {
        $out = [];
        $add = function (string $name, string $type, ?int $categoryId) use (&$out): void {
            foreach (preg_split('/[^\p{L}]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                // Singular and plural are one target, and the first (a category before a product) wins.
                if (preg_match('/^[a-z]{4,20}$/', $word) === 1) {
                    $out[Str::singular($word)] ??= ['name' => $name, 'type' => $type, 'category_id' => $categoryId];
                }
            }
        };

        Category::query()->limit(300)->get(['id', 'name'])->each(fn (Category $c) => $add($c->name, 'category', $c->id));
        SubCategory::query()->limit(500)->get(['id', 'name', 'category_id'])->each(fn (SubCategory $s) => $add($s->name, 'subcategory', $s->category_id));
        Brand::query()->limit(300)->get(['id', 'name'])->each(fn (Brand $b) => $add($b->name, 'brand', null));
        Product::query()->visible()->limit(1000)->get(['id', 'name', 'category_id'])->each(fn (Product $p) => $add($p->name, 'product', $p->category_id));

        return $out;
    }
}
