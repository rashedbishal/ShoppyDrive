<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\InternalAiEnrichmentRun;
use App\Models\InternalAiVocabularyTerm;
use App\Models\Product;
use App\Services\InternalAi\Enrichment\VocabularyEnricher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/InternalAiStressCatalogue.php';

/*
 * The vocabulary tables on a real MySQL/MariaDB server: index sizes, collation, foreign-key rules, JSON columns,
 * duplicate keys, rollback. Runs only on a disposable `shoppydrive_test_*` database (Tests\SafeTestDatabase
 * refuses any other); on the default in-memory SQLite it is skipped.
 */

const VOCAB_MIGRATION = 'migrations/2026_12_22_100000_create_internal_ai_vocabulary_tables.php';

beforeEach(function () {
    if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('Needs MySQL/MariaDB on a disposable shoppydrive_test_* database.');
    }

    Http::preventStrayRequests();
    config(['internal_ai_enrichment.enabled' => true]);
    Queue::fake();
    Cache::flush();
    RateLimiter::clear('internal-ai-enrichment-http');
});

function vocabRow(array $overrides = []): array
{
    return $overrides + [
        'term' => 'zorb', 'normalized_term' => 'zorb', 'canonical' => 'Zorbs', 'canonical_key' => 'zorbs', 'language' => 'en', 'vocabulary_type' => 'category_synonym',
        'source' => 'wikidata', 'confidence' => 0.85, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
    ];
}

it('creates both tables as InnoDB with an index well inside the utf8mb4 key limit', function () {
    $tables = collect(DB::select("SELECT TABLE_NAME n, ENGINE e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('internal_ai_vocabulary_terms','internal_ai_enrichment_runs') ORDER BY TABLE_NAME"))->pluck('e', 'n');
    expect($tables->all())->toBe(['internal_ai_enrichment_runs' => 'InnoDB', 'internal_ai_vocabulary_terms' => 'InnoDB']);

    $unique = DB::select("SELECT COLUMN_NAME c, NON_UNIQUE u FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'internal_ai_vocabulary_terms' AND INDEX_NAME = 'ai_vocab_term_unique' ORDER BY SEQ_IN_INDEX");
    expect(collect($unique)->pluck('c')->all())->toBe(['normalized_term', 'canonical_key', 'language'])->and(collect($unique)->pluck('u')->unique()->map(fn ($v) => (int) $v)->all())->toBe([0]);

    $bytes = (int) DB::selectOne("SELECT SUM(CHARACTER_MAXIMUM_LENGTH) * 4 b FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'internal_ai_vocabulary_terms' AND COLUMN_NAME IN ('normalized_term','canonical_key','language')")->b;
    expect($bytes)->toBe(648)->toBeLessThan(3072);
});

it('uses a binary collation for the key words and utf8mb4 for the text columns', function () {
    $cols = collect(DB::select("SELECT COLUMN_NAME c, COLLATION_NAME k, CHARACTER_SET_NAME s FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'internal_ai_vocabulary_terms' AND COLUMN_NAME IN ('term','normalized_term','canonical_key','canonical')"))->keyBy('c');

    expect($cols['normalized_term']->k)->toBe('utf8mb4_bin')->and($cols['canonical_key']->k)->toBe('utf8mb4_bin')
        ->and($cols['term']->s)->toBe('utf8mb4')->and($cols['canonical']->s)->toBe('utf8mb4');
});

it('stores the JSON columns as JSON (or MariaDB\'s JSON alias) and round-trips Bengali text exactly', function () {
    $types = collect(DB::select("SELECT COLUMN_NAME c, DATA_TYPE t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'internal_ai_vocabulary_terms' AND COLUMN_NAME IN ('alternatives','context_words')"))->pluck('t', 'c');
    expect($types->every(fn ($t) => in_array($t, ['json', 'longtext'], true)))->toBeTrue();

    $term = InternalAiVocabularyTerm::create(vocabRow(['term' => 'স্মার্ট ঘড়ি', 'normalized_term' => 'স্মার্ট ঘড়ি', 'language' => 'bn', 'context_words' => ['সস্তা', 'cheap'], 'alternatives' => ['x']]));
    $fresh = InternalAiVocabularyTerm::find($term->id);

    expect($fresh->term)->toBe('স্মার্ট ঘড়ি')->and($fresh->context_words)->toBe(['সস্তা', 'cheap'])->and($fresh->confidence)->toBe(0.85)->and($fresh->confidence)->toBeFloat();
});

it('rejects a duplicate term/meaning/language but allows the same word for another meaning or language', function () {
    DB::table('internal_ai_vocabulary_terms')->insert(vocabRow());

    expect(fn () => DB::table('internal_ai_vocabulary_terms')->insert(vocabRow()))->toThrow(UniqueConstraintViolationException::class);

    DB::table('internal_ai_vocabulary_terms')->insert(vocabRow(['canonical' => 'Other', 'canonical_key' => 'other']));
    DB::table('internal_ai_vocabulary_terms')->insert(vocabRow(['language' => 'bl']));

    expect(DB::table('internal_ai_vocabulary_terms')->count())->toBe(3);
});

it('does not merge words that differ only by accent, case or a Bengali vowel sign', function () {
    foreach (['café', 'cafe', 'Zorb', 'zorb', 'ডেলিভারি', 'ডেলিভারী', 'কুল', 'কূল'] as $word) {
        DB::table('internal_ai_vocabulary_terms')->insert(vocabRow(['term' => $word, 'normalized_term' => $word]));
    }

    expect(DB::table('internal_ai_vocabulary_terms')->count())->toBe(8);
});

