<?php

namespace App\Console\Commands;

use App\Jobs\EnrichInternalAiVocabularyJob;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InternalAiEnrichmentRun;
use App\Models\Product;
use App\Models\SubCategory;
use App\Services\InternalAi\Enrichment\SearchLearning;
use App\Services\InternalAi\Enrichment\VocabularyEnricher;
use Illuminate\Console\Command;

class EnrichInternalAiVocabularyCommand extends Command
{
    protected $signature = 'internal-ai:enrich-vocabulary {--limit= : most entities to queue in this run}';

    protected $description = 'Queue vocabulary enrichment for catalogue entities that are new, changed or stale, re-check automatic vocabulary, and look for customer spelling patterns';

    public function handle(VocabularyEnricher $enricher, SearchLearning $learning): int
    {
        if (! config('internal_ai_enrichment.enabled')) {
            $this->info('Vocabulary enrichment is disabled.');

            return self::SUCCESS;
        }

        $limit = (int) ($this->option('limit') ?: config('internal_ai_enrichment.daily_subject_limit', 40));
        $staleDays = (int) config('internal_ai_enrichment.refresh_after_days', 30);
        $queued = 0;

        foreach (['category' => Category::class, 'subcategory' => SubCategory::class, 'brand' => Brand::class, 'attribute' => Attribute::class, 'attribute_value' => AttributeValue::class, 'product' => Product::class] as $type => $class) {
            $class::query()->orderBy('id')->each(function ($record) use ($type, $staleDays, $limit, &$queued): bool {
                if ($queued >= $limit) {
                    return false;
                }

                $last = InternalAiEnrichmentRun::query()->where('subject_type', $type)->where('subject_id', $record->getKey())->whereIn('status', ['succeeded', 'partial'])->max('finished_at');
                $due = $last === null || ($record->updated_at !== null && $record->updated_at->gt($last)) || now()->diffInDays($last, true) >= $staleDays;

                if ($due && ! $this->recentFailure($type, (int) $record->getKey())) {
                    EnrichInternalAiVocabularyJob::dispatch($type, (int) $record->getKey());
                    $queued++;
                }

                return true;
            });
        }

        $moved = $enricher->revalidateActive();
        $suggested = $learning->learn();
        $this->info("Queued {$queued} enrichment job(s); {$moved} automatic term(s) sent back for review; {$suggested} customer-spelling suggestion(s).");

        return self::SUCCESS;
    }

    /** A subject that failed in the last hour is not hammered again by the daily sweep. */
    private function recentFailure(string $type, int $id): bool
    {
        return InternalAiEnrichmentRun::query()->where('subject_type', $type)->where('subject_id', $id)->where('status', 'failed')->where('created_at', '>=', now()->subHour())->exists();
    }
}
