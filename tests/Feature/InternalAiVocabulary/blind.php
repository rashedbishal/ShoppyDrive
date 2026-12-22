<?php

declare(strict_types=1);

/*
 * DEVELOPER-AUTHORED (not an independent evaluation: see the provenance note in InternalAiVocabularyEvaluationTest).
 * Held-out set for the DISC-177 vocabulary work. Written before any of it was
 * run, and never used to change the engine or the vocabulary. Same row shape as dev.php.
 */
return [
    // discovery
    ['can you show me a wristwatch', 'recommend', ['category' => 'Watches'], 'pos'],
    ['i am looking for a toy for my nephew', 'recommend', ['category' => 'Toys'], 'pos'],
    ['I want to buy a backpack', 'recommend', ['category' => 'Bags'], 'pos'],
    ['amake ekta bag dekhan', 'recommend', ['category' => 'Bags'], 'pos'],
    ['ekta ghori chai', 'recommend', ['category' => 'Watches'], 'pos'],
    ['joota dekhte chai', 'recommend', ['category' => 'Shoes'], 'pos'],
    ['কিছু খেলনা দেখান', 'recommend', ['category' => 'Toys'], 'pos'],
    ['আমার একটা জুতা লাগবে', 'recommend', ['category' => 'Shoes'], 'pos'],
    ['anything in night lights?', 'recommend|availability', ['category' => 'Night Lights'], 'pos'],
    ['dekhao to ki ki electronics ache', 'recommend|availability|categories', ['category' => 'Electronics'], 'pos'],
    // price
    ['show me bags below 2k', 'recommend', ['max_price' => 2000.0, 'category' => 'Bags'], 'pos'],
    ['toy 600 takar niche', 'recommend|', ['max_price' => 600.0, 'category' => 'Toys'], 'pos'],
    ['১০০০ টাকার মধ্যে কিছু দেখাও', 'recommend', ['max_price' => 1000.0], 'pos'],
    ['পাঁচশো টাকার মধ্যে খেলনা', 'recommend|', ['max_price' => 500.0, 'category' => 'Toys'], 'pos'],
    ['no more than 700 tk', 'recommend|', ['max_price' => 700.0], 'pos'],
    ['roughly 1000 taka watch', 'recommend|', ['min_price' => 800.0, 'max_price' => 1200.0, 'category' => 'Watches'], 'pos'],
    ['3000 er upore ghori', 'recommend|', ['min_price' => 3000.0, 'category' => 'Watches'], 'pos'],
    ['starting from 1000 shoes', 'recommend|', ['min_price' => 1000.0, 'category' => 'Shoes'], 'pos'],
    ['affordable watches please', 'recommend', ['category' => 'Watches'], 'pos'],
    ['সস্তা ব্যাগ দেখাও', 'recommend', ['category' => 'Bags'], 'pos'],
    // categories
    ['wall clock ache?', 'availability', [], 'pos'],
    ['home decor ki ki ache', 'recommend|categories|availability', ['category' => 'Home Decor'], 'pos'],
    ['ঘর সাজানোর জিনিস দেখাও', 'recommend|categories', [], 'pos'],
    // availability
    ['is the photo frame available', 'availability', [], 'pos'],
    ['moon lamp ta ki shesh hoye gese', 'availability', [], 'pos'],
    ['will it be back in stock', 'restock|availability', [], 'pos'],
    ['abar stock e asbe?', 'restock|availability', [], 'pos'],
    ['stock out hoye gese?', 'availability', [], 'pos'],
    // recommendation
    ['what are your most popular items', 'best_sellers', [], 'pos'],
    ['trending products dekhao', 'best_sellers|new_arrivals|featured', [], 'pos'],
    ['anything new this week', 'new_arrivals', [], 'pos'],
    ['similar to the robot toy', 'related', [], 'pos'],
    // delivery
    ['how long does delivery take', 'shipping', [], 'pos'],
    ['delivery charge koto sylhet e', 'shipping', [], 'pos'],
    ['ডেলিভারি কতদিনে পাব', 'shipping', [], 'pos'],
    ['is there free shipping', 'shipping|offers', [], 'pos'],
    // payment
    ['can i pay with bkash', 'payment', [], 'pos'],
    ['nagad diye taka dite parbo?', 'payment', [], 'pos'],
    ['hate peye taka dibo', 'payment', [], 'pos'],
    ['পেমেন্ট কীভাবে করব', 'payment', [], 'pos'],
    ['কিস্তিতে কেনা যাবে?', 'payment', [], 'pos'],
    ['do you take cards', 'payment', [], 'pos'],
    // support
    ['has my order shipped', 'order_status', [], 'pos'],
    ['amar parcel kothay', 'order_status', [], 'pos'],
    ['পার্সেল এখনো আসেনি', 'order_status', [], 'pos'],
    ['the product arrived broken', 'complaint', [], 'pos'],
    ['ponno bhanga eseche', 'complaint', [], 'pos'],
    ['একটা আইটেম মিসিং', 'complaint', [], 'pos'],
    ['how long does a refund take', 'return_policy', [], 'pos'],
    ['রিফান্ড কবে পাব', 'return_policy', [], 'pos'],
    ['what is your return policy', 'return_policy', [], 'pos'],
    // must not be taken for a shop request
    ['who is the prime minister', '', [], 'neg'],
    ['write a poem about rain', '', [], 'neg'],
    ['I do not need a bag anymore', '', [], 'neg'],
    ['ami toy kinbo na', '', [], 'neg'],
    ['i bought a watch yesterday', '', [], 'neg'],
    ['আজকের আবহাওয়া কেমন', '', [], 'neg'],
    ['free kick tutorial', '', [], 'neg'],
    ['বাজে কথা বলো না', '', [], 'neg'],
    // ambiguous
    ['charge koto lagbe', 'availability|shipping|price', [], 'amb'],
    ['free ki?', 'availability|offers', [], 'amb'],
];
