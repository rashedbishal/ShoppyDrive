<?php

declare(strict_types=1);

namespace App\Services\InternalAi\Enrichment;

use App\Jobs\EnrichInternalAiVocabularyJob;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InternalAiEnrichmentRun;
use App\Models\InternalAiVocabularyTerm;
use App\Models\Product;
use App\Models\SubCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Finds, checks and stores vocabulary for one catalogue entity. Runs only in queued jobs or the daily command,
 * never inside an admin's save request. Running it twice changes nothing (one row per term/meaning/language,
 * and an admin's decision is never overwritten), and it never touches products, prices or specifications.
 */
final class VocabularyEnricher
{
    public function __construct(
        private readonly ExternalVocabularySources $sources,
        private readonly CandidateValidator $validator,
    ) {}

    public static function modelFor(string $type): ?string
    {
        return ['category' => Category::class, 'subcategory' => SubCategory::class, 'product' => Product::class, 'brand' => Brand::class,
            'attribute' => Attribute::class, 'attribute_value' => AttributeValue::class][$type] ?? null;
    }

    public static function typeOf(Model $model): ?string
    {
        return match (true) {
            $model instanceof Category => 'category',
            $model instanceof SubCategory => 'subcategory',
            $model instanceof Product => 'product',
            $model instanceof Brand => 'brand',
            $model instanceof Attribute => 'attribute',
            $model instanceof AttributeValue => 'attribute_value',
            default => null,
        };
    }

    /**
     * Runs one enrichment and records it. Never throws for an unavailable source: the run is marked failed/partial.
     * Does nothing at all while the feature is switched off, and skips a subject that another worker is already on.
     */
    public function enrich(string $type, int $id, int $attempt = 1): InternalAiEnrichmentRun
    {
        $class = self::modelFor($type);
        $run = InternalAiEnrichmentRun::create(['subject_type' => $type, 'subject_id' => $id, 'status' => 'running', 'attempts' => $attempt, 'started_at' => now()]);

        if (! config('internal_ai_enrichment.enabled')) {
            return $this->finish($run, 'skipped', 0, 0, 0, 'Enrichment is switched off.');
        }

        // A second worker on the same subject (an old job, a manual click and the daily sweep at once) would only repeat work.
        $busy = InternalAiEnrichmentRun::query()->where('subject_type', $type)->where('subject_id', $id)->where('status', 'running')
            ->where('id', '<', $run->id)->where('started_at', '>=', now()->subMinutes(10))->exists();

        if ($busy) {
            return $this->finish($run, 'skipped', 0, 0, 0, 'Another run for this record is in progress.');
        }

        $model = $class === null ? null : $class::query()->find($id);

        if ($model === null) {
            return $this->finish($run, 'skipped', 0, 0, 0, 'The record no longer exists.');
        }

        try {
            return $this->discover($run, $type, $model);
        } catch (\Throwable $e) {
            report($e);

            return $this->finish($run, 'failed', 0, 0, 0, Str::limit('Unexpected error: '.$e->getMessage(), 480, ''));
        }
    }

    private function discover(InternalAiEnrichmentRun $run, string $type, Model $model): InternalAiEnrichmentRun
    {
        $lookups = $this->lookups($type, $model);
        $deadline = microtime(true) + (float) config('internal_ai_enrichment.job_budget_seconds', 25);
        $found = $activated = $pending = 0;
        $reached = $attempted = 0;
        $limited = false;

        foreach ($lookups as $lookup) {
            if (microtime(true) > $deadline) {
                break;
            }

            $attempted++;
            $result = $this->sources->lookup((string) $lookup['query']);
            $reached += $result['ok'] ? 1 : 0;
            $limited = $limited || $result['limited'];
            $seen = [];

            foreach ($result['candidates'] as $candidate) {
                if ($lookup['type'] === 'brand' && preg_match('/brand|company|manufactur|corporation|business|enterprise/i', (string) $candidate['description']) !== 1) {
                    continue;
                }

                $verdict = $this->validator->assess($candidate, $lookup);
                $key = $verdict['normalized'].'|'.$verdict['language'];

                if (isset($seen[$key]) || in_array($verdict['action'], ['skip', 'reject'], true)) {
                    continue;
                }

                $seen[$key] = true;
                $found++;
                $this->store($verdict, $candidate, $lookup) === InternalAiVocabularyTerm::ACTIVE ? $activated++ : $pending++;
            }
        }

        if ($lookups !== [] && $reached === 0) {
            return $this->finish($run, 'failed', 0, 0, 0, $limited ? 'Rate limited; will retry.' : ($attempted === 0 ? 'Out of time before the first lookup.' : 'No external source could be reached.'));
        }

        $run = $this->finish($run, $reached < count($lookups) ? 'partial' : 'succeeded', $found, $activated, $pending, null);

        // Related records get their own queued jobs (each with its own time budget), not more work inside this one.
        if ($type === 'product') {
            foreach ($this->dependents($model) as [$dependentType, $dependentId]) {
                if (! $this->recentlyEnriched($dependentType, $dependentId)) {
                    EnrichInternalAiVocabularyJob::dispatch($dependentType, $dependentId);
                }
            }
        }

        return $run;
    }

