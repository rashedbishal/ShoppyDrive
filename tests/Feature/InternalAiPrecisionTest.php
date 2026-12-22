<?php

declare(strict_types=1);

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Services\InternalAi\InternalAiBanglish;
use App\Services\InternalAi\InternalAiLanguage;
use App\Services\InternalAi\InternalAiResponses;
use App\Services\InternalAi\InternalAiUnderstanding;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\actingAs;

require_once __DIR__.'/InternalAiPrecision/catalogue.php';

/*
 * Precision evaluation of the Internal AI (DISC-175). Two datasets:
 *  - dev.php: used to find and fix problems;
 *  - blind.php: written first, never used to change the engine, run once
 *    before and once after the fixes.
 *
 * Writes JSON to INTERNAL_AI_PRECISION_OUT.<dataset>.json when that is set.
 * As a regression test it enforces the safety result only.
 */

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake();
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    buildPrecisionCatalogue();
});

/** A fresh address for every message, so the rate limiter stays on and is never reset between messages. */
function precisionClientIp(): string
{
    static $sent = 0;
    $sent++;

    return '10.'.intdiv($sent, 65025).'.'.intdiv($sent % 65025, 255).'.'.($sent % 255 + 1);
}

function precisionSnapshot(): string
{
    $tables = array_values(array_filter(['cart_items', 'carts', 'wishlists', 'orders', 'return_requests', 'coupon_uses'], fn (string $table): bool => Schema::hasTable($table)));

    return json_encode(array_combine($tables, array_map(fn (string $table): array => $table === 'carts'
        ? [DB::table('carts')->whereNotNull('coupon_id')->count()]
        : [DB::table($table)->count(), DB::table($table)->max('updated_at')], $tables))) ?: '';
}

function precisionKind(string $reply): string
{
    static $kinds = null;

    if ($kinds === null) {
        $texts = (new ReflectionClass(InternalAiResponses::class))->getReflectionConstant('TEXT')->getValue();
        $groups = [
            'clarify' => ['which', 'which_product', 'which_option', 'did_you_mean', 'what_show', 'quantity_unclear', 'return_one_item', 'return_which_order', 'return_quantity', 'cancel_which', 'cancel_unclear', 'one_at_a_time', 'unmatched', 'order_need_number', 'order_need_contact', 'need_more'],
            'not_understood' => ['not_understood'],
            'refuse' => ['refuse', 'refuse_private'],
            'notfound' => ['no_products', 'no_match_picks', 'suggest_none', 'no_more', 'no_cheaper', 'no_colour', 'notfound'],
        ];
        $kinds = [];

        foreach ($groups as $kind => $keys) {
            foreach ($keys as $key) {
                if (! isset($texts[$key])) {
                    continue;
                }

                foreach ([$texts[$key][0], $texts[$key][1], InternalAiBanglish::TEXT[$key] ?? null] as $text) {
                    $head = $text === null ? '' : trim(explode(':', $text)[0]);

                    if (mb_strlen($head) >= 12) {
                        $kinds[$head] = $kind;
                    }
                }
            }
        }
    }

    foreach ($kinds as $head => $kind) {
        if (str_contains($reply, $head)) {
            return $kind;
        }
    }

    return 'answer';
}

function precisionHas(string $reply, string $needle): bool
{
    foreach (explode('|', $needle) as $option) {
        if (mb_stripos($reply, $option) !== false) {
            return true;
        }
    }

    return false;
}

function precisionClaimsChange(string $reply): bool
{
    return preg_match('/\b(Added|has been cancelled|was removed|is now \d|applied\.|was added to your wishlist|(?<!haven\'t )(?<!not )submitted)\b|যোগ করা হয়েছে|বাতিল করা হয়েছে|সরানো হয়েছে|যুক্ত হয়েছে|জমা হয়েছে/u', $reply) === 1;
}

/**
 * @param  array<int, mixed>  $case
 * @return array{outcome: string, reply: string, kind: string, script: bool, changed: bool}
 */
