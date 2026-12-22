<?php

declare(strict_types=1);

namespace App\Services\InternalAi\Enrichment;

use App\Jobs\EnrichInternalAiVocabularyJob;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InternalAiVocabularyTerm;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SubCategory;
use App\Services\InternalAi\InternalAiVocabulary;
use Illuminate\Database\Eloquent\Model;

/**
 * Model events that queue an enrichment when a catalogue entity that carries wording is created or changed.
 * Nothing slow runs here: the event only puts a (de-duplicated, delayed) job on the queue after commit.
 */
final class EnrichmentTrigger
{
    private const PRODUCT_FIELDS = ['name', 'category_id', 'sub_category_id', 'brand_id', 'specifications', 'variant_attribute_ids'];

    public static function watch(): void
    {
        foreach ([Category::class, SubCategory::class, Brand::class, Attribute::class, AttributeValue::class] as $model) {
            $model::created(fn (Model $record) => self::queue($record));
            $model::updated(function (Model $record): void {
                $record->wasChanged('name') && self::queue($record);
            });
        }

        Product::created(fn (Product $product) => self::queue($product));
        Product::updated(function (Product $product): void {
            $product->wasChanged(self::PRODUCT_FIELDS) && self::queue($product);
        });

        // Checked first: with enrichment off, a variant save must not even load its product.
        ProductVariant::created(function (ProductVariant $variant): void {
            config('internal_ai_enrichment.enabled') && $variant->product && self::queue($variant->product);
        });
        ProductVariant::updated(function (ProductVariant $variant): void {
            config('internal_ai_enrichment.enabled') && $variant->wasChanged('attributes') && $variant->product && self::queue($variant->product);
        });

        // Whatever changes the approved wording must reach the very next customer message.
        InternalAiVocabularyTerm::saved(fn () => InternalAiVocabulary::flushEnriched());
        InternalAiVocabularyTerm::deleted(fn () => InternalAiVocabulary::flushEnriched());
    }

    public static function queue(Model $record): void
    {
        $type = VocabularyEnricher::typeOf($record);

        if ($type === null || ! config('internal_ai_enrichment.enabled')) {
            return;
        }

        EnrichInternalAiVocabularyJob::dispatch($type, (int) $record->getKey())->delay(now()->addSeconds(30))->afterCommit();
    }
}
