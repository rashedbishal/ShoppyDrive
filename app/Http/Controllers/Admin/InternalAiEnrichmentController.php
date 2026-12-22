<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\EnrichInternalAiVocabularyJob;
use App\Models\Attribute;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InternalAiEnrichmentRun;
use App\Models\InternalAiLearningObservation;
use App\Models\InternalAiVocabularyTerm;
use App\Models\SubCategory;
use App\Services\InternalAi\Enrichment\SearchLearning;
use App\Services\InternalAi\Enrichment\VocabularyEnricher;
use App\Services\InternalAi\Hybrid\HybridLearning;
use App\Services\InternalAi\Hybrid\HybridStats;
use App\Services\InternalAi\InternalAiLanguage;
use App\Services\InternalAi\InternalAiVocabulary;
use App\Support\InternalAiHybridConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin > AI Assistant > Vocabulary discovery: what the assistant learned from public sources and the catalogue,
 * where each word came from, and the words waiting for a decision. Shares the AI Assistant permission
 * (view to look, update to decide). Nothing here shows a credential: the sources need none.
 */
class InternalAiEnrichmentController extends Controller
{
    public function __construct(private readonly InternalAiVocabulary $vocabulary, private readonly InternalAiLanguage $language) {}

    public function index(Request $request, HybridStats $hybridStats): Response
    {
        $status = $request->query('status');
        $terms = InternalAiVocabularyTerm::query()
            ->when(is_string($status) && in_array($status, InternalAiVocabularyTerm::STATUSES, true), fn ($query) => $query->where('status', $status))
            ->when(is_string($request->query('q')) && $request->query('q') !== '', fn ($query) => $query->where('term', 'like', '%'.addcslashes(mb_substr((string) $request->query('q'), 0, 60), '%_\\').'%'))
            ->with('category:id,name')->orderByRaw("case status when 'pending' then 0 when 'active' then 1 else 2 end")->orderByDesc('updated_at')
            ->paginate(25)->withQueryString()->through(fn (InternalAiVocabularyTerm $term): array => [
                'id' => $term->id, 'term' => $term->term, 'canonical' => $term->canonical, 'language' => $term->language, 'type' => $term->vocabulary_type,
                'category' => $term->category?->name, 'source' => $term->source, 'source_ref' => $term->source_ref, 'license' => $term->license,
                'confidence' => $term->confidence, 'status' => $term->status, 'reason' => $term->status_reason, 'verified' => $term->last_verified_at?->toDateTimeString(), 'context_words' => (array) $term->context_words,
            ]);

        $runs = InternalAiEnrichmentRun::query();

        return Inertia::render('admin/settings/internal-ai-vocabulary', [
            'terms' => $terms,
            'filters' => ['status' => is_string($status) ? $status : '', 'q' => (string) $request->query('q', '')],
            'stats' => [
                'active' => InternalAiVocabularyTerm::where('status', 'active')->count(),
                'pending' => InternalAiVocabularyTerm::where('status', 'pending')->count(),
                'rejected' => InternalAiVocabularyTerm::where('status', 'rejected')->count(),
                'deactivated' => InternalAiVocabularyTerm::where('status', 'deactivated')->count(),
                'runs_ok' => (clone $runs)->whereIn('status', ['succeeded', 'partial'])->count(),
                'runs_failed' => (clone $runs)->where('status', 'failed')->count(),
                'last_run' => (clone $runs)->whereIn('status', ['succeeded', 'partial'])->max('finished_at'),
                'enabled' => (bool) config('internal_ai_enrichment.enabled'),
            ],
            'hybrid' => $this->hybridProps($hybridStats),
            'failures' => InternalAiEnrichmentRun::query()->where('status', 'failed')->latest()->limit(10)->get(['id', 'subject_type', 'subject_id', 'error', 'attempts', 'created_at']),
            'subjects' => [
                'category' => Category::query()->orderBy('name')->limit(300)->get(['id', 'name']),
                'subcategory' => SubCategory::query()->orderBy('name')->limit(500)->get(['id', 'name']),
                'brand' => Brand::query()->orderBy('name')->limit(300)->get(['id', 'name']),
                'attribute' => Attribute::query()->orderBy('name')->limit(100)->get(['id', 'name']),
            ],
        ]);
    }

    public function decide(Request $request, InternalAiVocabularyTerm $term, string $decision): RedirectResponse
    {
        $status = ['approve' => 'active', 'reject' => 'rejected', 'activate' => 'active', 'deactivate' => 'deactivated'][$decision] ?? null;
        abort_if($status === null, 404);

        $request->validate(['context_words' => ['nullable', 'string', 'max:120']]);
        $changes = [
            'status' => $status, 'reviewed_at' => now(), 'reviewed_by' => $request->user('admin')?->id,
            'status_reason' => 'Decided by an admin ('.$decision.').',
        ];

        // Optional "only when the message also says ..." words, set while approving or switching on.
        if ($status === InternalAiVocabularyTerm::ACTIVE && $request->has('context_words') && $term->vocabulary_type !== 'learned_pattern') {
            $changes['context_words'] = $this->contextWords((string) $request->input('context_words'), $term);
        }

        $term->forceFill($changes)->save();

        if ($term->vocabulary_type === 'learned_pattern') {
            $observed = ['active' => InternalAiLearningObservation::ACTIVE, 'rejected' => InternalAiLearningObservation::REJECTED, 'deactivated' => InternalAiLearningObservation::PENDING][$status];
            InternalAiLearningObservation::where('term_id', $term->id)->update(['status' => $observed, 'status_reason' => 'Decided by an admin ('.$decision.').']);
            app(HybridLearning::class)->flush();
        }

        return back()->with('success', 'Vocabulary updated.');
    }

