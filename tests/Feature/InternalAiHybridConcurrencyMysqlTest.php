<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\InternalAiEnrichmentRun;
use App\Models\InternalAiLearningObservation;
use App\Models\InternalAiVocabularyTerm;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/*
 * Real parallel processes against a real InnoDB server (MySQL or MariaDB): the same phrase learned, and the same
 * category enriched, by several processes at the same instant. SQLite cannot show any of this. Runs only on a
 * disposable `shoppydrive_test_*` database; on the default in-memory SQLite it is skipped. Each child refuses to run
 * against any other database name.
 */
const HYC_CHILD = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (preg_match('/^shoppydrive_test_[a-z0-9_]+$/', Illuminate\Support\Facades\DB::connection()->getDatabaseName()) !== 1) {
    fwrite(STDERR, 'Refusing to run against this database.');
    exit(3);
}

[, $mode, $start, $arg] = $argv;
usleep((int) max(0, ((float) $start - microtime(true)) * 1000000));

if ($mode === 'learn') {
    $answer = json_decode($arg, true);
    $app->make(App\Services\InternalAi\Hybrid\HybridLearning::class)->learn('quibblet zorbu wanted '.$answer['phrase'], $answer, $answer['rewrite'], 'bl');
    echo json_encode(['ok' => true]);
} else {
    config(['internal_ai_enrichment.enabled' => true]);
    Illuminate\Support\Facades\Http::fake([
        'www.wikidata.org/*' => function ($request) {
            if (($request['action'] ?? '') === 'wbsearchentities') {
                return Illuminate\Support\Facades\Http::response(['search' => [['id' => 'Q1234', 'label' => 'Wristwatch', 'description' => 'wearable computer']]]);
            }

            return Illuminate\Support\Facades\Http::response(['entities' => ['Q1234' => ['labels' => ['en' => ['value' => 'Wristwatch']], 'aliases' => ['en' => [['value' => 'timepiece'], ['value' => 'chronometer']]], 'descriptions' => ['en' => ['value' => 'wearable computer']]]]]);
        },
        'en.wikipedia.org/*' => Illuminate\Support\Facades\Http::response(['query' => ['pages' => [['title' => 'Wristwatch', 'langlinks' => []]], 'backlinks' => []]]),
    ]);
    $run = $app->make(App\Services\InternalAi\Enrichment\VocabularyEnricher::class)->enrich('category', (int) $arg);
    echo json_encode(['status' => $run->status]);
}
PHP;

beforeEach(function () {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Needs MySQL/MariaDB on a disposable shoppydrive_test_* database.');
    }

    // Leave the test's own transaction: the other processes must see these rows.
    DB::purge();
});

afterEach(function () {
    if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');

        foreach (['internal_ai_learning_observations', 'internal_ai_vocabulary_terms', 'internal_ai_enrichment_runs', 'internal_ai_hybrid_daily', 'categories', 'cache_locks'] as $table) {
            DB::table($table)->delete();
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }
});

/** @return list<InvokedProcess> */
function hycRace(int $count, string $mode, string $arg): array
{
    $db = config('database.connections.'.config('database.default'));
    $start = microtime(true) + 6.0;
    $prefix = 'hyc_'.Str::random(6);

    return array_map(fn () => Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => config('database.default'), 'DB_HOST' => (string) $db['host'], 'DB_PORT' => (string) $db['port'], 'DB_USERNAME' => (string) $db['username'],
        'DB_PASSWORD' => (string) $db['password'], 'DB_DATABASE' => (string) $db['database'], 'DB_URL' => '', 'DB_SOCKET' => '', 'MAIL_MAILER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'CACHE_STORE' => 'file', 'CACHE_PREFIX' => $prefix,
    ])->timeout(120)->start(['php', '-r', HYC_CHILD, $mode, (string) $start, $arg]), range(1, $count));
}

function hycWait(array $processes): void
{
    foreach ($processes as $process) {
        $result = $process->wait();
        expect($result->exitCode())->toBe(0, $result->errorOutput().$result->output());
    }
}

it('records one observation and one pattern when several processes learn the same phrase at once', function (string $phrase, ?string $category, string $intent, string $rewrite) {
    $category !== null && Category::factory()->create(['name' => $category, 'is_active' => true]);
    $answer = ['intent' => $intent, 'category' => $category, 'attribute' => null, 'confidence' => 0.9, 'clarify' => false, 'tokens_in' => 10, 'tokens_out' => 5, 'phrase' => $phrase, 'rewrite' => $rewrite];

    hycWait(hycRace(6, 'learn', json_encode($answer)));

    expect(InternalAiLearningObservation::count())->toBe(1)
        ->and(InternalAiVocabularyTerm::where('vocabulary_type', 'learned_pattern')->count())->toBe(1)
        ->and(InternalAiLearningObservation::first()->groq_calls)->toBe(6)
        ->and(InternalAiLearningObservation::first()->status)->toBe('provisional');
})->with([
    'a category and no attribute (empty values never collide in a unique key)' => ['gadget', 'Hyc Watches', 'product_search', 'hyc watches'],
    'no category at all' => ['postage', null, 'delivery', 'delivery charge'],
]);

it('stores each enrichment candidate once when several processes enrich the same category at once', function () {
    $category = Category::factory()->create(['name' => 'Wristwatch', 'is_active' => true]);

    hycWait(hycRace(5, 'enrich', (string) $category->id));

    $keys = InternalAiVocabularyTerm::query()->get(['normalized_term', 'canonical_key', 'language'])->map(fn ($t): string => implode('|', [$t->normalized_term, $t->canonical_key, $t->language]));

    expect($keys->count())->toBeGreaterThan(0)->and($keys->unique()->count())->toBe($keys->count())->and(InternalAiEnrichmentRun::count())->toBeGreaterThanOrEqual(1);
});