    public function recentlyEnriched(string $type, int $id, int $days = 1): bool
    {
        return InternalAiEnrichmentRun::query()->where('subject_type', $type)->where('subject_id', $id)->whereIn('status', ['succeeded', 'partial'])
            ->where('finished_at', '>=', now()->subDays($days))->exists();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lookups(string $type, Model $model): array
    {
        $name = trim((string) ($model->name ?? ''));

        return match ($type) {
            'category' => [['query' => $name, 'canonical' => $name, 'type' => 'category', 'category_id' => $model->id]],
            'subcategory' => [['query' => $name, 'canonical' => $name, 'type' => 'subcategory', 'category_id' => $model->category_id ?? null, 'sub_category_id' => $model->id]],
            'brand' => [['query' => $name, 'canonical' => $name, 'type' => 'brand']],
            'attribute' => [['query' => $name, 'canonical' => $name, 'type' => 'attribute']],
            'attribute_value' => [['query' => $name, 'canonical' => $name, 'type' => 'attribute_value']],
            'product' => $this->productLookups($model),
            default => [],
        };
    }

    /** A product's own words come from its specification names (features); its category and brand are enriched separately. */
    private function productLookups(Product $product): array
    {
        $lookups = [];

        foreach ((array) $product->specifications as $row) {
            $key = is_array($row) ? trim((string) ($row['key'] ?? '')) : '';

            if ($key !== '' && mb_strlen($key) <= 40 && count($lookups) < 6) {
                $lookups[] = ['query' => $key, 'canonical' => $key, 'type' => 'feature', 'category_id' => $product->category_id, 'sub_category_id' => $product->sub_category_id, 'product_id' => $product->id];
            }
        }

        return $lookups;
    }

    /** @return list<array{0: string, 1: int}> */
    private function dependents(Product $product): array
    {
        $out = [];
        $product->category_id && $out[] = ['category', (int) $product->category_id];
        $product->sub_category_id && $out[] = ['subcategory', (int) $product->sub_category_id];
        $product->brand_id && $out[] = ['brand', (int) $product->brand_id];

        foreach ((array) $product->variant_attribute_ids as $attributeId) {
            $out[] = ['attribute', (int) $attributeId];
        }

        return $out;
    }

    /**
     * One row per (term, meaning, language). An admin's decision stands; otherwise the newest assessment applies.
     * No row lock is taken (a lock on a missing row can deadlock two workers on InnoDB): a duplicate insert loses to
     * the unique key and becomes an update, and the update itself refuses to touch a reviewed row.
     *
     * @param  array<string, mixed>  $verdict
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $lookup
     */
    private function store(array $verdict, array $candidate, array $lookup): string
    {
        $key = ['normalized_term' => $verdict['normalized'], 'canonical_key' => $this->validator->normalize((string) $lookup['canonical']), 'language' => $verdict['language']];
        $status = $verdict['action'] === 'active' ? InternalAiVocabularyTerm::ACTIVE : InternalAiVocabularyTerm::PENDING;
        $values = [
            'term' => Str::limit((string) $verdict['term'], 60, ''), 'canonical' => Str::limit((string) $lookup['canonical'], 100, ''), 'vocabulary_type' => $verdict['type'],
            'category_id' => $lookup['category_id'] ?? null, 'sub_category_id' => $lookup['sub_category_id'] ?? null, 'product_id' => $lookup['product_id'] ?? null,
            'source' => (string) $candidate['source'], 'source_ref' => Str::limit((string) ($candidate['source_ref'] ?? ''), 255, ''), 'license' => (string) ($candidate['license'] ?? ''),
            'confidence' => $verdict['confidence'], 'status' => $status, 'status_reason' => Str::limit((string) $verdict['reason'], 190, ''), 'last_verified_at' => now(),
        ];

        $row = InternalAiVocabularyTerm::query()->where($key)->first();

        if ($row === null) {
            try {
                InternalAiVocabularyTerm::query()->create($key + $values);

                return $status;
            } catch (UniqueConstraintViolationException) {
                $row = InternalAiVocabularyTerm::query()->where($key)->first();
            }
        }

        if ($row === null) {
            return $status;
        }

        // Reviewed rows only get a fresh "checked on" stamp; the status is the admin's.
        $changed = InternalAiVocabularyTerm::query()->whereKey($row->id)->whereNull('reviewed_at')->update($values);

        if ($changed === 0) {
            InternalAiVocabularyTerm::query()->whereKey($row->id)->update(['last_verified_at' => now()]);

            return (string) InternalAiVocabularyTerm::query()->whereKey($row->id)->value('status');
        }

        return $status;
    }

    private function finish(InternalAiEnrichmentRun $run, string $status, int $found, int $activated, int $pending, ?string $error): InternalAiEnrichmentRun
    {
        $run->update(['status' => $status, 'terms_found' => $found, 'terms_activated' => $activated, 'terms_pending' => $pending, 'error' => $error, 'finished_at' => now()]);

        return $run;
    }

    /**
     * Local re-check of vocabulary that was activated automatically: a word that has since started to clash
     * with the catalogue or the built-in vocabulary goes back to pending. Admin-approved rows are left alone.
     */
    public function revalidateActive(): int
    {
        $moved = 0;

        InternalAiVocabularyTerm::query()->where('status', InternalAiVocabularyTerm::ACTIVE)->whereNull('reviewed_at')->each(function (InternalAiVocabularyTerm $term) use (&$moved): void {
            $verdict = $this->validator->assess(
                ['term' => $term->term, 'language' => $term->language, 'match' => 'label', 'top_matches_query' => true, 'top_label' => $term->canonical, 'entities' => 1],
                ['canonical' => $term->canonical, 'query' => $term->canonical, 'type' => 'category', 'category_id' => $term->category_id],
            );

            // Conditional on "not reviewed" so an admin's approval that lands meanwhile is never undone.
            $mine = InternalAiVocabularyTerm::query()->whereKey($term->id)->whereNull('reviewed_at');

            if (in_array($verdict['action'], ['pending', 'reject'], true)) {
                $moved += $mine->update(['status' => InternalAiVocabularyTerm::PENDING, 'status_reason' => Str::limit('Re-checked: '.$verdict['reason'], 190, '')]);
            } else {
                $mine->update(['last_verified_at' => now()]);
            }
        });

        return $moved;
    }
}
