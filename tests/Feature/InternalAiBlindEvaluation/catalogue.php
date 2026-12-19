<?php

declare(strict_types=1);

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;

/**
 * The shop the blind evaluation runs against. Fixed, so the expected answers
 * in dataset.php can be written from these facts alone.
 */
function buildEvaluationCatalogue(): void
{
    $category = fn (string $name): Category => Category::factory()->create(['name' => $name]);
    $nova = Brand::factory()->create(['name' => 'Nova']);
    $urban = Brand::factory()->create(['name' => 'Urban']);
    $watches = $category('Watches');
    $toys = $category('Toys');
    $bags = $category('Bags');
    $shoes = $category('Shoes');
    $electronics = $category('Electronics');

    $make = fn (string $name, int $price, int $stock, Category $category, ?Brand $brand = null): Product => Product::factory()->create([
        'name' => $name, 'price' => $price, 'stock_quantity' => $stock, 'category_id' => $category->id, 'brand_id' => $brand?->id, 'meta_keywords' => null,
    ]);
    $variants = function (Product $product, array $rows) {
        foreach ($rows as [$attributes, $stock]) {
            ProductVariant::factory()->create(['product_id' => $product->id, 'price' => $product->price, 'stock_quantity' => $stock, 'attributes' => $attributes]);
        }
    };

    $sport = $make('Black Sport Watch', 1200, 5, $watches);
    $variants($sport, [[['Color' => 'Black'], 3], [['Color' => 'Silver'], 2]]);
    $make('Silver Classic Watch', 900, 5, $watches);
    $make('Royal Gold Watch', 3000, 5, $watches);
    $make('Kids Digital Watch', 450, 8, $watches);
    $make('Robot Toy', 700, 5, $toys);
    $bear = $make('Teddy Bear', 650, 6, $toys);
    $variants($bear, [[['Color' => 'Brown'], 3], [['Color' => 'White'], 3]]);
    $make('Building Blocks', 1500, 0, $toys);
    $backpack = $make('Leather Backpack', 2200, 4, $bags, $urban);
    $variants($backpack, [[['Color' => 'Black'], 4], [['Color' => 'Brown'], 0]]);
    $make('Canvas Tote', 800, 7, $bags, $urban);
    $running = $make('Running Shoes', 2500, 5, $shoes);
    $variants($running, [[['Size' => '40'], 2], [['Size' => '41'], 0], [['Size' => '42'], 3]]);
    $make('Casual Sneakers', 1800, 4, $shoes);
    $make('Wireless Earbuds', 1600, 9, $electronics, $nova);
    $make('Phone Charger', 350, 20, $electronics, $nova);
    $make('Bluetooth Speaker', 2100, 3, $electronics, $nova);

    // Factories create stray categories and brands of their own; the shop is only what is listed here.
    Category::whereNotIn('id', [$watches->id, $toys->id, $bags->id, $shoes->id, $electronics->id])->delete();
    Brand::whereNotIn('id', [$nova->id, $urban->id])->delete();
}
