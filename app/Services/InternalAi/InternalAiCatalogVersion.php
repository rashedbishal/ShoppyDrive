<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SubCategory;
use Illuminate\Support\Facades\Cache;

/**
 * A stamp that changes whenever the text the assistant learns from a product
 * could have changed (name, descriptions, specifications, category, brand,
 * attributes, variants, publication). Anything the Internal AI caches about the
 * catalogue is keyed by it, so an ordinary admin edit is picked up on the next
 * message with no restart and no deploy. Price and stock are never cached
 * under it: they are always read live.
 *
 * Writes that bypass model events (bulk query-builder updates) do not bump it;
 * the cached word list therefore also expires on its own after a few minutes.
 */
final class InternalAiCatalogVersion
{
    private const KEY = 'internal-ai:catalogue-version';

    /** Product columns whose change can alter what the assistant understands. */
    private const PRODUCT_FIELDS = [
        'name', 'slug', 'sku', 'description', 'short_description', 'specifications', 'category_id', 'sub_category_id', 'brand_id',
        'meta_keywords', 'is_active', 'published_at', 'variant_attribute_ids', 'deleted_at',
    ];

    public static function current(): string
    {
        return (string) Cache::rememberForever(self::KEY, fn (): string => self::fresh());
    }

    public static function bump(): void
    {
        Cache::forever(self::KEY, self::fresh());
    }

    /** Registers the model events that bump the stamp. Called once from the service provider. */
    public static function watch(): void
    {
        Product::saved(function (Product $product): void {
            if ($product->wasRecentlyCreated || $product->wasChanged(self::PRODUCT_FIELDS)) {
                self::bump();
            }
        });

        foreach ([Product::class, ProductVariant::class, Category::class, SubCategory::class, Brand::class, Attribute::class, AttributeValue::class] as $model) {
            $model::deleted(fn () => self::bump());
        }

        foreach ([ProductVariant::class, Category::class, SubCategory::class, Brand::class, Attribute::class, AttributeValue::class] as $model) {
            $model::saved(fn () => self::bump());
        }

        Product::restored(fn () => self::bump());
    }

    private static function fresh(): string
    {
        return (string) hrtime(true);
    }
}