it('keeps the vocabulary row and clears the link when its category or product is deleted', function () {
    $product = stressProduct('Zing Gizmo One', 'Gizmos', 'Zingco', ['price' => 500]);
    $category = Category::where('name', 'Gizmos')->first();
    $a = InternalAiVocabularyTerm::create(vocabRow(['term' => 'gizmo a', 'normalized_term' => 'gizmo a', 'category_id' => $category->id]));
    $b = InternalAiVocabularyTerm::create(vocabRow(['term' => 'gizmo b', 'normalized_term' => 'gizmo b', 'product_id' => $product->id]));

    $rules = collect(DB::select("SELECT DELETE_RULE r FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'internal_ai_vocabulary_terms'"))->pluck('r');
    expect($rules)->toHaveCount(3)->and($rules->unique()->all())->toBe(['SET NULL']);

    $product->forceDelete();
    expect($b->fresh())->not->toBeNull()->and($b->fresh()->product_id)->toBeNull();

    DB::table('products')->where('category_id', $category->id)->delete();
    $category->forceDelete();
    expect($a->fresh())->not->toBeNull()->and($a->fresh()->category_id)->toBeNull();
});

it('rolls back cleanly and migrates up again, leaving no tables behind in between', function () {
    $migration = require database_path(VOCAB_MIGRATION);
    $hybrid = require database_path('migrations/2026_12_22_200000_create_internal_ai_hybrid_learning_tables.php');

    $hybrid->down();
    $migration->down();
    expect(Schema::hasTable('internal_ai_vocabulary_terms'))->toBeFalse()->and(Schema::hasTable('internal_ai_enrichment_runs'))->toBeFalse()->and(Schema::hasTable('internal_ai_learning_observations'))->toBeFalse();

    $migration->up();
    $hybrid->up();
    expect(Schema::hasTable('internal_ai_vocabulary_terms'))->toBeTrue()->and(Schema::hasColumn('internal_ai_vocabulary_terms', 'pattern_tokens'))->toBeTrue()->and(Schema::hasTable('internal_ai_hybrid_daily'))->toBeTrue();
    InternalAiVocabularyTerm::create(vocabRow());
    expect(InternalAiVocabularyTerm::count())->toBe(1);
});

it('keeps a learning observation when its pattern is deleted and holds two meanings of one phrase apart', function () {
    $term = InternalAiVocabularyTerm::create(vocabRow());
    $base = ['phrase_hash' => sha1('x'), 'phrase' => 'x y', 'language' => 'bl', 'intent' => 'product_search', 'first_seen_at' => now(), 'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now()];
    DB::table('internal_ai_learning_observations')->insert($base + ['category' => 'Watches', 'attribute' => 'water resistant', 'term_id' => $term->id]);
    DB::table('internal_ai_learning_observations')->insert($base + ['category' => 'Bags', 'attribute' => 'water resistant']);

    expect(fn () => DB::table('internal_ai_learning_observations')->insert($base + ['category' => 'Bags', 'attribute' => 'water resistant']))->toThrow(UniqueConstraintViolationException::class);

    $term->delete();
    expect(DB::table('internal_ai_learning_observations')->count())->toBe(2)->and(DB::table('internal_ai_learning_observations')->whereNotNull('term_id')->count())->toBe(0);
});

it('discovers, stores and repeats safely on MySQL, ignoring over-long source words instead of failing', function () {
    stressProduct('Glow Lamp', 'Lamps', 'Brightco', ['price' => 700]);
    $long = str_repeat('আ', 70);
    Http::fake([
        'www.wikidata.org/*' => fn ($r) => ($r['action'] ?? '') === 'wbsearchentities'
            ? Http::response(['search' => [['id' => 'Q5', 'label' => 'Lamps', 'description' => 'light source']]])
            : Http::response(['entities' => ['Q5' => ['labels' => ['en' => ['value' => 'Lamps']], 'aliases' => ['en' => [['value' => 'lantern stand'], ['value' => str_repeat('long word ', 12)]], 'bn' => [['value' => $long]]], 'descriptions' => ['en' => ['value' => 'light source']]]]]),
        'en.wikipedia.org/*' => Http::response(['query' => ['pages' => [['title' => 'Lamps']], 'backlinks' => []]]),
    ]);
    $id = Category::where('name', 'Lamps')->value('id');

    $first = app(VocabularyEnricher::class)->enrich('category', $id);
    $rows = InternalAiVocabularyTerm::orderBy('id')->get(['id', 'normalized_term', 'status', 'confidence'])->toArray();
    $second = app(VocabularyEnricher::class)->enrich('category', $id);

    expect($first->status)->toBe('succeeded')->and($second->status)->toBe('succeeded')
        ->and(InternalAiVocabularyTerm::orderBy('id')->get(['id', 'normalized_term', 'status', 'confidence'])->toArray())->toBe($rows)
        ->and(InternalAiVocabularyTerm::where('normalized_term', 'lantern stand')->value('status'))->toBe('active')
        ->and(InternalAiVocabularyTerm::pluck('normalized_term')->contains(fn ($t) => mb_strlen($t) > 60))->toBeFalse()
        ->and(InternalAiEnrichmentRun::count())->toBe(2);
});

it('treats a decimal confidence read back from MySQL as a number everywhere it is compared', function () {
    InternalAiVocabularyTerm::create(vocabRow(['normalized_term' => 'low', 'term' => 'low', 'confidence' => 0.4]));
    InternalAiVocabularyTerm::create(vocabRow(['normalized_term' => 'high', 'term' => 'high', 'confidence' => 0.9]));

    expect(InternalAiVocabularyTerm::orderByDesc('confidence')->first()->normalized_term)->toBe('high')
        ->and(Product::query()->count())->toBe(0);
});
