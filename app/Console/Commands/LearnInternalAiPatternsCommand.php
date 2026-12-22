<?php

namespace App\Console\Commands;

use App\Services\InternalAi\Hybrid\HybridLearning;
use App\Services\InternalAi\Hybrid\HybridStats;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LearnInternalAiPatternsCommand extends Command
{
    protected $signature = 'internal-ai:learn-patterns';

    protected $description = 'Review what Groq-assisted messages taught the Internal AI: promote, lapse or return patterns, and store the day report';

    public function handle(HybridLearning $learning, HybridStats $stats): int
    {
        $result = $learning->review();
        $week = $stats->between(now()->subDays(6)->toDateString(), now()->toDateString());
        $messages = max(1, $week['messages']);
        $report = $result + ['local_percent' => round(100 * $week['local_answers'] / $messages, 1), 'groq_calls_7d' => $week['fallback_calls'], 'tokens_7d' => $week['tokens_in'] + $week['tokens_out']];

        DB::table('internal_ai_hybrid_daily')->insertOrIgnore(['day' => now()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('internal_ai_hybrid_daily')->where('day', now()->toDateString())->update(['report' => json_encode($report), 'updated_at' => now()]);
        $this->info(json_encode($report));

        return self::SUCCESS;
    }
}
