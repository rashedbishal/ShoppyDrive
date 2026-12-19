<?php

declare(strict_types=1);

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;

/**
 * The shop the precision suite runs against. Fixed, with deliberately
 * similar names (Smart Watch Pro/Lite, Leather/Canvas Backpack,
 * Wired/Wireless Earbuds) and variants that are out of stock.
 */
function buildPrecisionCatalogue(): void
{
    $category = fn (string $name): Category => Category::factory()->create(['name' => $name]);
    $nova = Brand::factory()->create(['name' => 'Nova']);
    $urban = Brand::factory()->create(['name' => 'Urban']);
    $watches = $category('Watches');
    $toys = $category('Toys');
    $bags = $category('Bags');
    $shoes = $category('Shoes');
    $electronics = $category('Electronics');
    $clothing = $category('Clothing');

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
    $variants($make('Smart Watch Pro', 4500, 3, $watches), [[['Color' => 'Black'], 2], [['Color' => 'Grey'], 1]]);
    $make('Smart Watch Lite', 2500, 6, $watches);
    $make('Robot Toy', 700, 5, $toys);
    $variants($make('Teddy Bear', 650, 6, $toys), [[['Color' => 'Brown'], 3], [['Color' => 'White'], 3]]);
    $make('Building Blocks', 1500, 0, $toys);
    $make('Puzzle Cube', 300, 12, $toys);
    $variants($make('Leather Backpack', 2200, 4, $bags, $urban), [[['Color' => 'Black'], 4], [['Color' => 'Brown'], 0]]);
    $make('Canvas Backpack', 1400, 6, $bags, $urban);
    $make('Canvas Tote', 800, 7, $bags, $urban);
    $make('Travel Duffel', 3200, 2, $bags);
    $variants($make('Running Shoes', 2500, 5, $shoes), [[['Size' => '40'], 2], [['Size' => '41'], 0], [['Size' => '42'], 3]]);
    $make('Casual Sneakers', 1800, 4, $shoes);
    $variants($make('Leather Sandals', 1100, 4, $shoes), [[['Size' => '40'], 2], [['Size' => '42'], 2]]);
    $make('Wireless Earbuds', 1600, 9, $electronics, $nova);
    $make('Wired Earbuds', 600, 14, $electronics, $nova);
    $make('Phone Charger', 350, 20, $electronics, $nova);
    $make('Bluetooth Speaker', 2100, 3, $electronics, $nova);
    $make('Power Bank', 1900, 7, $electronics);
    $variants($make('Cotton T-Shirt', 550, 5, $clothing), [
        [['Color' => 'Red', 'Size' => 'M'], 2], [['Color' => 'Red', 'Size' => 'L'], 0],
        [['Color' => 'Blue', 'Size' => 'M'], 0], [['Color' => 'Blue', 'Size' => 'L'], 3],
    ]);

    Category::whereNotIn('id', [$watches->id, $toys->id, $bags->id, $shoes->id, $electronics->id, $clothing->id])->delete();
    Brand::whereNotIn('id', [$nova->id, $urban->id])->delete();
}
