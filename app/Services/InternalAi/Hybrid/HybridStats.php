<?php

declare(strict_types=1);

namespace App\Services\InternalAi\Hybrid;

use Illuminate\Support\Facades\DB;

/** The day's counters (messages, Groq calls, tokens, learning) that the budget and the effectiveness report read. */
final class HybridStats
{
    private const COLUMNS = ['messages', 'local_answers', 'fallback_calls', 'fallback_success', 'fallback_failed', 'cache_hits', 'budget_blocked', 'tokens_in', 'tokens_out', 'learned_created', 'learned_reused', 'learned_promoted', 'learned_rejected'];

    public function add(string $column, int $by = 1): void
    {
        if (! in_array($column, self::COLUMNS, true) || $by === 0) {
            return;
        }

        try {
            $day = now()->toDateString();
            DB::table('internal_ai_hybrid_daily')->insertOrIgnore(['day' => $day, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('internal_ai_hybrid_daily')->where('day', $day)->increment($column, $by, ['updated_at' => now()]);
        } catch (\Throwable $e) {
            // Counting is never worth failing a customer's message.
            report($e);
        }
    }

    /** @return array<string, int> */
    public function today(): array
    {
        return $this->between(now()->toDateString(), now()->toDateString());
    }

    /** @return array<string, int> the sum of every counter from $from to $to (dates) */
    public function between(string $from, string $to): array
    {
        try {
            $row = (array) DB::table('internal_ai_hybrid_daily')->whereBetween('day', [$from, $to])
                ->selectRaw(implode(',', array_map(fn (string $c): string => "COALESCE(SUM($c),0) as $c", self::COLUMNS)))->first();
        } catch (\Throwable) {
            $row = [];
        }

        return array_map(fn (string $c): int => (int) ($row[$c] ?? 0), array_combine(self::COLUMNS, self::COLUMNS));
    }

    /** @return list<array<string, mixed>> the last $days days, newest first */
    public function recent(int $days = 14): array
    {
        try {
            return DB::table('internal_ai_hybrid_daily')->where('day', '>=', now()->subDays($days)->toDateString())->orderByDesc('day')->get()
                ->map(fn ($r): array => (array) $r)->all();
        } catch (\Throwable) {
            return [];
        }
    }
}
