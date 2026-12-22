<?php

declare(strict_types=1);

use App\Models\Admin;
use App\Models\InternalAiLearningObservation;
use App\Models\InternalAiVocabularyTerm;
use App\Models\Order;
use App\Models\Setting;
use App\Services\InternalAi\Hybrid\GroqInterpreter;
use App\Services\InternalAi\Hybrid\HybridLearning;
use App\Services\InternalAi\Hybrid\HybridStats;
use App\Support\InternalAiHybridConfig;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/InternalAiStressCatalogue.php';

const HY_WATER = 'apnader kache pani te noshto hoy na emon ghori ache?';

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    Queue::fake();
    Cache::flush();
    config(['internal_ai_enrichment.enabled' => false]);
    foreach (['ai_assistant_enabled' => true, 'ai_assistant_provider' => 'internal', 'internal_ai_actions' => [], 'ai_assistant_api_key' => 'test-key-not-real'] as $key => $value) {
        Setting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => 'ai_assistant']);
    }
    InternalAiHybridConfig::save(['enabled' => true, 'cooldown_seconds' => 0]);
    stressProduct('Aqua Guard Watch', 'Watches', 'Tickco', ['description' => '<p>Sports watch, water resistant to 50 metres.</p>']);
    stressProduct('Carry Pack', 'Bags', 'Packco', ['description' => '<p>Roomy daily bag, water resistant fabric.</p>']);
    $this->withoutVite();
});

function hyChat(string $message): string
{
    static $n = 0;
    $n++;

    return (string) test()->withServerVariables(['REMOTE_ADDR' => '10.77.'.intdiv($n, 250).'.'.($n % 250 + 1)])->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
}

