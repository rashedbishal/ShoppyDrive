<?php

declare(strict_types=1);

use App\Models\Category;
use App\Models\Product;

require_once __DIR__.'/../InternalAiPrecision/catalogue.php';

/**
 * The precision catalogue plus the two kinds of product the vocabulary
 * work needs that it lacks: night lights (so "light" can be a product) and
 * home decoration. Fixed names, so expected answers can name them.
 */
function buildVocabularyCatalogue(): void
{
    buildPrecisionCatalogue();

    $lights = Category::factory()->create(['name' => 'Night Lights']);
    $decor = Category::factory()->create(['name' => 'Home Decor']);
    $make = fn (string $name, int $price, int $stock, Category $category): Product => Product::factory()->create([
        'name' => $name, 'price' => $price, 'stock_quantity' => $stock, 'category_id' => $category->id, 'brand_id' => null, 'meta_keywords' => null,
    ]);

    $make('RGB Night Light', 350, 10, $lights);
    $make('Moon Lamp', 1200, 4, $lights);
    $make('Wall Clock', 950, 6, $decor);
    $make('Photo Frame', 400, 9, $decor);
    $make('Artificial Plant', 650, 0, $decor);
}
