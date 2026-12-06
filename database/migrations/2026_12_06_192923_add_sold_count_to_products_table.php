<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * DISC-167: the "N sold" number on the product page. Every new order adds its
 * quantity (InventoryService::decrementForOrderItem()) and the admin may set
 * it on the product form. Existing products start with the total quantity of
 * their past order lines (owner decision 2026-12-07): cancelled orders and
 * bundle lines count, orders in the Trash don't.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedInteger('sold_count')->default(0)->after('stock_quantity');
        });

        DB::table('products')->update([
            'sold_count' => DB::raw('(
                SELECT COALESCE(SUM(order_items.quantity), 0)
                FROM order_items
                INNER JOIN orders ON orders.id = order_items.order_id
                WHERE order_items.product_id = products.id
                  AND orders.deleted_at IS NULL
                  AND order_items.quantity > 0
            )'),
        ]);
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('sold_count');
        });
    }
};
