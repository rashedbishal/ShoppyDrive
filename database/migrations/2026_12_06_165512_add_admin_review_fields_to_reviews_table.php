<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DISC-166: reviews an admin writes on a customer's behalf. Such a review has
 * no customer account (user_id null) and carries the name the admin typed
 * instead; created_by_admin_id records which admin wrote it. Customer reviews
 * are unchanged: they keep their user_id, and the user foreign key keeps its
 * cascade.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropForeign(['user_id']);
            $table->unsignedBigInteger('user_id')->nullable()->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();

            $table->string('reviewer_name', 60)->nullable()->after('user_id');
            $table->foreignId('created_by_admin_id')->nullable()->after('reviewer_name')
                ->constrained('admins')->nullOnDelete();
        });
    }

    /**
     * Refuses to roll back while admin-written reviews exist, since user_id
     * can't become required again without deleting them.
     */
    public function down(): void
    {
        if (DB::table('reviews')->whereNull('user_id')->exists()) {
            throw new RuntimeException('Admin-written reviews exist (reviews.user_id is null); delete them before rolling back this migration.');
        }

        Schema::table('reviews', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by_admin_id');
            $table->dropColumn('reviewer_name');

            $table->dropForeign(['user_id']);
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
    }
};