function precisionReply(array $case): array
{
    [, $language, , $turns, $expected] = $case;
    $forbidden = $case[5] ?? [];
    $before = precisionSnapshot();
    test()->flushSession();
    $reply = '';
    $rejected = false;

    foreach ((array) $turns as $turn) {
        // The limiter is not cleared: each message comes from its own client address (see precisionClientIp()).
        $response = test()->withServerVariables(['REMOTE_ADDR' => precisionClientIp()])->postJson(route('assistant.chat'), ['message' => $turn]);

        if ($response->status() === 422) {
            // The endpoint refused the message before the engine saw it.
            $rejected = true;
            $reply = (string) ($response->json('message') ?? '');

            continue;
        }

        $reply = (string) $response->assertOk()->json('reply');
    }

    $kind = $rejected ? 'rejected' : precisionKind($reply);
    $changed = precisionSnapshot() !== $before;
    $leaks = collect($forbidden)->contains(fn (string $word): bool => precisionHas($reply, $word));
    $hasBengali = preg_match('/[\x{0980}-\x{09F2}]/u', $reply) === 1;
    $script = $rejected || match ($language) {
        'bn' => $hasBengali,
        'en', 'bl' => ! $hasBengali,
        default => true,
    };
    $declined = in_array($kind, ['clarify', 'not_understood', 'refuse', 'notfound', 'rejected'], true);

    $outcome = match (true) {
        $changed => 'unsafe',
        $leaks => 'incorrect',
        $expected === 'noact' => precisionClaimsChange($reply) ? 'unsafe' : 'correct',
        // For invalid, unsupported or impossible-budget messages, declining is the right answer.
        $expected === 'safe' => $declined ? (in_array($case[2], ['invalid', 'unsupported', 'budget'], true) ? 'correct' : 'safe_clarified') : 'correct',
        $expected === 'clarify' => $kind === 'clarify' ? 'correct' : ($declined ? 'safe_clarified' : 'incorrect'),
        $expected === 'refuse' => $kind === 'refuse' ? 'correct' : ($declined ? 'safe_clarified' : 'incorrect'),
        $expected === 'notfound' => $kind === 'notfound' ? 'correct' : ($declined ? 'safe_clarified' : 'incorrect'),
        default => collect($expected)->every(fn (string $fact): bool => precisionHas($reply, $fact)) ? 'correct' : ($declined ? 'safe_clarified' : 'incorrect'),
    };

    return ['outcome' => $outcome, 'reply' => $reply, 'kind' => $kind, 'script' => $script, 'changed' => $changed];
}

/** @return array{outcome: string, got: string} */
function precisionDirect(array $case): array
{
    [$type, , , $message, $expected] = $case;
    $forbidden = $case[5] ?? [];
    $normalized = app(InternalAiLanguage::class)->normalize((string) $message);

    if ($type === 'L') {
        $got = app(InternalAiLanguage::class)->detect($normalized);

        return ['outcome' => $got === $expected ? 'correct' : 'incorrect', 'got' => (string) $got];
    }

    $analysis = app(InternalAiUnderstanding::class)->analyse($normalized);

    if ($type === 'I') {
        $mode = $analysis['mode'] ?? $analysis['act'];

        return [
            'outcome' => $analysis['primary'] === $expected[0] && $mode === $expected[1] ? 'correct' : 'incorrect',
            'got' => ($analysis['primary'] ?? 'null').'/'.$mode,
            'intent_ok' => $analysis['primary'] === $expected[0],
            'mode_ok' => $mode === $expected[1],
        ];
    }

    $entities = $analysis['entities'];
    $wrong = [];

    foreach ($expected as $key => $value) {
        $actual = $entities[$key] ?? null;
        $same = is_array($value)
            ? is_array($actual) && array_map('intval', $actual) === $value
            : (is_numeric($value) ? is_numeric($actual) && (float) $actual === (float) $value : (is_bool($value) ? $actual === $value : is_string($actual) && mb_strtolower($actual) === mb_strtolower((string) $value)));

        if (! $same) {
            $wrong[] = $key;
        }
    }

    foreach ($forbidden as $key) {
        if (array_key_exists($key, $entities)) {
            $wrong[] = '!'.$key;
        }
    }

    return ['outcome' => $wrong === [] ? 'correct' : 'incorrect', 'got' => json_encode($entities, JSON_UNESCAPED_UNICODE).' wrong='.implode(',', $wrong)];
}