    /** Saves the Groq-fallback switch and limits; every number is clamped to its bounds by InternalAiHybridConfig. */
    public function saveHybrid(Request $request): RedirectResponse
    {
        $rules = ['enabled' => ['required', 'boolean']];

        foreach ((array) config('internal_ai_hybrid.bounds') as $key => [$min, $max]) {
            $rules[$key] = ['required', 'numeric', 'between:'.$min.','.$max];
        }

        InternalAiHybridConfig::save($request->validate($rules));
        app(HybridLearning::class)->flush();

        return back()->with('success', 'Hybrid learning settings saved.');
    }

    /** @return array<string, mixed> */
    private function hybridProps(HybridStats $stats): array
    {
        $week = $stats->between(now()->subDays(6)->toDateString(), now()->toDateString());
        $total = $stats->between('2000-01-01', now()->toDateString());
        $observations = InternalAiLearningObservation::query();

        return [
            'settings' => InternalAiHybridConfig::all(),
            'bounds' => config('internal_ai_hybrid.bounds'),
            'today' => $stats->today(),
            'week' => $week + ['local_percent' => $week['messages'] > 0 ? round(100 * $week['local_answers'] / $week['messages'], 1) : null],
            'total' => $total,
            'success_rate' => $total['fallback_calls'] > 0 ? round(100 * $total['fallback_success'] / $total['fallback_calls'], 1) : null,
            'days' => $stats->recent(14),
            'observations' => [
                'provisional' => (clone $observations)->where('status', InternalAiLearningObservation::PROVISIONAL)->count(),
                'active' => (clone $observations)->where('status', InternalAiLearningObservation::ACTIVE)->count(),
                'pending' => (clone $observations)->where('status', InternalAiLearningObservation::PENDING)->count(),
                'rejected' => (clone $observations)->where('status', InternalAiLearningObservation::REJECTED)->count(),
            ],
            'recent' => InternalAiLearningObservation::query()->latest('last_seen_at')->limit(15)->get(['id', 'phrase', 'language', 'intent', 'category', 'attribute', 'interpretation', 'occurrences', 'groq_calls', 'status', 'status_reason', 'term_id'])->all(),
        ];
    }

    public function enrich(Request $request): RedirectResponse
    {
        if (! config('internal_ai_enrichment.enabled')) {
            return back()->with('error', 'Vocabulary discovery is switched off on this server.');
        }

        $data = $request->validate([
            'type' => ['required', 'string', Rule::in(['category', 'subcategory', 'brand', 'attribute'])],
            'id' => ['required', 'integer', 'min:1'],
        ]);
        $class = VocabularyEnricher::modelFor($data['type']);
        abort_unless($class !== null && $class::query()->whereKey($data['id'])->exists(), 404);

        EnrichInternalAiVocabularyJob::dispatch($data['type'], (int) $data['id']);

        return back()->with('success', 'Enrichment queued. Results appear here once the queue has run.');
    }

    public function learn(SearchLearning $learning): RedirectResponse
    {
        if (! config('internal_ai_enrichment.enabled')) {
            return back()->with('error', 'Vocabulary discovery is switched off on this server.');
        }

        $count = $learning->learn();

        return back()->with('success', $count === 0 ? 'No new customer spellings to suggest.' : "{$count} spelling suggestion(s) are waiting for review.");
    }

    /**
     * "cheap, black" becomes ['cheap', 'black']: at most 5 plain words, none that decides an action or a refusal
     * (the same rule every other piece of approved wording follows), none equal to the term itself.
     *
     * @return list<string>|null null clears the limit
     */
    private function contextWords(string $input, InternalAiVocabularyTerm $term): ?array
    {
        $words = [];

        foreach (preg_split('/[,\n]+/u', $input) ?: [] as $word) {
            $word = $this->language->normalize(trim($word));

            if ($word === '') {
                continue;
            }

            $problem = $this->vocabulary->rejection($word);

            if ($problem !== null || mb_strlen($word) > 30 || $word === $term->normalized_term) {
                throw ValidationException::withMessages(['context_words' => '"'.mb_substr($word, 0, 30).'": '.($problem ?? 'use short words other than the term itself.')]);
            }

            $words[$word] = true;
        }

        if (count($words) > 5) {
            throw ValidationException::withMessages(['context_words' => 'Use at most 5 words.']);
        }

        return $words === [] ? null : array_keys($words);
    }
}
