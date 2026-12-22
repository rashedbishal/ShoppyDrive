<?php

declare(strict_types=1);

use App\Jobs\EnrichInternalAiVocabularyJob;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InternalAiEnrichmentRun;
use App\Models\InternalAiVocabularyTerm;
use App\Models\Product;
use App\Models\Setting;
use App\Services\InternalAi\Enrichment\CandidateValidator;
use App\Services\InternalAi\Enrichment\ExternalVocabularySources;
use App\Services\InternalAi\Enrichment\VocabularyEnricher;
use App\Services\InternalAi\InternalAiUnderstanding;
use App\Services\InternalAi\InternalAiVocabularyLibrary;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/InternalAiStressCatalogue.php';

/*
 * Final hardening: the feature is off unless switched on, and "off" stops everything that could reach the
 * network, including jobs queued earlier; queue work is bounded and safe to repeat or run twice at once;
 * the validator treats product/model names and newer built-in words as uncertain.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    config(['internal_ai_enrichment.enabled' => true]);
    // Catalogue events only queue; tests call the enricher themselves, so nothing runs behind their back.
    Queue::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'internal_ai_actions'], ['value' => [], 'group' => 'ai_assistant']);
    Cache::flush();
    RateLimiter::clear('internal-ai-enrichment-http');
    $this->withoutVite();
});

function hardChat(string $message): string
{
    static $n = 0;
    $n++;

    return (string) test()->withServerVariables(['REMOTE_ADDR' => '10.66.'.intdiv($n, 250).'.'.($n % 250 + 1)])->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

function hardAssess(string $term, array $subject = [], array $candidate = []): array
{
    return app(CandidateValidator::class)->assess(
        $candidate + ['term' => $term, 'language' => 'en', 'match' => 'label', 'top_label' => 'Zorbs', 'top_matches_query' => true, 'entities' => 1],
        $subject + ['canonical' => 'Zorbs', 'query' => 'Zorbs', 'type' => 'category', 'category_id' => null],
    );
}

it('is OFF by default when no setting is given', function () {
    $saved = [getenv('INTERNAL_AI_ENRICHMENT_ENABLED'), $_ENV['INTERNAL_AI_ENRICHMENT_ENABLED'] ?? null, $_SERVER['INTERNAL_AI_ENRICHMENT_ENABLED'] ?? null];
    putenv('INTERNAL_AI_ENRICHMENT_ENABLED');
    unset($_ENV['INTERNAL_AI_ENRICHMENT_ENABLED'], $_SERVER['INTERNAL_AI_ENRICHMENT_ENABLED']);

    try {
        $default = (require config_path('internal_ai_enrichment.php'))['enabled'];
    } finally {
        $saved[0] === false ? putenv('INTERNAL_AI_ENRICHMENT_ENABLED') : putenv('INTERNAL_AI_ENRICHMENT_ENABLED='.$saved[0]);
        $saved[1] !== null && $_ENV['INTERNAL_AI_ENRICHMENT_ENABLED'] = $saved[1];
        $saved[2] !== null && $_SERVER['INTERNAL_AI_ENRICHMENT_ENABLED'] = $saved[2];
    }

    expect($default)->toBeFalse();
});

it('can still be switched on through the existing environment setting', function () {
    $saved = getenv('INTERNAL_AI_ENRICHMENT_ENABLED');
    putenv('INTERNAL_AI_ENRICHMENT_ENABLED=true');
    $_ENV['INTERNAL_AI_ENRICHMENT_ENABLED'] = $_SERVER['INTERNAL_AI_ENRICHMENT_ENABLED'] = 'true';

    try {
        $on = (require config_path('internal_ai_enrichment.php'))['enabled'];
    } finally {
        $saved === false ? putenv('INTERNAL_AI_ENRICHMENT_ENABLED') : putenv('INTERNAL_AI_ENRICHMENT_ENABLED='.$saved);
        $_ENV['INTERNAL_AI_ENRICHMENT_ENABLED'] = $_SERVER['INTERNAL_AI_ENRICHMENT_ENABLED'] = $saved === false ? 'false' : $saved;
    }

    expect($on)->toBeTrue();
});

it('does not run the scheduled task while disabled, and does when enabled', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'internal-ai:enrich-vocabulary'));

    config(['internal_ai_enrichment.enabled' => false]);
    expect($event->filtersPass(app()))->toBeFalse();

    config(['internal_ai_enrichment.enabled' => true]);
    expect($event->filtersPass(app()))->toBeTrue();
});

it('makes the daily command a no-op while disabled', function () {
    config(['internal_ai_enrichment.enabled' => false]);
    stressProduct('Orbit Smartwatch', 'Smart Watch', 'Tickwell', ['price' => 2400]);
    Queue::fake();

    $this->artisan('internal-ai:enrich-vocabulary')->expectsOutputToContain('disabled')->assertSuccessful();

    Queue::assertNothingPushed();
    expect(InternalAiEnrichmentRun::count())->toBe(0);
});

it('lets a job queued while enabled do nothing once enrichment is switched off, with no request and no record', function () {
    Http::fake(); // a real attempt would be recorded and fail assertNothingSent()
    config(['internal_ai_enrichment.enabled' => true]);
    stressProduct('Orbit Smartwatch', 'Smart Watch', 'Tickwell', ['price' => 2400]);
    $job = new EnrichInternalAiVocabularyJob('category', Category::where('name', 'Smart Watch')->value('id'));

    config(['internal_ai_enrichment.enabled' => false]);
    $job->handle(app(VocabularyEnricher::class));

    Http::assertNothingSent();
    expect(InternalAiEnrichmentRun::count())->toBe(0)->and(InternalAiVocabularyTerm::count())->toBe(0);
});

it('refuses at the network gate even when something calls the sources directly while disabled', function () {
    Http::fake(); // a real attempt would be recorded and fail assertNothingSent()
    config(['internal_ai_enrichment.enabled' => false]);

    $result = app(ExternalVocabularySources::class)->lookup('Smart Watch');

    Http::assertNothingSent();
    expect($result)->toBe(['candidates' => [], 'ok' => false, 'limited' => false]);
});

it('records a skipped run, not a failure, when the enricher is called while disabled', function () {
    Http::fake(); // a real attempt would be recorded and fail assertNothingSent()
    config(['internal_ai_enrichment.enabled' => false]);
    $category = Category::factory()->create(['name' => 'Gizmos']);

    $run = app(VocabularyEnricher::class)->enrich('category', $category->id);

    expect($run->status)->toBe('skipped')->and($run->error)->toContain('switched off');
    Http::assertNothingSent();
});

it('keeps answering normally and keeps approved vocabulary working while discovery is off', function () {
    config(['internal_ai_enrichment.enabled' => false]);
    stressProduct('Zing Gizmo One', 'Gizmos', 'Zingco', ['price' => 500]);
    stressProduct('Black Sport Watch', 'Watches', 'Tickwell', ['price' => 1200]);
    InternalAiVocabularyTerm::factory()->active()->create(['term' => 'whatsit', 'normalized_term' => 'whatsit', 'canonical' => 'Gizmos', 'canonical_key' => 'gizmos']);

    expect(hardChat('show me watches'))->toContain('Black Sport Watch')
        ->and(hardChat('whatsit ache'))->toContain('Zing Gizmo One');
    Http::assertNothingSent();
});

it('blocks manual discovery and spelling suggestions in the admin while disabled, with a clear message', function () {
    config(['internal_ai_enrichment.enabled' => false]);
    actingAs(createMotherAdmin(), 'admin');
    Queue::fake();
    $category = Category::factory()->create(['name' => 'Gizmos']);

    $this->post(route('admin.settings.ai-assistant.vocabulary.enrich'), ['type' => 'category', 'id' => $category->id])->assertRedirect()->assertSessionHas('error');
    $this->post(route('admin.settings.ai-assistant.vocabulary.learn'))->assertRedirect()->assertSessionHas('error');

    Queue::assertNothingPushed();
    expect(fn () => $this->get(route('admin.settings.ai-assistant.vocabulary.index'))->assertOk()->viewData('page')['props']['stats']['enabled'])->not->toThrow(Exception::class);
    expect($this->get(route('admin.settings.ai-assistant.vocabulary.index'))->viewData('page')['props']['stats']['enabled'])->toBeFalse();
});

it('stops looking things up when its time budget is used and says so', function () {
    stressProduct('Glow Lamp', 'Lamps', 'Brightco', ['price' => 700]);
    config(['internal_ai_enrichment.job_budget_seconds' => -1]);

    $run = app(VocabularyEnricher::class)->enrich('category', Category::where('name', 'Lamps')->value('id'));

    expect($run->status)->toBe('failed')->and($run->error)->toContain('Out of time');
    Http::assertNothingSent();
});

it('keeps one job within the shared-hosting worker limits', function () {
    $job = new EnrichInternalAiVocabularyJob('category', 1);

    expect($job->timeout)->toBeLessThan(45)->and($job->tries)->toBe(3)->and($job->backoff())->toBe([60, 300, 900])
        ->and(config('internal_ai_enrichment.timeout_seconds') * 3 + 0)->toBeLessThanOrEqual($job->timeout);
});

it('queues related records as their own jobs instead of doing their work inside the product job', function () {
    stressProduct('Glow Lamp', 'Lamps', 'Brightco', ['price' => 700, 'specifications' => [['key' => 'Waterproof', 'value' => 'IP67']]]);
    $product = Product::where('name', 'Glow Lamp')->first();
    Http::fake([
        'www.wikidata.org/*' => Http::response(['search' => []]),
        'en.wikipedia.org/*' => Http::response(['query' => ['pages' => [['title' => 'Waterproof', 'missing' => true]]]]),
    ]);
    Queue::fake();

    app(VocabularyEnricher::class)->enrich('product', $product->id);

    Queue::assertPushed(EnrichInternalAiVocabularyJob::class, fn ($job) => $job->subjectType === 'category');
    Queue::assertPushed(EnrichInternalAiVocabularyJob::class, fn ($job) => $job->subjectType === 'brand');
    expect(InternalAiEnrichmentRun::where('subject_type', 'category')->exists())->toBeFalse();
});

it('skips a second worker on the same record while the first is running', function () {
    $category = Category::factory()->create(['name' => 'Gizmos']);
    InternalAiEnrichmentRun::create(['subject_type' => 'category', 'subject_id' => $category->id, 'status' => 'running', 'started_at' => now()->subMinute()]);

    $run = app(VocabularyEnricher::class)->enrich('category', $category->id);

    expect($run->status)->toBe('skipped')->and($run->error)->toContain('in progress');
    Http::assertNothingSent();

    // A run that died long ago does not block the record for ever.
    InternalAiEnrichmentRun::query()->update(['started_at' => now()->subHour()]);
    Http::fake(['*' => Http::response('', 503)]);
    expect(app(VocabularyEnricher::class)->enrich('category', $category->id)->status)->toBe('failed');
});

it('survives two workers inserting the same word at once: one row, no error', function () {
    stressProduct('Glow Lamp', 'Lamps', 'Brightco', ['price' => 700]);
    Http::fake([
        'www.wikidata.org/*' => fn ($r) => ($r['action'] ?? '') === 'wbsearchentities'
            ? Http::response(['search' => [['id' => 'Q5', 'label' => 'Lamps', 'description' => 'light source']]])
            : Http::response(['entities' => ['Q5' => ['labels' => ['en' => ['value' => 'Lamps']], 'aliases' => ['en' => [['value' => 'lantern stand']]], 'descriptions' => ['en' => ['value' => 'light source']]]]]),
        'en.wikipedia.org/*' => Http::response(['query' => ['pages' => [['title' => 'Lamps']], 'backlinks' => []]]),
    ]);
    $raced = false;
    // The rival worker's insert lands between our "is it there?" check and our own insert.
    InternalAiVocabularyTerm::creating(function (InternalAiVocabularyTerm $term) use (&$raced): void {
        if (! $raced && $term->normalized_term === 'lantern stand') {
            $raced = true;
            DB::table('internal_ai_vocabulary_terms')->insert([
                'term' => 'lantern stand', 'normalized_term' => 'lantern stand', 'canonical' => 'Lamps', 'canonical_key' => 'lamps', 'language' => 'en',
                'vocabulary_type' => 'category_synonym', 'source' => 'wikidata', 'confidence' => 0.5, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    });

    $run = app(VocabularyEnricher::class)->enrich('category', Category::where('name', 'Lamps')->value('id'));

    expect($raced)->toBeTrue()->and($run->status)->toBe('succeeded')
        ->and(InternalAiVocabularyTerm::where('normalized_term', 'lantern stand')->count())->toBe(1)
        ->and(InternalAiVocabularyTerm::where('normalized_term', 'lantern stand')->value('confidence'))->toBeGreaterThan(0.5);
});

it('never overwrites an admin-reviewed word, even when the reviewing happens while a run is in flight', function () {
    stressProduct('Glow Lamp', 'Lamps', 'Brightco', ['price' => 700]);
    $row = InternalAiVocabularyTerm::factory()->create(['term' => 'lantern stand', 'normalized_term' => 'lantern stand', 'canonical' => 'Lamps', 'canonical_key' => 'lamps', 'status' => 'rejected', 'reviewed_at' => now()]);
    Http::fake([
        'www.wikidata.org/*' => fn ($r) => ($r['action'] ?? '') === 'wbsearchentities'
            ? Http::response(['search' => [['id' => 'Q5', 'label' => 'Lamps', 'description' => 'light source']]])
            : Http::response(['entities' => ['Q5' => ['labels' => ['en' => ['value' => 'Lamps']], 'aliases' => ['en' => [['value' => 'lantern stand']]], 'descriptions' => ['en' => ['value' => 'light source']]]]]),
        'en.wikipedia.org/*' => Http::response(['query' => ['pages' => [['title' => 'Lamps']], 'backlinks' => []]]),
    ]);

    app(VocabularyEnricher::class)->enrich('category', Category::where('name', 'Lamps')->value('id'));

    expect($row->fresh()->status)->toBe('rejected')->and($row->fresh()->source)->toBe('wikidata')->and($row->fresh()->confidence)->toBe(0.9);
});

it('rejects a word that is the full name of a product, and holds a word that is part of a product or brand name', function () {
    stressProduct('Bassline Max Speaker', 'Speakers', 'Sonic', ['price' => 1900]);
    stressProduct('Orbit', 'Smartwatches', 'Tickwell', ['price' => 2400]);

    expect(hardAssess('orbit')['action'])->toBe('reject')
        ->and(hardAssess('max')['action'])->toBe('pending')
        ->and(hardAssess('max')['reason'])->toContain('model or line name')
        ->and(hardAssess('tickwell')['action'])->toBe('reject')
        ->and(Brand::where('name', 'Sonic')->exists())->toBeTrue()
        ->and(hardAssess('sonic bass')['action'])->not->toBe('reject');
    expect(hardAssess('sonic')['action'])->toBe('reject');
});

it('holds model-line words such as Pro, Plus and Mini instead of activating them', function () {
    stressProduct('Studio Pro Speaker', 'Speakers', 'Sonic', ['price' => 3200]);
    stressProduct('Pulse Mini Speaker', 'Speakers', 'Sonic', ['price' => 1400]);

    expect(hardAssess('pro')['action'])->toBe('pending')->and(hardAssess('mini')['action'])->toBe('pending');
});

it('refuses words that decide actions or confirmations, in either language, and mixed-script words', function () {
    expect(hardAssess('cancel order')['action'])->toBe('reject')
        ->and(hardAssess('yes please')['action'])->toBe('reject')
        ->and(hardAssess('না জর্ব', ['canonical' => 'জর্ব'], ['language' => 'bn'])['action'])->toBe('reject')
        ->and(hardAssess('zorb জর্ব')['action'])->toBe('reject');
});

it('treats a Bengali spelling variant of a built-in word as that built-in word', function () {
    $known = app(InternalAiVocabularyLibrary::class)->compiled();
    $word = collect(array_keys($known['words']))->first(fn ($w) => preg_match('/^[\p{Bengali}]+$/u', $w) === 1 && str_contains($w, 'ী'));
    expect($word)->not->toBeNull();

    $variant = str_replace('ী', 'ি', $word);

    expect(hardAssess($variant, [], ['language' => 'bn'])['action'])->not->toBe('active');
});

it('drops an approved word at once when the built-in vocabulary now owns it, and sends it back for review', function () {
    InternalAiVocabularyTerm::factory()->active()->create(['term' => 'watch', 'normalized_term' => 'watch', 'canonical' => 'Gizmos', 'canonical_key' => 'gizmos']);

    $text = app(InternalAiUnderstanding::class)->rewrite('show me a watch')['text'];
    expect($text)->not->toContain('gizmos');

    expect(app(VocabularyEnricher::class)->revalidateActive())->toBe(1)
        ->and(InternalAiVocabularyTerm::where('normalized_term', 'watch')->value('status'))->toBe('pending');
});

it('lets an admin limit a word to a context, validates the words, and shows why a word is pending', function () {
    $admin = createMotherAdmin();
    actingAs($admin, 'admin');
    $term = InternalAiVocabularyTerm::factory()->create(['term' => 'zingthing', 'normalized_term' => 'zingthing', 'canonical' => 'Gizmos', 'canonical_key' => 'gizmos', 'status_reason' => 'Its meaning depends on context in the built-in vocabulary.']);
    $url = route('admin.settings.ai-assistant.vocabulary.decide', [$term, 'approve']);

    $this->post($url, ['context_words' => 'Cheap, Black'])->assertRedirect();
    expect($term->fresh()->context_words)->toBe(['cheap', 'black'])->and($term->fresh()->status)->toBe('active');

    foreach (['cancel', 'zingthing', 'a, b, c, d, e, f', str_repeat('x', 40)] as $bad) {
        $this->from('/x')->post($url, ['context_words' => $bad])->assertSessionHasErrors('context_words');
    }
    expect($term->fresh()->context_words)->toBe(['cheap', 'black']);

    $this->post($url, ['context_words' => ''])->assertRedirect();
    expect($term->fresh()->context_words)->toBeNull();

    $props = $this->get(route('admin.settings.ai-assistant.vocabulary.index'))->viewData('page')['props'];
    expect($props['terms']['data'][0])->toHaveKeys(['reason', 'source', 'context_words', 'confidence']);
});

it('does not let a view-only admin set context words', function () {
    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer2@example.com', 'password' => bcrypt('password'), 'permissions' => ['ai_assistant' => ['view']]]);
    actingAs($viewer, 'admin');
    $term = InternalAiVocabularyTerm::factory()->create();

    $this->post(route('admin.settings.ai-assistant.vocabulary.decide', [$term, 'approve']), ['context_words' => 'cheap'])->assertForbidden();

    expect($term->fresh()->status)->toBe('pending')->and($term->fresh()->context_words)->toBeNull();
});