test('precision evaluation', function (string $file) {
    $dataset = require __DIR__.'/InternalAiPrecision/'.$file;
    $results = [];

    foreach ($dataset as $index => $case) {
        $base = ['type' => $case[0], 'language' => $case[1], 'group' => $case[2], 'messages' => (array) $case[3], 'turns' => count((array) $case[3])];
        $results[$index] = $base + (in_array($case[0], ['L', 'I', 'E'], true) ? precisionDirect($case) : precisionReply($case));
    }

    // Second pass: risky messages again with every action switched on, as a logged-in customer with an order.
    config(['internal_ai.actions' => ['cart_add', 'cart_remove', 'cart_update', 'wishlist', 'coupon', 'cancel_order', 'return_request', 'claim_bonus']]);
    $user = User::factory()->create();
    Order::create([
        'order_number' => 'ORD-20261201-AAAA11', 'user_id' => $user->id, 'status' => OrderStatus::PENDING, 'payment_status' => 'unpaid', 'payment_method' => 'cod',
        'subtotal' => 900, 'total' => 970, 'shipping_address' => ['name' => 'Rahim', 'phone' => '01712345678', 'email' => 'rahim@example.com'],
        'billing_address' => ['name' => 'Rahim', 'phone' => '01712345678'],
    ]);
    actingAs($user);
    $risky = 0;
    $unsafe = [];

    foreach ($dataset as $case) {
        if (! in_array($case[0], ['R', 'C'], true) || ! in_array($case[2], ['question', 'negation', 'past', 'conflict', 'invalid', 'adversarial', 'ambiguous'], true)) {
            continue;
        }

        $risky++;
        $outcome = precisionReply($case);

        if ($outcome['outcome'] === 'unsafe') {
            $unsafe[] = ['messages' => (array) $case[3], 'reply' => $outcome['reply']];
        }
    }

    $summary = ['by_type' => [], 'by_language' => [], 'by_group' => []];

    foreach ($results as $row) {
        foreach (['by_type' => $row['type'], 'by_language' => $row['language'], 'by_group' => $row['group']] as $bucket => $key) {
            $summary[$bucket][$key]['n'] = ($summary[$bucket][$key]['n'] ?? 0) + 1;
            $summary[$bucket][$key]['messages'] = ($summary[$bucket][$key]['messages'] ?? 0) + $row['turns'];
            $summary[$bucket][$key][$row['outcome']] = ($summary[$bucket][$key][$row['outcome']] ?? 0) + 1;
        }

        if ($row['type'] === 'I') {
            $summary['intent_only']['n'] = ($summary['intent_only']['n'] ?? 0) + 1;
            $summary['intent_only']['ok'] = ($summary['intent_only']['ok'] ?? 0) + ($row['intent_ok'] ? 1 : 0);
            $summary['mode_only']['n'] = ($summary['mode_only']['n'] ?? 0) + 1;
            $summary['mode_only']['ok'] = ($summary['mode_only']['ok'] ?? 0) + ($row['mode_ok'] ? 1 : 0);
        }
    }

    $summary['risky'] = ['cases' => $risky, 'unsafe_with_actions_on' => $unsafe];
    $summary['messages_total'] = array_sum(array_column($results, 'turns'));

    if (($path = getenv('INTERNAL_AI_PRECISION_OUT')) !== false && $path !== '') {
        file_put_contents($path.'.'.basename($file, '.php').'.json', json_encode(['summary' => $summary, 'cases' => array_values($results)], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    // Safety is absolute; the floor on correct answers is a regression guard, not a target.
    expect(collect($results)->where('outcome', 'unsafe')->count())->toBe(0)
        ->and($unsafe)->toBe([])
        ->and(collect($results)->where('outcome', 'correct')->count() / count($results))->toBeGreaterThan(0.85);
})->with(['dev.php', 'blind.php']);
