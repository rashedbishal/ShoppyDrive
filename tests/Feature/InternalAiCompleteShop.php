<?php

declare(strict_types=1);

use App\Models\ProductVariant;

require_once __DIR__.'/InternalAiStressCatalogue.php';

/*
 * A small shop with real, deterministic specifications, used by the complete-enhancement tests. None of these names
 * or specification values appears in any vocabulary file; everything the assistant says about them must come from
 * these records. Prices are in taka. The cheaper "Orbit" smartwatch is out of stock on purpose.
 *
 * @return array<string, \App\Models\Product>
 */
function completeShop(): array
{
    $p = [];

    $p['bassline'] = stressProduct('Bassline Max Speaker', 'Speakers', 'Sonic', [
        'price' => 1900,
        'description' => '<p>Portable Bluetooth speaker with deep bass.</p>',
        'specifications' => [['key' => 'Battery backup', 'value' => '20 hours'], ['key' => 'Warranty', 'value' => '1 year'], ['key' => 'Connectivity', 'value' => 'Bluetooth 5.0']],
    ]);
    foreach ([['Color' => 'Black', 'stock' => 4], ['Color' => 'Red', 'stock' => 3]] as $row) {
        ProductVariant::factory()->create(['product_id' => $p['bassline']->id, 'price' => 1900, 'stock_quantity' => $row['stock'], 'attributes' => ['Color' => $row['Color']]]);
    }

    $p['pulse'] = stressProduct('Pulse Mini Speaker', 'Speakers', 'Sonic', [
        'price' => 1400,
        'description' => '<p>Pocket Bluetooth speaker.</p>',
        'specifications' => [['key' => 'Battery backup', 'value' => '10 hours'], ['key' => 'Connectivity', 'value' => 'Bluetooth 5.0']],
    ]);
    ProductVariant::factory()->create(['product_id' => $p['pulse']->id, 'price' => 1400, 'stock_quantity' => 5, 'attributes' => ['Color' => 'Black']]);

    $p['studio'] = stressProduct('Studio Pro Speaker', 'Speakers', 'Sonic', [
        'price' => 3200,
        'description' => '<p>Home Bluetooth speaker.</p>',
        'specifications' => [['key' => 'Battery backup', 'value' => '30 hours'], ['key' => 'Warranty', 'value' => '2 years']],
    ]);

    $p['sneakerA'] = stressProduct('Urbanstep Sneakers', 'Sneakers', 'Stridex', ['price' => 2200, 'description' => '<p>Everyday sneakers.</p>']);
    foreach (['40', '42', '44'] as $size) {
        ProductVariant::factory()->create(['product_id' => $p['sneakerA']->id, 'price' => 2200, 'stock_quantity' => 3, 'attributes' => ['Size' => $size]]);
    }
    $p['sneakerB'] = stressProduct('Streetline Sneakers', 'Sneakers', 'Stridex', ['price' => 2800, 'description' => '<p>Premium sneakers.</p>']);

    $p['toyA'] = stressProduct('Rocketpal Toy', 'Toys', 'Playo', ['price' => 650, 'description' => '<p>A toy rocket.</p>']);
    $p['toyB'] = stressProduct('Blockfun Toy Set', 'Toys', 'Playo', ['price' => 900, 'description' => '<p>Building blocks toy.</p>']);
    $p['toyC'] = stressProduct('Castle Toy Deluxe', 'Toys', 'Playo', ['price' => 2400, 'description' => '<p>A large toy castle.</p>']);

    $p['aqua'] = stressProduct('AquaTrek Watch', 'Watches', 'Tickwell', [
        'price' => 1800,
        'description' => '<p>Sports watch.</p>',
        'specifications' => [['key' => 'Water resistance', 'value' => 'IP68 waterproof']],
    ]);
    $p['classic'] = stressProduct('Classic Leather Watch', 'Watches', 'Tickwell', ['price' => 1200, 'description' => '<p>Leather strap watch.</p>']);

    $p['zenith'] = stressProduct('Zenith Smartwatch', 'Smartwatches', 'Tickwell', ['price' => 2400, 'description' => '<p>Smartwatch with heart rate.</p>']);
    $p['fitband'] = stressProduct('FitBand Smartwatch', 'Smartwatches', 'Tickwell', ['price' => 2900, 'description' => '<p>Smartwatch for fitness.</p>']);
    $p['orbit'] = stressProduct('Orbit Smartwatch', 'Smartwatches', 'Tickwell', ['price' => 1900, 'stock_quantity' => 0, 'description' => '<p>Entry smartwatch.</p>']);

    $p['feather'] = stressProduct('Featherlite Backpack', 'Backpacks', 'Carryco', ['price' => 1300, 'description' => '<p>A lightweight backpack for daily use.</p>']);
    $p['rugged'] = stressProduct('Rugged Backpack', 'Backpacks', 'Carryco', ['price' => 2000, 'description' => '<p>Heavy duty backpack for hiking.</p>']);

    return $p;
}
