<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * DISC-107: an optional still image for a product video, shown in the
     * gallery instead of loading the video itself. Nullable and additive;
     * existing media are unchanged and keep working without one.
     */
    public function up(): void
    {
        Schema::table('product_media', function (Blueprint $table) {
            $table->string('poster')->nullable()->after('path');
        });
    }

    public function down(): void
    {
        Schema::table('product_media', function (Blueprint $table) {
            $table->dropColumn('poster');
        });
    }
};
