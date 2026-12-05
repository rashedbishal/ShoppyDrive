<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * DISC-157: per-video sound. `is_muted` defaults to true, so every video
     * saved before this keeps playing exactly as it did (muted autoplay);
     * `has_audio` is whether the server found an audio track in the file
     * (null: not checked — older videos and formats it can't read). Additive;
     * images ignore both.
     */
    public function up(): void
    {
        Schema::table('product_media', function (Blueprint $table) {
            $table->boolean('is_muted')->default(true)->after('poster');
            $table->boolean('has_audio')->nullable()->after('is_muted');
        });
    }

    public function down(): void
    {
        Schema::table('product_media', function (Blueprint $table) {
            $table->dropColumn(['is_muted', 'has_audio']);
        });
    }
};
