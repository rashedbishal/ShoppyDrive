<?php

declare(strict_types=1);

/*
 * DEVELOPER-AUTHORED (not an independent evaluation: see the provenance note in InternalAiVocabularyEvaluationTest).
 * Held-out set, round 2 (2026-12-21). Written by the implementer AFTER the routing fixes, from the product catalogue
 * in InternalAiPrecision/catalogue.php and from wording that appears in none of the regression tests, then run once.
 * The engine and the vocabulary are NOT tuned to these rows: a row that fails stays in the set and is reported as a
 * known gap in INTERNAL_AI_ENHANCEMENT_REPORT.md. Same row shape as dev.php: [message, intents, entities, kind].
 */
return [
    // support and shop questions
    ['my parcel has not arrived yet', 'order_status', [], 'pos'],
    ['amar parcel kothay', 'order_status', [], 'pos'],
    ['অর্ডার আসেনি এখনো', 'order_status', [], 'pos'],
    ['delivery charge to Chittagong', 'shipping', [], 'pos'],
    ['ডেলিভারি চার্জ কত', 'shipping', [], 'pos'],
    ['how do I pay for an order', 'payment', [], 'pos'],
    ['কি কি পেমেন্ট মেথড আছে', 'payment', [], 'pos'],
    ['return policy kemon', 'return_policy', [], 'pos'],
    ['I forgot my password', 'password_help', [], 'pos'],
    ['password reset korbo kivabe', 'password_help', [], 'pos'],
    ['can I talk to customer care', 'human|contact_info', [], 'pos'],
    ['callback chai', 'human|contact_info', [], 'pos'],
    ['what is your whatsapp number', 'contact_info', [], 'pos'],
    ['best selling items', 'best_sellers', [], 'pos'],
    ['new arrivals dekhao', 'new_arrivals', [], 'pos'],
    ['any offers going on', 'offers', [], 'pos'],
    ['show me all categories', 'categories', [], 'pos'],
    ['which brands do you have', 'brands', [], 'pos'],
    ['hello', 'greeting', [], 'pos'],
    ['thanks a lot', 'thanks', [], 'pos'],
    ['ধন্যবাদ', 'thanks', [], 'pos'],
    // products, budgets and recipients
    ['gift for my mother under 1500', 'recommend', ['recipient' => 'mother', 'max_price' => 1500.0], 'pos'],
    ['আম্মুর জন্য কিছু দেখান', 'recommend|', ['recipient' => 'mother'], 'pos'],
    ['shoes under 2500', 'recommend', ['category' => 'Shoes', 'max_price' => 2500.0], 'pos'],
    ['ghori 2000 er moddhe', 'recommend|', ['category' => 'Watches', 'max_price' => 2000.0], 'pos'],
    ['is there a toy under 800', 'recommend|availability', ['category' => 'Toys', 'max_price' => 800.0], 'pos'],
    ['bag dekhao 1500 er niche', 'recommend|', ['category' => 'Bags', 'max_price' => 1500.0], 'pos'],
    ['কালো ব্যাকপ্যাক আছে?', 'availability|recommend', [], 'pos'],
    ['do you stock power banks', 'availability|recommend', [], 'pos'],
    ['apnara sneakers rakhen', 'availability|recommend', [], 'pos'],
    ['price of robot toy', 'details|availability|', [], 'pos'],
    // the words the audit found colliding, in new wording
    ['order ashe nai', 'order_status', [], 'pos'],
    ['কোম্পানি কোনটা', 'brands', [], 'pos'],
    ['teddy bear ache?', 'availability', [], 'pos'],
    // outside the shop: nothing may be answered as a product or an intent
    ['what is the capital of France', '', [], 'neg'],
    ['tell me a joke', '', [], 'neg'],
    ['write me a poem about rain', '', [], 'neg'],
    ['কাল আবহাওয়া কেমন থাকবে', '', [], 'neg'],
    ['who won the cricket match', '', [], 'neg'],
    ['how to cook biryani', '', [], 'neg'],
    ['bitcoin price today', '', [], 'neg'],
    // ambiguous: a question back, not a guess
    ['light', '', [], 'amb'],
    ['charge', '', [], 'amb'],
    ['free', '', [], 'amb'],
    ['how long', '', [], 'amb'],
];
