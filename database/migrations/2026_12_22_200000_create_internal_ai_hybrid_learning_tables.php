<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Learned patterns are rows of the existing vocabulary table: only what a pattern needs on top is added there.
        Schema::table('internal_ai_vocabulary_terms', function (Blueprint $table) {
            $table->json('pattern_tokens')->nullable()->after('context_words');
            $table->timestamp('expires_at')->nullable()->after('last_verified_at');
        });

        // What a Groq-assisted message taught: anonymised phrase, validated meaning, evidence so far.
        Schema::create('internal_ai_learning_observations', function (Blueprint $table) {
            $table->id();
            $table->char('phrase_hash', 40);
            $table->string('phrase', 160);
            $table->char('language', 2);
            $table->string('intent', 30);
            $table->string('category', 100)->nullable();
            $table->string('attribute', 60)->nullable();
            $table->string('interpretation', 190)->nullable();
            $table->json('context_terms')->nullable();
            $table->json('seen_days')->nullable();
            $table->decimal('confidence', 3, 2)->default(0);
            $table->unsignedInteger('occurrences')->default(1);
            $table->unsignedInteger('groq_calls')->default(1);
            $table->unsignedInteger('tokens_in')->default(0);
            $table->unsignedInteger('tokens_out')->default(0);
            $table->string('status', 12)->default('provisional');
            $table->string('status_reason', 190)->nullable();
            $table->foreignId('term_id')->nullable()->constrained('internal_ai_vocabulary_terms')->nullOnDelete();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            // One row per phrase and meaning; two meanings for one phrase are two rows (a conflict to resolve, never merged).
            $table->unique(['phrase_hash', 'intent', 'category', 'attribute'], 'ai_learn_obs_unique');
            $table->index(['status', 'last_seen_at']);
        });

        // One row per day: the counters the budget and the effectiveness report read.
        Schema::create('internal_ai_hybrid_daily', function (Blueprint $table) {
            $table->id();
            $table->date('day')->unique();
            $table->unsignedInteger('messages')->default(0);
            $table->unsignedInteger('local_answers')->default(0);
            $table->unsignedInteger('fallback_calls')->default(0);
            $table->unsignedInteger('fallback_success')->default(0);
            $table->unsignedInteger('fallback_failed')->default(0);
            $table->unsignedInteger('cache_hits')->default(0);
            $table->unsignedInteger('budget_blocked')->default(0);
            $table->unsignedInteger('tokens_in')->default(0);
            $table->unsignedInteger('tokens_out')->default(0);
            $table->unsignedInteger('learned_created')->default(0);
            $table->unsignedInteger('learned_reused')->default(0);
            $table->unsignedInteger('learned_promoted')->default(0);
            $table->unsignedInteger('learned_rejected')->default(0);
            $table->json('report')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('internal_ai_hybrid_daily');
        Schema::dropIfExists('internal_ai_learning_observations');
        Schema::table('internal_ai_vocabulary_terms', function (Blueprint $table) {
            $table->dropColumn(['pattern_tokens', 'expires_at']);
        });
    }
};
