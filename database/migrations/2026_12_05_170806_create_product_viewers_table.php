<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * DISC-161: who has a product page open right now, for the "N people
     * watching" badge. One row per product and browser (a SHA-256 of the
     * browser's random id: nothing personal), refreshed by the page every 30
     * seconds; rows older than LiveViewerCounter::WINDOW_SECONDS stop
     * counting and are pruned by the check-ins themselves.
     */
    public function up(): void
    {
        Schema::create('product_viewers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->char('visitor_hash', 64);
            $table->timestamp('last_seen_at');

            $table->unique(['product_id', 'visitor_hash']);
            $table->index(['product_id', 'last_seen_at']);
            $table->index('last_seen_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_viewers');
    }
};
