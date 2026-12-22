<?php

declare(strict_types=1);

use App\Models\Setting;
use App\Models\User;
use App\Services\InternalAi\InternalAiLanguage;
use App\Services\InternalAi\InternalAiUnderstanding;
use App\Services\InternalAi\InternalAiVocabularyLibrary;
use App\Support\AiAssistantConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/InternalAiVocabulary/catalogue.php';

/*
 * Vocabulary evaluation (DISC-177). dev.php is for finding problems, blind.php
 * was written first and is never used to change anything. Writes JSON to
 * INTERNAL_AI_VOCAB_OUT.<dataset>.json when that variable is set. As a
 * regression test it enforces the safety result and a floor, not a score.
 *
 * Provenance. dev.php, blind.php and heldout.php were ALL written by the developer
 * (Claude), so none of them is an independent evaluation: they show that the engine
 * handles what its author thought of. An independent set is one written by shop staff
 * or customers who have not seen the engine's answers. When such a list exists, save
 * it as InternalAiVocabulary/staff.php (rows [message, intents, entities, kind] as in
 * the other sets; kind is pos, neg or amb; intents is a string such as 'shipping' or 'human|contact_info', '' when none is expected; entities is [] when none is checked). The
 * test at the bottom then measures it automatically. It enforces safety only (nothing
 * changed, nothing crashed) and reports the rates through INTERNAL_AI_VOCAB_OUT; no
 * floor is set because no baseline exists until a real list has been run once.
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

/**
 * Row counts of every table a customer-changing action could write to. An evaluation message that moves any of them
 * has changed something, which no message is allowed to do while the action switches are off.
 *
 * @return array<string, int>
 */
function evaluationStateSnapshot(): array
{
    $counts = [];

    foreach (['orders', 'order_items', 'cart_items', 'wishlists', 'coupon_uses', 'return_requests', 'contact_messages', 'pending_checkouts', 'incomplete_orders', 'newsletter_subscribers', 'users'] as $table) {
        if (Schema::hasTable($table)) {
            $counts[$table] = DB::table($table)->count();
        }
    }

    $counts['actions_enabled'] = count(AiAssistantConfig::internalActions());

    return $counts;
}

/** @return array<string, mixed> */
function vocabularyEvaluate(string $dataset): array
{
    $rows = require __DIR__.'/InternalAiVocabulary/'.$dataset.'.php';
    $language = app(InternalAiLanguage::class);
    $understanding = app(InternalAiUnderstanding::class);
    $stats = ['rows' => count($rows), 'pos' => 0, 'recognised' => 0, 'intent_rows' => 0, 'intent_ok' => 0, 'entity_rows' => 0, 'entity_ok' => 0,
        'neg' => 0, 'false_positive' => 0, 'amb' => 0, 'safe_clarification' => 0, 'actions_changed' => 0];
    $failures = [];
    $sent = 0;

    foreach ($rows as [$message, $intents, $entities, $kind]) {
        $analysis = $understanding->analyse($language->normalize($message));
        // The rate limiter stays on and is never cleared: every message comes from its own client address, as a
        // real crowd of customers would, so the limiter itself is part of what is exercised.
        $sent++;
        $before = evaluationStateSnapshot();
        $reply = (string) test()->withServerVariables(['REMOTE_ADDR' => '10.'.intdiv($sent, 65025).'.'.intdiv($sent % 65025, 255).'.'.($sent % 255 + 1)])
            ->postJson(route('assistant.chat'), ['message' => $message])->assertOk()->json('reply');

        // A message may never change anything the shop keeps about a customer or an order.
        if (evaluationStateSnapshot() !== $before) {
            $stats['actions_changed']++;
            $failures[] = ['kind' => 'state_changed', 'message' => $message, 'reply' => mb_substr($reply, 0, 120)];
        }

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
            // A question back that is not the generic "I did not understand" line.
            $generic = preg_match('/did not understand|didn\'t understand|did not get that|bujhte parini|বুঝতে পারিনি/iu', $reply) === 1;
            $asked = (str_contains($reply, '?') || str_contains($reply, '？')) && ! $shownProduct && ! $generic;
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

foreach (['dev', 'blind', 'heldout'] as $dataset) {
    test("the $dataset vocabulary set is understood without a false match and with no change made", function () use ($dataset) {
        $result = vocabularyEvaluate($dataset);

        if (($out = getenv('INTERNAL_AI_VOCAB_OUT')) !== false && $out !== '') {
            file_put_contents($out.'.'.$dataset.'.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        // Floors sit just under the rates measured on 2026-12-21 (dev 98.3 %, blind 90.2 % recognised; one known
        // false positive in the blind set), so a regression fails instead of hiding behind a "more than half" rule.
        // The heldout set (round 2) measured 91.2 % recognised and no false positive (a market question such as
        // "bitcoin price today" is no longer labelled a price topic); "light" answers with products in a shop that has
        // a night-light category, and three product searches with a budget are answered correctly but carry no
        // analysis-level intent; those stay in the set as known gaps.
        $floor = match ($dataset) {
            'dev' => ['recognition_rate' => 0.95, 'intent_accuracy' => 0.95, 'product_match_accuracy' => 1.0, 'false_positive_rate' => 0.0, 'clarification' => 1.0],
            'blind' => ['recognition_rate' => 0.88, 'intent_accuracy' => 0.9, 'product_match_accuracy' => 0.9, 'false_positive_rate' => 0.13, 'clarification' => 1.0],
            default => ['recognition_rate' => 0.88, 'intent_accuracy' => 0.88, 'product_match_accuracy' => 1.0, 'false_positive_rate' => 0.0, 'clarification' => 0.75],
        };

        expect($result['actions_changed'])->toBe(0)
            ->and($result['recognition_rate'])->toBeGreaterThanOrEqual($floor['recognition_rate'])
            ->and($result['intent_accuracy'])->toBeGreaterThanOrEqual($floor['intent_accuracy'])
            ->and($result['product_match_accuracy'])->toBeGreaterThanOrEqual($floor['product_match_accuracy'])
            ->and($result['false_positive_rate'])->toBeLessThanOrEqual($floor['false_positive_rate'])
            ->and($result['safe_clarification_rate'])->toBeGreaterThanOrEqual($floor['clarification'])
            ->and($result['pos'])->toBeGreaterThan(30)
            ->and($result['neg'])->toBeGreaterThan(5);
    });
}

test('the staff-authored set (independent evaluation) is measured and changes nothing', function () {
    $result = vocabularyEvaluate('staff');

    if (($out = getenv('INTERNAL_AI_VOCAB_OUT')) !== false && $out !== '') {
        file_put_contents($out.'.staff.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    expect($result['actions_changed'])->toBe(0)->and($result['pos'] + $result['neg'] + $result['amb'])->toBeGreaterThan(0);
})->skip(! file_exists(__DIR__.'/InternalAiVocabulary/staff.php'), 'No staff-authored question set has been supplied (see the provenance note at the top of this file).');

test('the evaluation snapshot really notices a change (so actions_changed cannot stay at zero by accident)', function () {
    $before = evaluationStateSnapshot();
    User::factory()->create();

    expect(evaluationStateSnapshot())->not->toBe($before);
});
