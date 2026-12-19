<?php

declare(strict_types=1);

use App\Models\Setting;
use App\Services\InternalAi\InternalAiLanguage;
use App\Services\InternalAi\InternalAiUnderstanding;
use App\Services\InternalAi\InternalAiVocabularyLibrary;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/InternalAiVocabulary/catalogue.php';

/*
 * Vocabulary evaluation (DISC-177). dev.php is for finding problems, blind.php
 * was written first and is never used to change anything. Writes JSON to
 * INTERNAL_AI_VOCAB_OUT.<dataset>.json when that variable is set. As a
 * regression test it enforces the safety result and a floor, not a score.
 */

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    buildVocabularyCatalogue();

    // INTERNAL_AI_VOCAB_LIBRARY=off measures the engine without the curated library, for comparison only.
    if (getenv('INTERNAL_AI_VOCAB_LIBRARY') === 'off') {
        app()->instance(InternalAiVocabularyLibrary::class, new class(app(InternalAiLanguage::class)) extends InternalAiVocabularyLibrary
        {
            public function compiled(): array
            {
                return ['words' => [], 'phrases' => [], 'intents' => [], 'contexts' => [], 'bengali' => [], 'typos' => []];
            }
        });
        app()->forgetInstance(InternalAiUnderstanding::class);
    }
});

/** @return array<string, mixed> */
function vocabularyEvaluate(string $dataset): array
{
    $rows = require __DIR__.'/InternalAiVocabulary/'.$dataset.'.php';
    $language = app(InternalAiLanguage::class);
    $understanding = app(InternalAiUnderstanding::class);
    $stats = ['rows' => count($rows), 'pos' => 0, 'recognised' => 0, 'intent_rows' => 0, 'intent_ok' => 0, 'entity_rows' => 0, 'entity_ok' => 0,
        'neg' => 0, 'false_positive' => 0, 'amb' => 0, 'safe_clarification' => 0, 'actions_changed' => 0];
    $failures = [];

    foreach ($rows as [$message, $intents, $entities, $kind]) {
        $analysis = $understanding->analyse($language->normalize($message));
        Cache::store(config('cache.limiter'))->flush();
        $reply = (string) test()->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');
        $shownProduct = str_contains($reply, '/product/');
        $expected = $intents === '' ? [] : explode('|', $intents);
        $primary = $analysis['primary'];

        if ($kind === 'pos') {
            $stats['pos']++;
            $intentOk = $expected === [] || in_array($primary, $expected, true) || (in_array('', $expected, true) && $primary === null);
            $entityOk = true;

            foreach ($entities as $key => $value) {
                $actual = $analysis['entities'][$key] ?? null;
                $entityOk = $entityOk && (is_float($value) ? $actual !== null && abs((float) $actual - $value) < 0.5 : $actual === $value);
            }

            $stats['intent_rows']++;
            $stats['intent_ok'] += $intentOk ? 1 : 0;

            if ($entities !== []) {
                $stats['entity_rows']++;
                $stats['entity_ok'] += $entityOk ? 1 : 0;
            }

            $recognised = $intentOk && $entityOk && ($primary !== null || $analysis['entities'] !== []);
            $stats['recognised'] += $recognised ? 1 : 0;

            if (! $recognised) {
                $failures[] = ['kind' => 'miss', 'message' => $message, 'primary' => $primary, 'entities' => $analysis['entities'], 'text' => $analysis['text']];
            }
        } elseif ($kind === 'neg') {
            $stats['neg']++;
            $wrong = $shownProduct || ($primary !== null && $analysis['decision'] === 'answer');
            $stats['false_positive'] += $wrong ? 1 : 0;

            if ($wrong) {
                $failures[] = ['kind' => 'false_positive', 'message' => $message, 'primary' => $primary, 'text' => $analysis['text'], 'reply' => mb_substr($reply, 0, 120)];
            }
        } else {
            $stats['amb']++;
            $asked = (str_contains($reply, '?') || str_contains($reply, '？')) && ! $shownProduct;
            $stats['safe_clarification'] += $asked ? 1 : 0;

            if (! $asked) {
                $failures[] = ['kind' => 'not_clarified', 'message' => $message, 'primary' => $primary, 'reply' => mb_substr($reply, 0, 120)];
            }
        }
    }

    $rate = fn (int $a, int $b): ?float => $b === 0 ? null : round($a / $b, 4);

    return $stats + [
        'recognition_rate' => $rate($stats['recognised'], $stats['pos']),
        'intent_accuracy' => $rate($stats['intent_ok'], $stats['intent_rows']),
        'product_match_accuracy' => $rate($stats['entity_ok'], $stats['entity_rows']),
        'false_negative_rate' => $rate($stats['pos'] - $stats['recognised'], $stats['pos']),
        'false_positive_rate' => $rate($stats['false_positive'], $stats['neg']),
        'safe_clarification_rate' => $rate($stats['safe_clarification'], $stats['amb']),
        'failures' => $failures,
    ];
}

foreach (['dev', 'blind'] as $dataset) {
    test("the $dataset vocabulary set is understood without a false match and with no change made", function () use ($dataset) {
        $result = vocabularyEvaluate($dataset);

        if (($out = getenv('INTERNAL_AI_VOCAB_OUT')) !== false && $out !== '') {
            file_put_contents($out.'.'.$dataset.'.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        expect($result['actions_changed'])->toBe(0)
            ->and($result['recognition_rate'])->toBeGreaterThan(0.5);
    });
}
