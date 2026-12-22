<?php

declare(strict_types=1);

use App\Jobs\EnrichInternalAiVocabularyJob;
use App\Models\Admin;
use App\Models\Cart;
use App\Models\Category;
use App\Models\ContactMessage;
use App\Models\InternalAiEnrichmentRun;
use App\Models\InternalAiVocabularyTerm;
use App\Models\Order;
use App\Models\Setting;
use App\Services\InternalAi\Enrichment\CandidateValidator;
use App\Services\InternalAi\Enrichment\SearchLearning;
use App\Services\InternalAi\Enrichment\VocabularyEnricher;
use App\Services\InternalAi\InternalAiUnderstanding;
use App\Services\InternalAi\InternalAiUnknownLog;
use App\Services\InternalAi\InternalAiVocabularyLibrary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/InternalAiStressCatalogue.php';

beforeEach(function () {
    Storage::fake('local');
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

function vocabChat(string $message): string
{
    static $n = 0;
    $n++;

    return (string) test()->withServerVariables(['REMOTE_ADDR' => '10.99.'.intdiv($n, 250).'.'.($n % 250 + 1)])->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

function vocabWikiFor(string $name, array $aliases = [], string $bn = ''): void
{
    Http::fake([
        'www.wikidata.org/*' => fn ($r) => ($r['action'] ?? '') === 'wbsearchentities'
            ? Http::response(['search' => [['id' => 'Q55', 'label' => $name, 'description' => 'gadget']]])
            : Http::response(['entities' => ['Q55' => ['labels' => ['en' => ['value' => $name]] + ($bn !== '' ? ['bn' => ['value' => $bn]] : []), 'aliases' => ['en' => array_map(fn ($a) => ['value' => $a], $aliases)], 'descriptions' => ['en' => ['value' => 'gadget']]]]]),
        'en.wikipedia.org/*' => Http::response(['query' => ['pages' => [['title' => $name]], 'backlinks' => []]]),
    ]);
}

it('lets a Bengali name found for a new category find a product the assistant could not find before', function () {
    stressProduct('Zing Gizmo One', 'Gizmos', 'Zingco', ['price' => 500]);
    stressProduct('Plain Mug', 'Mugs', 'Cupco', ['price' => 200]);

    expect(vocabChat('গিজমো আছে?'))->not->toContain('Zing Gizmo One');

    vocabWikiFor('Gizmos', bn: 'গিজমো');
    app(VocabularyEnricher::class)->enrich('category', Category::where('name', 'Gizmos')->value('id'));

    $reply = vocabChat('গিজমো আছে?');
    expect($reply)->toContain('Zing Gizmo One')->not->toContain('Plain Mug');
});

it('never invents a product: a new word for a category nobody sells in finds nothing', function () {
    stressProduct('Plain Mug', 'Mugs', 'Cupco', ['price' => 200]);
    InternalAiVocabularyTerm::factory()->active()->create(['term' => 'gizmoz', 'normalized_term' => 'gizmoz', 'canonical' => 'Gizmos', 'canonical_key' => 'gizmos']);

    expect(vocabChat('do you have gizmoz'))->not->toContain('Plain Mug')->not->toMatch('/৳\s?\d/u');
});

it('does not let enriched wording override a word the catalogue itself uses', function () {
    stressProduct('Glow Lamp', 'Lamps', 'Brightco', ['price' => 700]);
    stressProduct('Rocketpal Toy', 'Toys', 'Playo', ['price' => 650]);
    InternalAiVocabularyTerm::factory()->active()->create(['term' => 'glow', 'normalized_term' => 'glow', 'canonical' => 'Toys', 'canonical_key' => 'toys']);

    expect(vocabChat('Glow Lamp price'))->toContain('Glow Lamp')->not->toContain('Rocketpal');
});

it('applies a context-limited word only when its context word is in the message', function () {
    stressProduct('Zing Gizmo One', 'Gizmos', 'Zingco', ['price' => 500]);
    InternalAiVocabularyTerm::factory()->active()->create([
        'term' => 'zingthing', 'normalized_term' => 'zingthing', 'canonical' => 'Gizmos', 'canonical_key' => 'gizmos', 'context_words' => ['cheap'],
    ]);

    expect(vocabChat('show me a cheap zingthing'))->toContain('Zing Gizmo One');
    expect(vocabChat('show me a zingthing'))->not->toContain('Zing Gizmo One');
});

it('stops using a word the moment an admin switches it off, and uses it again when switched on', function () {
    $admin = createMotherAdmin();
    actingAs($admin, 'admin');
    stressProduct('Zing Gizmo One', 'Gizmos', 'Zingco', ['price' => 500]);
    $term = InternalAiVocabularyTerm::factory()->create(['term' => 'whatsit', 'normalized_term' => 'whatsit', 'canonical' => 'Gizmos', 'canonical_key' => 'gizmos']);
    $understood = fn (): string => app(InternalAiUnderstanding::class)->rewrite('whatsit ache')['text'];

    expect($understood())->toContain('whatsit');

    $this->post(route('admin.settings.ai-assistant.vocabulary.decide', [$term, 'approve']))->assertRedirect();
    expect($term->fresh()->status)->toBe('active')->and($term->fresh()->reviewed_by)->toBe($admin->id)->and($understood())->toContain('gizmos')->not->toContain('whatsit');

    $this->post(route('admin.settings.ai-assistant.vocabulary.decide', [$term, 'deactivate']))->assertRedirect();
    expect($understood())->toContain('whatsit');

    $this->post(route('admin.settings.ai-assistant.vocabulary.decide', [$term, 'reject']))->assertRedirect();
    expect($term->fresh()->status)->toBe('rejected')->and($understood())->toContain('whatsit');
});

it('keeps an admin decision when discovery runs again', function () {
    stressProduct('Glow Lamp', 'Lamps', 'Brightco', ['price' => 700]);
    vocabWikiFor('Lamps', aliases: ['lantern stand']);
    $id = Category::where('name', 'Lamps')->value('id');
    app(VocabularyEnricher::class)->enrich('category', $id);
    $term = InternalAiVocabularyTerm::where('normalized_term', 'lantern stand')->first();
    $term->forceFill(['status' => 'rejected', 'reviewed_at' => now()])->save();

    app(VocabularyEnricher::class)->enrich('category', $id);

    expect($term->fresh()->status)->toBe('rejected');
});

it('protects the admin page and its actions by the AI Assistant permission', function () {
    $this->get(route('admin.settings.ai-assistant.vocabulary.index'))->assertRedirect();

    $none = Admin::create(['name' => 'No Access', 'email' => 'none@example.com', 'password' => bcrypt('password'), 'permissions' => []]);
    actingAs($none, 'admin');
    $this->get(route('admin.settings.ai-assistant.vocabulary.index'))->assertForbidden();

    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer@example.com', 'password' => bcrypt('password'), 'permissions' => ['ai_assistant' => ['view']]]);
    actingAs($viewer, 'admin');
    $term = InternalAiVocabularyTerm::factory()->create();
    $this->get(route('admin.settings.ai-assistant.vocabulary.index'))->assertOk();
    $this->post(route('admin.settings.ai-assistant.vocabulary.decide', [$term, 'approve']))->assertForbidden();
    $this->post(route('admin.settings.ai-assistant.vocabulary.enrich'), ['type' => 'category', 'id' => 1])->assertForbidden();
    expect($term->fresh()->status)->toBe('pending');
});

it('shows status, sources and failures to an admin, with no credential or customer data in the page', function () {
    actingAs(createMotherAdmin(), 'admin');
    Setting::updateOrCreate(['key' => 'ai_assistant_api_key'], ['value' => 'SECRET-KEY-123', 'group' => 'ai_assistant']);
    InternalAiVocabularyTerm::factory()->create(['term' => 'wearable watch', 'source' => 'wikidata', 'source_ref' => 'https://www.wikidata.org/wiki/Q1']);
    InternalAiEnrichmentRun::create(['subject_type' => 'category', 'subject_id' => 1, 'status' => 'failed', 'error' => 'No external source could be reached.']);

    $response = $this->get(route('admin.settings.ai-assistant.vocabulary.index'))->assertOk();
    $page = $response->viewData('page')['props'];

    expect($page['stats']['pending'])->toBe(1)->and($page['stats']['runs_failed'])->toBe(1)
        ->and($page['terms']['data'][0]['source'])->toBe('wikidata')
        ->and($page['failures'][0]['error'])->toContain('No external source');
    $mine = json_encode(array_intersect_key($page, array_flip(['terms', 'filters', 'stats', 'failures', 'subjects'])));
    expect($mine)->not->toContain('SECRET-KEY-123')->not->toContain('password')->not->toContain('@example.com')->not->toContain('api_key');
});

it('queues a manual enrichment for a chosen category and rejects bad input', function () {
    actingAs(createMotherAdmin(), 'admin');
    Queue::fake();
    $category = Category::factory()->create(['name' => 'Gizmos']);

    $this->post(route('admin.settings.ai-assistant.vocabulary.enrich'), ['type' => 'category', 'id' => $category->id])->assertRedirect();
    Queue::assertPushed(EnrichInternalAiVocabularyJob::class, fn ($job) => $job->subjectType === 'category' && $job->subjectId === $category->id);

    $this->post(route('admin.settings.ai-assistant.vocabulary.enrich'), ['type' => 'user', 'id' => 1])->assertSessionHasErrors('type');
    $this->post(route('admin.settings.ai-assistant.vocabulary.enrich'), ['type' => 'category', 'id' => 999999])->assertNotFound();
});

it('suggests a spelling customers keep typing, as pending, without storing any message text or contact detail', function () {
    stressProduct('Zing Gizmo One', 'Gizmos', 'Zingco', ['price' => 500]);
    $log = app(InternalAiUnknownLog::class);

    foreach (range(1, 3) as $i) {
        $log->record('gizmoz 01712345678 mail me at jane.doe@example.com', 'en', 'product_not_found');
    }
    $log->record('rare word zyxwvut', 'en', 'product_not_found');

    expect(app(SearchLearning::class)->learn())->toBe(1);

    $term = InternalAiVocabularyTerm::where('source', 'customer_search')->sole();
    expect($term->normalized_term)->toBe('gizmoz')->and($term->canonical)->toBe('Gizmos')->and($term->status)->toBe('pending')
        ->and(json_encode(InternalAiVocabularyTerm::all()->toArray()))->not->toContain('01712345678')->not->toContain('jane')->not->toContain('example.com')->not->toContain('zyxwvut');
    $term->forceFill(['status' => 'active', 'reviewed_at' => now()])->save();
    expect(vocabChat('gizmoz ache'))->toContain('Zing Gizmo One');
});

it('does not suggest a word seen too few times or one that is close to two catalogue words', function () {
    stressProduct('Zing Gizmo One', 'Gizmos', 'Zingco', ['price' => 500]);
    stressProduct('Zing Gizmot Two', 'Gizmots', 'Zingco', ['price' => 600]);
    $log = app(InternalAiUnknownLog::class);
    $log->record('gizmox', 'en', 'product_not_found');
    $log->record('gizmox', 'en', 'product_not_found');
    expect(app(SearchLearning::class)->learn())->toBe(0);

    $log->record('gizmox', 'en', 'product_not_found');
    expect(app(SearchLearning::class)->learn())->toBe(0)->and(InternalAiVocabularyTerm::count())->toBe(0);
});

it('never lets a built-in word or phrase become an automatically active synonym', function () {
    $known = app(InternalAiVocabularyLibrary::class)->compiled();
    $validator = app(CandidateValidator::class);
    $checked = 0;

    foreach ([...array_keys($known['words']), ...array_keys($known['phrases']), ...array_keys($known['contexts'])] as $term) {
        if (preg_match('/^[\p{L}\p{M}\p{N} \-]{2,60}$/u', (string) $term) !== 1) {
            continue;
        }

        $verdict = $validator->assess(
            ['term' => (string) $term, 'language' => preg_match('/\p{Bengali}/u', (string) $term) === 1 ? 'bn' : 'en', 'match' => 'label', 'top_label' => 'Zorbs', 'top_matches_query' => true, 'entities' => 1],
            ['canonical' => 'Zorbs', 'query' => 'Zorbs', 'type' => 'category', 'category_id' => null],
        );
        $checked++;

        expect($verdict['action'])->not->toBe('active', 'built-in term "'.$term.'" must not be activated for another meaning');
    }

    expect($checked)->toBeGreaterThan(1000);
});

it('detects the language of a candidate and refuses mixed scripts or a wrong declared language', function () {
    $validator = app(CandidateValidator::class);
    $subject = ['canonical' => 'Zorbs', 'query' => 'Zorbs', 'type' => 'category'];
    $assess = fn (string $term, string $language) => $validator->assess(['term' => $term, 'language' => $language, 'match' => 'label', 'top_label' => 'Zorbs', 'top_matches_query' => true, 'entities' => 1], $subject)['action'];

    expect(CandidateValidator::script('স্মার্ট ঘড়ি'))->toBe('bn')->and(CandidateValidator::script('smart watch'))->toBe('en')->and(CandidateValidator::script('smart ঘড়ি'))->toBe('mixed')
        ->and($assess('smart ঘড়ি', 'bn'))->toBe('reject')
        ->and($assess('স্মার্ট জর্ব', 'en'))->toBe('reject')
        ->and($assess('শূন্য জর্ব', 'bn'))->toBe('active');
});

it('makes no request and records a failed run when the shared request limit is used up, then caches successful lookups', function () {
    stressProduct('Glow Lamp', 'Lamps', 'Brightco', ['price' => 700]);
    $id = Category::where('name', 'Lamps')->value('id');
    foreach (range(1, 30) as $i) {
        RateLimiter::hit('internal-ai-enrichment-http', 60);
    }

    $run = app(VocabularyEnricher::class)->enrich('category', $id);
    expect($run->status)->toBe('failed')->and($run->error)->toContain('Rate limited');
    Http::assertNothingSent();

    RateLimiter::clear('internal-ai-enrichment-http');
    vocabWikiFor('Lamps', aliases: ['lantern stand']);
    app(VocabularyEnricher::class)->enrich('category', $id);
    $sent = count(Http::recorded());
    app(VocabularyEnricher::class)->enrich('category', $id);

    expect($sent)->toBeGreaterThan(0)->and(count(Http::recorded()))->toBe($sent);
});

it('enriches a product through its category, brand and specification names, and links feature words to the product', function () {
    $product = stressProduct('Glow Lamp', 'Lamps', 'Brightco', ['price' => 700, 'specifications' => [['key' => 'Waterproof', 'value' => 'IP67']]]);
    vocabWikiFor('Waterproof', aliases: ['moisture shield']);

    $run = app(VocabularyEnricher::class)->enrich('product', $product->id);

    expect($run->status)->toBe('succeeded')
        ->and(InternalAiVocabularyTerm::where('normalized_term', 'moisture shield')->where('canonical_key', 'waterproof')->value('product_id'))->toBe($product->id);
    Queue::assertPushed(EnrichInternalAiVocabularyJob::class, fn ($job) => $job->subjectType === 'category');
});

it('keeps answering from its built-in vocabulary when the vocabulary tables are gone', function () {
    stressProduct('Glow Lamp', 'Lamps', 'Brightco', ['price' => 700]);
    $hybrid = require database_path('migrations/2026_12_22_200000_create_internal_ai_hybrid_learning_tables.php');
    $tables = require database_path('migrations/2026_12_22_100000_create_internal_ai_vocabulary_tables.php');
    $hybrid->down();
    Schema::drop('internal_ai_vocabulary_terms');
    Cache::flush();

    $reply = vocabChat('Glow Lamp price');
    $tables->down();
    $tables->up();
    $hybrid->up();

    expect($reply)->toContain('Glow Lamp');
});

it('changes no order, support message, cart or action setting while discovering vocabulary', function () {
    stressProduct('Zing Gizmo One', 'Gizmos', 'Zingco', ['price' => 500]);
    vocabWikiFor('Gizmos', aliases: ['gadgetry'], bn: 'গিজমো');
    $before = [Order::count(), ContactMessage::count(), Cart::count()];

    app(VocabularyEnricher::class)->enrich('category', Category::where('name', 'Gizmos')->value('id'));
    vocabChat('place my order for Zing Gizmo One');

    expect([Order::count(), ContactMessage::count(), Cart::count()])->toBe($before)
        ->and(Setting::where('key', 'internal_ai_actions')->value('value'))->toBe([]);
});
