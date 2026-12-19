<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\SubCategory;

/** DISC-179: products unknown to every vocabulary file. */
function stressProduct(string $name, string $category, ?string $brand, array $attributes = [], ?string $sub = null): Product
{
    $cat = Category::query()->where('name', $category)->first() ?? Category::factory()->create(['name' => $category]);
    $subId = null;
    if ($sub) {
        $subId = (SubCategory::query()->where('name', $sub)->first() ?? SubCategory::factory()->create(['name' => $sub, 'category_id' => $cat->id]))->id;
    }
    $brandId = $brand ? (Brand::query()->where('name', $brand)->first() ?? Brand::factory()->create(['name' => $brand]))->id : null;

    return Product::factory()->create($attributes + [
        'name' => $name, 'category_id' => $cat->id, 'sub_category_id' => $subId, 'brand_id' => $brandId,
        'price' => 800, 'stock_quantity' => 6, 'meta_keywords' => null,
        'short_description' => null, 'description' => null, 'specifications' => null,
    ]);
}

function stressCatalogue(): array
{
    $p = [];
    $p['stool'] = stressProduct('Trekmate Folding Camp Stool', 'Outdoor Living', 'Nomadix', [
        'description' => '<p>Foldable stool with a lightweight aluminium frame. Collapses flat for storage and carrying.</p>',
        'specifications' => [['key' => 'Load capacity', 'value' => '120 kg'], ['key' => 'Folded size', 'value' => '30 x 8 cm']],
    ], 'Seating');
    $p['riser'] = stressProduct('Ergolift Laptop Riser', 'Office Accessories', 'Deskly', [
        'description' => '<p>Height adjustable stand with six angle positions for comfortable typing.</p>',
        'specifications' => [['key' => 'Adjustment range', 'value' => '6 levels']],
    ], 'Desk Stands');
    $p['mitt'] = stressProduct('Kiln Mitt Pro', 'Kitchen Helpers', 'Hearthware', [
        'description' => '<p>Silicone oven mitt that resists heat up to 250 degrees. Non-slip grip.</p>',
        'specifications' => [['key' => 'Heat resistance', 'value' => '250 C'], ['key' => 'Material', 'value' => 'Silicone']],
    ]);
    $p['umbrella'] = stressProduct('Sunshield Patio Umbrella', 'Outdoor Living', 'Nomadix', [
        'description' => '<p>UV-protective canopy, suitable for outdoor use in the garden, balcony or beach.</p>',
    ]);
    $p['lamp'] = stressProduct('Lumina Study Lamp', 'Home Lighting', 'Brightly', ['description' => '<p>Eye-care desk lamp.</p>']);
    $p['lampmini'] = stressProduct('Lumina Study Lamp Mini', 'Home Lighting', 'Brightly', ['description' => '<p>Compact eye-care desk lamp.</p>', 'price' => 600]);
    foreach ([['Colour' => 'White', 'Light tone' => 'Warm'], ['Colour' => 'Black', 'Light tone' => 'Cool']] as $v) {
        ProductVariant::factory()->create(['product_id' => $p['lamp']->id, 'price' => 800, 'stock_quantity' => 3, 'attributes' => $v]);
    }
    $p['board'] = stressProduct('Bamboo Chopping Slab', 'Kitchen Helpers', 'Hearthware', [
        'description' => '<p>Weighs about 500 g and is easy to lift.</p>',
        'specifications' => [['key' => 'Weight', 'value' => '1.2 kg']],
    ]);
    $p['hammock'] = stressProduct('Drift Hammock Duo', 'Outdoor Living', 'Nomadix', [
        'description' => '<p>Quick-dry parachute fabric hammock for two. Packs small. Rated for outdoor use.</p>',
        'specifications' => [['key' => 'Fabric', 'value' => 'Nylon ripstop'], ['key' => 'Packed size', 'value' => '15 cm']],
    ]);

    return $p;
}