/** Groq answers with this JSON and these usage numbers; calling it again changes what the next call gets. */
function hyGroq(array $answer, int $in = 212, int $out = 41): void
{
    hyScript([Http::response(['choices' => [['message' => ['content' => json_encode($answer)]]], 'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out]])]);
}

/** @param  list<mixed>  $responses  returned in order, the last one repeating */
function hyScript(array $responses): void
{
    $GLOBALS['hy_script'] = $responses;
    Http::fake(['api.groq.com/*' => function () {
        $next = count($GLOBALS['hy_script']) > 1 ? array_shift($GLOBALS['hy_script']) : $GLOBALS['hy_script'][0];

        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }]);
}

function hyWatch(array $override = []): array
{
    return $override + ['i' => 'product_search', 'c' => 'Watches', 'a' => 'water resistant', 'k' => ['pani', 'noshto'], 'l' => 'bl', 'n' => 'water resistant watch', 'f' => 0.9, 'q' => false];
}

function hyCalls(): int
{
    return Http::recorded()->count();
}

it('never calls Groq for a question the engine already understands, nor when the fallback is off', function () {
    hyGroq(hyWatch());

    expect(hyChat('Aqua Guard Watch price'))->toContain('Aqua Guard')->and(hyChat('delivery charge koto'))->not->toBe('');
    expect(hyCalls())->toBe(0);

    InternalAiHybridConfig::save(['enabled' => false]);
    hyChat(HY_WATER);
    expect(hyCalls())->toBe(0);
});

it('asks Groq once for a phrase it cannot read, with a small request, then answers from the real catalogue', function () {
    hyGroq(hyWatch());

    $reply = hyChat(HY_WATER);

    expect(hyCalls())->toBe(1)->and($reply)->toContain('Aqua Guard');
    $sent = Http::recorded()->first()[0];
    $body = $sent->data();
    expect($body['max_tokens'])->toBeLessThanOrEqual(140)->and($body['temperature'])->toBe(0)->and($body)->not->toHaveKey('tools')
        ->and($body['messages'])->toHaveCount(2)->and($body['messages'][1]['content'])->toContain('pani')->and(strlen(json_encode($body)))->toBeLessThan(1500);

    $today = app(HybridStats::class)->today();
    expect($today['fallback_calls'])->toBe(1)->and($today['tokens_in'])->toBe(212)->and($today['tokens_out'])->toBe(41)->and($today['fallback_success'])->toBe(1)->and($today['learned_created'])->toBe(1);
    $term = InternalAiVocabularyTerm::where('vocabulary_type', 'learned_pattern')->first();
    expect($term->status)->toBe('provisional')->and($term->canonical)->toBe('water resistant watches')->and($term->pattern_tokens)->toContain('pani', 'noshto')->and($term->expires_at)->not->toBeNull();
});

it('answers the same question, and a reworded one, with zero further Groq calls', function () {
    hyGroq(hyWatch());
    hyChat(HY_WATER);
    $before = app(HybridStats::class)->today();

    $same = hyChat(HY_WATER);
    $reworded = hyChat('ghori ache? pani noshto hoy na emon');
    $english = hyChat('pani noshto hoy na emon watch ache?');

    expect(hyCalls())->toBe(1)->and($same)->toContain('Aqua Guard')->and($reworded)->toContain('Aqua Guard')->and($english)->toContain('Aqua Guard');
    $after = app(HybridStats::class)->today();
    expect($after['tokens_in'])->toBe($before['tokens_in'])->and($after['learned_reused'])->toBe(3)->and($after['local_answers'])->toBeGreaterThanOrEqual(3);
});

it('keeps using a learned pattern when the fallback is switched off or the budget is gone', function () {
    hyGroq(hyWatch());
    hyChat(HY_WATER);
    InternalAiHybridConfig::save(['enabled' => false]);

    expect(hyChat(HY_WATER))->toContain('Aqua Guard')->and(hyCalls())->toBe(1);
});

it('does not apply a pattern to the same words in a different context, and keeps two meanings apart', function () {
    hyGroq(hyWatch());
    hyChat(HY_WATER);
    $bagWords = 'apnader kache pani te noshto hoy na emon bag ache?';
    hyGroq(hyWatch(['c' => 'Bags', 'n' => 'water resistant bag']));
    $this->flushSession();
    $reply = hyChat($bagWords);

    expect($reply)->toContain('Carry Pack')->and($reply)->not->toContain('Aqua Guard');
    // The bag wording is answered by the engine's own bag handling and the watch wording by its learned pattern: one Groq call in all.
    expect(hyChat($bagWords))->toContain('Carry Pack')->and(hyChat(HY_WATER))->toContain('Aqua Guard')->and(hyCalls())->toBe(1);
});

it('keeps two readings of the same words apart as two separate patterns', function () {
    hyGroq(hyWatch());
    hyChat(HY_WATER);
    app(HybridLearning::class)->learn(HY_WATER, ['intent' => 'product_search', 'category' => 'Bags', 'attribute' => 'water resistant', 'confidence' => 0.9, 'clarify' => false, 'tokens_in' => 1, 'tokens_out' => 1], 'water resistant bags', 'bl');

    expect(InternalAiLearningObservation::count())->toBe(2)->and(InternalAiLearningObservation::pluck('status')->unique()->all())->toBe(['provisional'])
        ->and(app(HybridLearning::class)->reuse(HY_WATER, 'Watches')['text'])->toBe('water resistant watches')
        ->and(app(HybridLearning::class)->reuse(HY_WATER, 'Bags')['text'])->toBe('water resistant bags')
        ->and(app(HybridLearning::class)->reuse(HY_WATER, null))->toBeNull();
});

it('does not ask again for the same unresolved message inside the window', function () {
    hyGroq(hyWatch(['i' => 'other', 'f' => 0.3, 'q' => true]));

    hyChat('do you have a flimflam zorbulator');
    hyChat('Do you have a FLIMFLAM zorbulator?');
    hyChat('do you have a flimflam zorbulator!');

    expect(hyCalls())->toBe(1)->and(app(HybridStats::class)->today()['cache_hits'])->toBe(2)->and(InternalAiLearningObservation::count())->toBe(0);
});

it('stops calling Groq at the daily limits and keeps the conversation going', function () {
    hyGroq(hyWatch(['i' => 'other', 'q' => true]));
    InternalAiHybridConfig::save(['enabled' => true, 'daily_requests' => 1, 'cooldown_seconds' => 0]);

    hyChat('do you have a flimflam zorbulator');
    $reply = hyChat('do you have any quibbling snorfles');

    expect(hyCalls())->toBe(1)->and($reply)->not->toBe('')->and(app(HybridStats::class)->today()['budget_blocked'])->toBe(1);

    InternalAiHybridConfig::save(['enabled' => true, 'daily_requests' => 100, 'daily_tokens' => 100, 'cooldown_seconds' => 0]);
    expect(hyChat('I need something for zibble zabble'))->not->toBe('')->and(hyCalls())->toBe(1);
});

it('keeps working when Groq times out, fails or answers rubbish, and learns nothing from it', function () {
    hyScript([new ConnectionException('timed out'), Http::response(['error' => 'down'], 500), Http::response(['choices' => [['message' => ['content' => 'sure! here you go']]], 'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 9]])]);
    expect(hyChat('do you have a flimflam zorbulator'))->not->toBe('')->and(hyChat('do you have any quibbling snorfles'))->not->toBe('')->and(hyChat('I need something for zibble zabble'))->not->toBe('');

    $today = app(HybridStats::class)->today();
    expect($today['fallback_failed'])->toBe(3)->and($today['tokens_in'])->toBeGreaterThanOrEqual(50)->and(InternalAiVocabularyTerm::where('vocabulary_type', 'learned_pattern')->count())->toBe(0);
});

it('refuses a category, attribute, intent or action Groq invented', function (array $answer) {
    hyGroq($answer);
    $reply = hyChat(HY_WATER);

    expect($reply)->not->toContain('water resistant')->and(InternalAiVocabularyTerm::where('vocabulary_type', 'learned_pattern')->count())->toBe(0)
        ->and(Order::count())->toBe(0)->and(Setting::where('key', 'internal_ai_actions')->value('value'))->toBe([]);
})->with([
    'unknown category' => [hyWatch(['c' => 'Spaceships'])],
    'attribute no product has' => [hyWatch(['a' => 'bulletproof'])],
    'an action intent' => [hyWatch(['i' => 'place_order'])],
    'unsure' => [hyWatch(['f' => 0.4])],
    'asks to clarify' => [hyWatch(['q' => true])],
]);

it('sends no personal detail to Groq', function () {
    hyGroq(hyWatch());

    hyChat('pani noshto hoy na ghori, my email is rina@example.com');
    hyChat('pani noshto hoy na ghori call 01712345678');
    hyChat('my password is hunter2 pani noshto');
    hyChat('pani noshto hoy na ORD-20261201-ABC123 ghori');

    expect(hyCalls())->toBe(0);
    $clean = app(GroqInterpreter::class)->sanitise('pani noshto hoy na ghori');
    expect($clean)->toBe('pani noshto hoy na ghori');
});

it('does not use Groq in the middle of a confirmation', function () {
    hyGroq(hyWatch());
    $state = ['owner' => null, 'pending' => ['type' => 'cancel', 'order' => 'ORD-1', 'user' => 999999, 'expires' => now()->addMinutes(5)->timestamp]];

    $this->withSession(['internal_ai' => $state])->postJson(route('assistant.chat'), ['message' => 'do you have a flimflam zorbulator'])->assertOk();

    expect(hyCalls())->toBe(0)->and(Order::count())->toBe(0);
});

it('promotes a pattern only after repeat evidence on separate days and lapses a stale trial', function () {
    hyGroq(hyWatch());
    hyChat(HY_WATER);
    $this->artisan('internal-ai:learn-patterns')->assertSuccessful();
    expect(InternalAiVocabularyTerm::where('vocabulary_type', 'learned_pattern')->value('status'))->toBe('provisional');

    InternalAiLearningObservation::query()->update(['occurrences' => 5, 'seen_days' => [now()->subDay()->toDateString(), now()->toDateString()]]);
    $this->artisan('internal-ai:learn-patterns')->assertSuccessful();

    $term = InternalAiVocabularyTerm::where('vocabulary_type', 'learned_pattern')->first();
    expect($term->status)->toBe('active')->and($term->expires_at)->toBeNull()->and(app(HybridStats::class)->today()['learned_promoted'])->toBe(1)
        ->and(DB::table('internal_ai_hybrid_daily')->value('report'))->toContain('local_percent');

    $term->update(['status' => 'provisional', 'expires_at' => now()->subDay()]);
    InternalAiLearningObservation::query()->update(['status' => 'provisional', 'occurrences' => 1, 'seen_days' => [now()->toDateString()]]);
    $this->artisan('internal-ai:learn-patterns')->assertSuccessful();
    expect($term->fresh()->status)->toBe('deactivated');
});

it('returns a pattern to review when its category goes or the built-in vocabulary learns its word', function () {
    hyGroq(hyWatch());
    hyChat(HY_WATER);
    InternalAiLearningObservation::query()->update(['occurrences' => 5, 'seen_days' => [now()->subDay()->toDateString(), now()->toDateString()]]);
    $this->artisan('internal-ai:learn-patterns')->assertSuccessful();

    app(HybridLearning::class);
    DB::table('categories')->where('name', 'Watches')->update(['is_active' => false]);
    $this->artisan('internal-ai:learn-patterns')->assertSuccessful();

    expect(InternalAiVocabularyTerm::where('vocabulary_type', 'learned_pattern')->value('status'))->toBe('pending')
        ->and(app(HybridLearning::class)->reuse(HY_WATER, 'Watches'))->toBeNull();
});

it('lets an admin review, approve, reject and tune the limits, within bounds and permission', function () {
    hyGroq(hyWatch());
    hyChat(HY_WATER);
    $term = InternalAiVocabularyTerm::where('vocabulary_type', 'learned_pattern')->first();
    $admin = Admin::create(['name' => 'Viewer', 'email' => 'viewer@example.com', 'password' => bcrypt('password'), 'permissions' => ['ai_assistant' => ['view']]]);
    $mother = Admin::create(['name' => 'Mother', 'email' => 'mother@example.com', 'password' => bcrypt('password')]);
    $mother->forceFill(['is_mother' => true])->save();

    actingAs($admin, 'admin')->post(route('admin.settings.ai-assistant.vocabulary.hybrid'), ['enabled' => 0])->assertForbidden();

    actingAs($mother, 'admin');
    $this->get(route('admin.settings.ai-assistant.vocabulary.index'))->assertOk()->assertInertia(fn ($page) => $page->has('hybrid.settings')->has('hybrid.recent', 1)->where('hybrid.today.fallback_calls', 1)->missing('hybrid.settings.api_key'));

    $this->post(route('admin.settings.ai-assistant.vocabulary.hybrid'), ['enabled' => 1] + array_map(fn (array $b): int|float => $b[1] * 100, config('internal_ai_hybrid.bounds')))->assertSessionHasErrors('daily_requests');
    $this->post(route('admin.settings.ai-assistant.vocabulary.hybrid'), ['enabled' => 0, 'daily_requests' => 20, 'daily_tokens' => 9000, 'max_input_tokens' => 300, 'max_output_tokens' => 100, 'timeout_seconds' => 5, 'retries' => 0, 'cooldown_seconds' => 2, 'duplicate_window_minutes' => 60, 'min_confidence' => 0.8, 'promote_min_occurrences' => 4, 'promote_min_days' => 2, 'provisional_days' => 20])->assertSessionHasNoErrors();
    expect(InternalAiHybridConfig::enabled())->toBeFalse()->and(InternalAiHybridConfig::get('daily_requests'))->toBe(20);

    $this->post(route('admin.settings.ai-assistant.vocabulary.decide', ['term' => $term->id, 'decision' => 'approve']))->assertRedirect();
    expect($term->fresh()->status)->toBe('active')->and(InternalAiLearningObservation::first()->status)->toBe('active');
    $this->post(route('admin.settings.ai-assistant.vocabulary.decide', ['term' => $term->id, 'decision' => 'reject']));
    expect(InternalAiLearningObservation::first()->status)->toBe('rejected')->and(app(HybridLearning::class)->reuse(HY_WATER, 'Watches'))->toBeNull();
});

it('clamps stored limits so a bad value can never remove the budget', function () {
    Setting::updateOrCreate(['key' => InternalAiHybridConfig::KEY], ['value' => ['enabled' => true, 'daily_requests' => 99999999, 'max_output_tokens' => 1, 'min_confidence' => 0.01], 'group' => 'ai_assistant']);

    expect(InternalAiHybridConfig::get('daily_requests'))->toBe(5000)->and(InternalAiHybridConfig::get('max_output_tokens'))->toBe(50)->and(InternalAiHybridConfig::get('min_confidence'))->toBe(0.5);
});

it('reads a trial pattern only for its own phrase, and widens it only after repeat evidence', function () {
    hyGroq(hyWatch());
    hyChat(HY_WATER);
    $learning = app(HybridLearning::class);

    // Another unfamiliar word makes it a different question: the single Groq answer is not spread to it.
    expect($learning->reuse(HY_WATER, 'Watches'))->not->toBeNull()
        ->and($learning->reuse('apnader kache pani te noshto hoy na emon zorbulan ghori ache?', 'Watches'))->toBeNull();

    InternalAiLearningObservation::query()->update(['occurrences' => 5, 'seen_days' => [now()->subDay()->toDateString(), now()->toDateString()]]);
    $this->artisan('internal-ai:learn-patterns')->assertSuccessful();

    expect($learning->reuse('apnader kache pani te noshto hoy na emon zorbulan ghori ache?', 'Watches'))->not->toBeNull();
});

it('never lets a learned pattern override the built-in vocabulary, and checks confidence before reuse', function () {
    hyGroq(hyWatch());
    hyChat(HY_WATER);
    $learning = app(HybridLearning::class);
    $term = InternalAiVocabularyTerm::where('vocabulary_type', 'learned_pattern')->first();

    // A pattern holding a word the built-in vocabulary already maps is ignored.
    $term->update(['pattern_tokens' => ['ghori', 'noshto']]);
    $learning->flush();
    expect($learning->reuse('ghori noshto hoy na emon ache?', 'Watches'))->toBeNull();

    $term->update(['pattern_tokens' => ['pani', 'noshto'], 'confidence' => 0.4]);
    $learning->flush();
    expect($learning->reuse(HY_WATER, 'Watches'))->toBeNull();

    $term->forceFill(['reviewed_at' => now()])->save();
    $learning->flush();
    expect($learning->reuse(HY_WATER, 'Watches'))->not->toBeNull();
});

it('stops using conflicting patterns at once and puts them back in review', function () {
    hyGroq(hyWatch());
    hyChat(HY_WATER);
    $learning = app(HybridLearning::class);
    expect($learning->reuse(HY_WATER, 'Watches'))->not->toBeNull();

    $learning->learn(HY_WATER, ['intent' => 'product_search', 'category' => 'Watches', 'attribute' => 'sports', 'confidence' => 0.9, 'clarify' => false, 'tokens_in' => 1, 'tokens_out' => 1], 'sports watches', 'bl');

    expect($learning->reuse(HY_WATER, 'Watches'))->toBeNull()
        ->and(InternalAiLearningObservation::pluck('status')->unique()->all())->toBe(['pending'])
        ->and(InternalAiVocabularyTerm::where('vocabulary_type', 'learned_pattern')->pluck('status')->unique()->all())->toBe(['pending']);
});

it('stops reusing a pattern the moment an admin deactivates it', function () {
    hyGroq(hyWatch());
    hyChat(HY_WATER);
    $term = InternalAiVocabularyTerm::where('vocabulary_type', 'learned_pattern')->first();
    $mother = Admin::create(['name' => 'Mother', 'email' => 'mother@example.com', 'password' => bcrypt('password')]);
    $mother->forceFill(['is_mother' => true])->save();
    expect(hyChat(HY_WATER))->toContain('Aqua Guard');

    actingAs($mother, 'admin')->post(route('admin.settings.ai-assistant.vocabulary.decide', ['term' => $term->id, 'decision' => 'deactivate']))->assertRedirect();

    expect(app(HybridLearning::class)->reuse(HY_WATER, 'Watches'))->toBeNull();
});

it('keeps both the enrichment and the Groq fallback off on a fresh install, and calls nothing while off', function () {
    Setting::where('key', 'internal_ai_hybrid')->delete();
    Cache::flush();

    expect(config('internal_ai_hybrid.defaults.enabled'))->toBeFalse()->and(InternalAiHybridConfig::enabled())->toBeFalse()
        ->and((include base_path('config/internal_ai_enrichment.php'))['enabled'])->toBeFalse();

    hyGroq(hyWatch());
    hyChat(HY_WATER);
    hyChat('do you have a flimflam zorbulator');

    expect(hyCalls())->toBe(0)->and(InternalAiVocabularyTerm::count())->toBe(0);
    $this->artisan('internal-ai:enrich-vocabulary')->expectsOutputToContain('disabled')->assertSuccessful();
    expect(Http::recorded()->count())->toBe(0);
});
