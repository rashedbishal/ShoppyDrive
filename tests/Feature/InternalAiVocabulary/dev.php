<?php

declare(strict_types=1);

/*
 * Development set for the DISC-177 vocabulary work: used to find and fix
 * problems. Rows: [message, expected intents (| separated, '' = none), expected entities, kind].
 * kind: pos = must be understood, neg = must not be taken for a shop request, amb = must ask which meaning.
 */
return [
    // discovery
    ['find me a watch', 'recommend', ['category' => 'Watches'], 'pos'],
    ['looking for a night light', 'recommend', ['category' => 'Night Lights'], 'pos'],
    ['I need a bag', 'recommend', ['category' => 'Bags'], 'pos'],
    ['ঘড়ি খুঁজছি', 'recommend', ['category' => 'Watches'], 'pos'],
    ['একটা ঘড়ি দরকার', 'recommend', ['category' => 'Watches'], 'pos'],
    ['ghori dekhao', 'recommend', ['category' => 'Watches'], 'pos'],
    ['amar ekta watch lagbe', 'recommend', ['category' => 'Watches'], 'pos'],
    ['kichu toy dekhao', 'recommend', ['category' => 'Toys'], 'pos'],
    ['toy kinte chai', 'recommend', ['category' => 'Toys'], 'pos'],
    ['কিছু ব্যাগ দেখাও', 'recommend', ['category' => 'Bags'], 'pos'],
    ['show me some home decoration', 'recommend', ['category' => 'Home Decor'], 'pos'],
    ['do you have shoes', 'availability|recommend', ['category' => 'Shoes'], 'pos'],
    ['looking to buy electronics', 'recommend', ['category' => 'Electronics'], 'pos'],
    // price and budget
    ['suggest something under 1k', 'recommend', ['max_price' => 1000.0], 'pos'],
    ['500/- er moddhe toy', 'recommend|', ['max_price' => 500.0, 'category' => 'Toys'], 'pos'],
    ['দেড় হাজারের মধ্যে ঘড়ি', 'recommend|', ['max_price' => 1500.0, 'category' => 'Watches'], 'pos'],
    ['দুই হাজারের মধ্যে ব্যাগ', 'recommend|', ['max_price' => 2000.0, 'category' => 'Bags'], 'pos'],
    ['not more than 1000 tk', 'recommend|', ['max_price' => 1000.0], 'pos'],
    ['around 800 taka', 'recommend|', ['min_price' => 640.0, 'max_price' => 960.0], 'pos'],
    ['আশেপাশে ৮০০ টাকা', 'recommend|', ['min_price' => 640.0, 'max_price' => 960.0], 'pos'],
    ['between 500 and 1500', 'recommend|', ['min_price' => 500.0, 'max_price' => 1500.0], 'pos'],
    ['at least 3000 taka', 'recommend|', ['min_price' => 3000.0], 'pos'],
    ['২০০০ এর উপরে', 'recommend|', ['min_price' => 2000.0], 'pos'],
    ['1.5k er moddhe watch', 'recommend|', ['max_price' => 1500.0, 'category' => 'Watches'], 'pos'],
    ['cheap watches', 'recommend', ['category' => 'Watches'], 'pos'],
    ['ghori er dam koto', 'availability|recommend', ['category' => 'Watches'], 'pos'],
    // categories
    ['night lights ache?', 'availability|recommend|', ['category' => 'Night Lights'], 'pos'],
    ['home decoration items', 'recommend|categories|', ['category' => 'Home Decor'], 'pos'],
    ['electronics dekhao', 'recommend', ['category' => 'Electronics'], 'pos'],
    ['toys under 500', 'recommend|', ['category' => 'Toys', 'max_price' => 500.0], 'pos'],
    ['ব্যাগ আছে?', 'availability|recommend', ['category' => 'Bags'], 'pos'],
    // availability
    ['sold out?', 'availability', [], 'pos'],
    ['restock hobe?', 'restock', [], 'pos'],
    ['আবার কবে আসবে?', 'restock|availability|', [], 'pos'],
    ['স্টকে আছে?', 'availability', [], 'pos'],
    ['Artificial Plant stock e ache?', 'availability', [], 'pos'],
    // recommendation
    ['best sellers dekhao', 'best_sellers', [], 'pos'],
    ['popular products', 'best_sellers', [], 'pos'],
    ['new arrivals', 'new_arrivals', [], 'pos'],
    ['কী কী নতুন এসেছে', 'new_arrivals', [], 'pos'],
    // delivery
    ['delivery charge koto', 'shipping', [], 'pos'],
    ['ঢাকার বাইরে ডেলিভারি চার্জ কত', 'shipping', [], 'pos'],
    ['koto din e pabo', 'shipping', [], 'pos'],
    // payment
    ['bikash e dite parbo', 'payment', [], 'pos'],
    ['nagad e payment', 'payment', [], 'pos'],
    ['cash on delivery ache?', 'payment', [], 'pos'],
    ['payment failed', 'payment', [], 'pos'],
    ['advance payment lagbe?', 'payment', [], 'pos'],
    ['কার্ডে পেমেন্ট করা যাবে?', 'payment', [], 'pos'],
    // order and support
    ['where is my order', 'order_status', [], 'pos'],
    ['অর্ডার কোথায়', 'order_status', [], 'pos'],
    ['tracking number koi', 'order_status', [], 'pos'],
    ['product kharap ashche', 'complaint', [], 'pos'],
    ['ভুল পণ্য পেয়েছি', 'complaint', [], 'pos'],
    ['wrong item received', 'complaint', [], 'pos'],
    ['refund pabo ki', 'return_policy', [], 'pos'],
    ['টাকা ফেরত পাব কি', 'return_policy', [], 'pos'],
    // must not be taken for a shop request
    ['tell me a joke', '', [], 'neg'],
    ['what is the weather today', '', [], 'neg'],
    ['I do not want a watch', '', [], 'neg'],
    ['ghori kinte chai na', '', [], 'neg'],
    ['I already bought a bag', '', [], 'neg'],
    ['free fire game download', '', [], 'neg'],
    ['কোনো কিছু লাগবে না', '', [], 'neg'],
    // ambiguous: ask, never guess
    ['charge koto', 'availability', [], 'amb'],
    ['free ache?', 'availability', [], 'amb'],
    ['ছাড়া ache?', 'availability', [], 'amb'],
];
