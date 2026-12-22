<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $binary = in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);

        Schema::create('internal_ai_vocabulary_terms', function (Blueprint $table) use ($binary) {
            $table->id();
            $table->string('term', 60);
            // Binary collation on the unique-key columns: they are already normalised, and a case/accent-insensitive
            // collation would call "café" and "cafe" the same row. SQLite (tests) has no such collation name.
            $table->string('normalized_term', 60)->collation($binary ? 'utf8mb4_bin' : null);
            $table->string('canonical', 100);
            $table->string('canonical_key', 100)->collation($binary ? 'utf8mb4_bin' : null);
            $table->string('language', 2);
            $table->string('vocabulary_type', 30);
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sub_category_id')->nullable()->constrained('sub_categories')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->json('alternatives')->nullable();
            $table->json('context_words')->nullable();
            $table->string('source', 30);
            $table->string('source_ref', 255)->nullable();
            $table->string('license', 60)->nullable();
            $table->decimal('confidence', 3, 2)->default(0);
            $table->string('status', 12)->default('pending');
            $table->string('status_reason', 190)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamps();

            $table->unique(['normalized_term', 'canonical_key', 'language'], 'ai_vocab_term_unique');
            $table->index(['status', 'language']);
            $table->index('category_id');
            $table->index('product_id');
        });

        Schema::create('internal_ai_enrichment_runs', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            $table->string('status', 12)->default('running');
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->unsignedSmallInteger('terms_found')->default(0);
            $table->unsignedSmallInteger('terms_activated')->default(0);
            $table->unsignedSmallInteger('terms_pending')->default(0);
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['subject_type', 'subject_id', 'status'], 'ai_enrich_subject_idx');
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('internal_ai_enrichment_runs');
        Schema::dropIfExists('internal_ai_vocabulary_terms');
    }
};
