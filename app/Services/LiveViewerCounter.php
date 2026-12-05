<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Lottery;

/**
 * DISC-161: the real number of browsers with a product page open. Each open
 * page checks in every PING_SECONDS; a browser counts until WINDOW_SECONDS
 * after its last check-in. One row per product and browser, so several tabs
 * of one browser count once.
 */
class LiveViewerCounter
{
    /** How often an open product page checks in (mirrored in live-viewers-badge.tsx). */
    public const PING_SECONDS = 30;

    /** How long a browser keeps counting after its last check-in. */
    public const WINDOW_SECONDS = 75;

    /**
     * Records this browser on the product's page and returns how many
     * browsers are on it now, this one included.
     */
    public function checkIn(Product $product, string $visitorId): int
    {
        $now = now();
        $cutoff = $now->copy()->subSeconds(self::WINDOW_SECONDS);

        DB::table('product_viewers')->upsert(
            [['product_id' => $product->id, 'visitor_hash' => hash('sha256', $visitorId), 'last_seen_at' => $now]],
            ['product_id', 'visitor_hash'],
            ['last_seen_at'],
        );

        // Rows that stopped counting: this product's on every check-in, every
        // product's now and then, so the table stays small without a
        // scheduled task.
        DB::table('product_viewers')->where('product_id', $product->id)->where('last_seen_at', '<', $cutoff)->delete();
        Lottery::odds(1, 50)->winner(fn () => DB::table('product_viewers')->where('last_seen_at', '<', $cutoff)->delete())->choose();

        return DB::table('product_viewers')->where('product_id', $product->id)->where('last_seen_at', '>=', $cutoff)->count();
    }
}
