<?php

namespace App\Jobs;

use App\Models\InternalAiEnrichmentRun;
use App\Services\InternalAi\Enrichment\VocabularyEnricher;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Discovers vocabulary for one catalogue entity. At most one job per entity is queued at a time, a source outage
 * is retried with backoff, and a final failure is recorded for the admin. Customers never wait for this job.
 */
class EnrichInternalAiVocabularyJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $uniqueFor = 600;

    // Below the shared-hosting worker's 45 s limit and the queue's 90 s retry_after.
    public int $timeout = 40;

    public function __construct(public string $subjectType, public int $subjectId) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return (array) config('internal_ai_enrichment.job_backoff_seconds', [60, 300, 900]);
    }

    public function uniqueId(): string
    {
        return $this->subjectType.':'.$this->subjectId;
    }

    public function handle(VocabularyEnricher $enricher): void
    {
        // A job queued before enrichment was switched off must not carry on.
        if (! config('internal_ai_enrichment.enabled')) {
            return;
        }

        $run = $enricher->enrich($this->subjectType, $this->subjectId, $this->attempts());

        if ($run->status === 'failed') {
            throw new \RuntimeException((string) $run->error);
        }
    }

    public function failed(\Throwable $e): void
    {
        InternalAiEnrichmentRun::query()->create([
            'subject_type' => $this->subjectType, 'subject_id' => $this->subjectId, 'status' => 'failed', 'attempts' => $this->tries,
            'error' => mb_substr('Gave up: '.$e->getMessage(), 0, 500), 'started_at' => now(), 'finished_at' => now(),
        ]);
    }
}
