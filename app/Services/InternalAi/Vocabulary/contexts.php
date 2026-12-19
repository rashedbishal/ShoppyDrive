<?php

declare(strict_types=1);

/*
 * Words whose meaning depends on the rest of the message. Each rule is
 * evaluated against the whole normalized message; the first case whose
 * `when` pattern matches wins. A case may rewrite the word (`canonical`)
 * so the understood text carries the right meaning; a null `canonical`
 * keeps the word. `ask` is used only when no case matches, the word is not
 * a product word, and the message has nothing else to go on: the assistant
 * then asks which meaning was intended instead of guessing.
 *
 * Shape: term, cases[] {when, meaning, canonical, examples[]}, ask {en, bn, bl}.
 */
return [
    [
        'term' => 'light',
        'cases' => [
            ['when' => '/\b(night|lamp|led|rgb|bulb|bedroom|bedside|room|decor|decoration|mood|table|study|fairy|string|moon|wall)\b|রাত|ল্যাম্প|বাতি|ঘর|রুম|ডেকোর/u', 'meaning' => 'a lighting product', 'canonical' => null, 'examples' => ['night light for my room', 'room er light', 'led light price']],
            ['when' => '/\b(weight|weigh|carry|travel|portable|heavy|handy|easy to|how light|very light|so light|too light|pocket|slim)\b|হালকা|ওজন|ভারী|বহন|ওজন/u', 'meaning' => 'lightweight', 'canonical' => 'lightweight', 'examples' => ['is the bag light to carry', 'light weight laptop bag', 'how light is it']],
        ],
        'ask' => ['en' => 'By "light", do you mean a lighting product (like a night light or lamp), or something lightweight?', 'bn' => '"লাইট" বলতে আপনি কি আলোর পণ্য (যেমন নাইট লাইট বা ল্যাম্প) বোঝাচ্ছেন, নাকি হালকা ওজনের কিছু?', 'bl' => '"Light" bolte apni ki alor product (jemon night light ba lamp) bujhacchen, naki halka wojoner kichu?'],
    ],
    [
        'term' => 'charge',
        'cases' => [
            ['when' => '/\b(delivery|shipping|courier|cod|cash on delivery|inside|outside|dhaka|home delivery|district|city|area)\b|ডেলিভারি|শিপিং|কুরিয়ার|ঢাকা|ভিতরে|বাইরে|এলাকা|জেলা/u', 'meaning' => 'a delivery charge', 'canonical' => null, 'examples' => ['delivery charge koto', 'charge for outside dhaka', 'courier charge']],
            ['when' => '/\\b(battery|phone|mobile|usb|cable|watch|earbuds?|earphones?|fast|fully|hours?|minutes?|percent|full charge|charging|charger|port|type c|wireless|drain|backup)\\b|ব্যাটারি|ফোন|মোবাইল|ঘণ্টা|ঘন্টা|চার্জ হতে|চার্জার|ব্যাকআপ/u', 'meaning' => 'charging a device', 'canonical' => 'charging', 'examples' => ['how long to charge the watch', 'fast charge support', 'battery charge hours']],
        ],
        'ask' => ['en' => 'By "charge", do you mean a delivery charge, or charging a device?', 'bn' => '"চার্জ" বলতে আপনি কি ডেলিভারি চার্জ বোঝাচ্ছেন, নাকি কোনো ডিভাইস চার্জ দেওয়া?', 'bl' => '"Charge" bolte apni ki delivery charge bujhacchen, naki kono device charge deoa?'],
    ],
    [
        'term' => 'free',
        'cases' => [
            ['when' => '/\b(delivery|shipping|courier|home delivery|dhaka|threshold|minimum|above|over)\b|ডেলিভারি|শিপিং|কুরিয়ার/u', 'meaning' => 'no delivery fee', 'canonical' => null, 'examples' => ['is delivery free', 'free shipping above 999', 'free delivery inside dhaka']],
            ['when' => '/\b(gift|sample|bonus|offer|coupon|extra|with|along|comes|come|included|include)\b|উপহার|অফার|কুপন|সাথে/u', 'meaning' => 'free of charge, an included extra', 'canonical' => 'offer', 'examples' => ['any free gift with it', 'free sample ache', 'does it come with a free case']],
            ['when' => '/\b(size|fit|one size|freesize|free size)\b|সাইজ/u', 'meaning' => 'a size that fits all', 'canonical' => null, 'examples' => ['free size available', 'is it free size']],
        ],
        'ask' => ['en' => 'By "free", do you mean free delivery, a free gift with an order, or a free size?', 'bn' => '"ফ্রি" বলতে আপনি কি ফ্রি ডেলিভারি, অর্ডারের সাথে ফ্রি উপহার, নাকি ফ্রি সাইজ বোঝাচ্ছেন?', 'bl' => '"Free" bolte apni ki free delivery, order-er shathe free gift, naki free size bujhacchen?'],
    ],
    [
        'term' => 'ফ্রি',
        'cases' => [
            ['when' => '/\b(delivery|shipping|courier|home delivery|dhaka|threshold|minimum|above|over)\b|ডেলিভারি|শিপিং|কুরিয়ার/u', 'meaning' => 'no delivery fee', 'canonical' => null, 'examples' => ['is delivery free', 'free shipping above 999', 'free delivery inside dhaka']],
            ['when' => '/\b(gift|sample|bonus|offer|coupon|extra|with|along|comes|come|included|include)\b|উপহার|অফার|কুপন|সাথে/u', 'meaning' => 'free of charge, an included extra', 'canonical' => 'offer', 'examples' => ['any free gift with it', 'free sample ache', 'does it come with a free case']],
            ['when' => '/\b(size|fit|one size|freesize|free size)\b|সাইজ/u', 'meaning' => 'a size that fits all', 'canonical' => null, 'examples' => ['free size available', 'is it free size']],
        ],
        'ask' => ['en' => 'By "free", do you mean free delivery, a free gift with an order, or a free size?', 'bn' => '"ফ্রি" বলতে আপনি কি ফ্রি ডেলিভারি, অর্ডারের সাথে ফ্রি উপহার, নাকি ফ্রি সাইজ বোঝাচ্ছেন?', 'bl' => '"Free" bolte apni ki free delivery, order-er shathe free gift, naki free size bujhacchen?'],
    ],
    [
        'term' => 'chhara',
        'cases' => [
            ['when' => '/\b(offer|discount|sale|coupon)\b|অফার|ডিসকাউন্ট|কুপন/u', 'meaning' => 'a discount', 'canonical' => 'discount', 'examples' => ['kono chhara ache', 'offer chhara ache ki']],
            ['when' => '/\b(box|charger|cable|warranty|tax|case|strap|battery|packaging|bag|cover|pack)\s+(chhara|chara)\b|\b(chhara|chara)\s+(box|charger|cable|warranty|tax|case|strap|battery|packaging|bag|cover|pack)\b/u', 'meaning' => 'without', 'canonical' => null, 'examples' => ['box chhara koto', 'charger chhara dam']],
        ],
        'ask' => ['en' => 'By "chhara", do you mean "without" something, or a discount?', 'bn' => '"ছাড়া" বলতে আপনি কি "বাদে" বোঝাচ্ছেন, নাকি ডিসকাউন্ট?', 'bl' => '"Chhara" bolte apni ki "baade" bujhacchen, naki discount?'],
    ],
    [
        'term' => 'ছাড়া',
        'cases' => [
            ['when' => '/\b(offer|discount|sale|coupon)\b|অফার|ডিসকাউন্ট|কুপন|ছাড়ের/u', 'meaning' => 'a discount, mistyped', 'canonical' => 'discount', 'examples' => ['কোনো অফার ছাড়া আছে']],
            ['when' => '/^(?:\S+\s+){2,}\S+/u', 'meaning' => 'without', 'canonical' => null, 'examples' => ['বক্স ছাড়া দাম কত', 'চার্জার ছাড়া কিনতে পারব']],
        ],
        'ask' => ['en' => 'By "ছাড়া", do you mean "without" something, or a discount?', 'bn' => '"ছাড়া" বলতে আপনি কি "বাদে" বোঝাচ্ছেন, নাকি ডিসকাউন্ট?', 'bl' => '"ছাড়া" bolte apni ki "baade" bujhacchen, naki discount?'],
    ],
    [
        'term' => 'return',
        'cases' => [
            ['when' => '/\breturn gifts?\b/u', 'meaning' => 'a gift given back to guests', 'canonical' => 'gift', 'examples' => ['return gift ideas for wedding', 'return gift under 500']],
            ['when' => '/\b(policy|rules?|process|window|days|period|how|steps|eligible|allowed|can i|possible|conditions?)\b|পলিসি|নিয়ম|কীভাবে|কিভাবে|কত দিন|কতদিন/u', 'meaning' => 'asking about the return policy', 'canonical' => null, 'examples' => ['what is the return policy', 'how many days to return']],
        ],
    ],
    [
        'term' => 'order',
        'cases' => [
            ['when' => '/\b(my|amar|status|track|tracking|where|kothay|kobe|when|number|update|history)\b|আমার|কোথায়|স্ট্যাটাস|ট্র্যাক|কবে/u', 'meaning' => 'an order already placed', 'canonical' => null, 'examples' => ['where is my order', 'order status']],
            ['when' => '/\b(want to|wanna|chai|korte|korbo|place|how to|how do i|how can i|ready to|now)\b|করতে চাই|করব|কীভাবে|কিভাবে/u', 'meaning' => 'placing an order', 'canonical' => null, 'examples' => ['i want to order this', 'how to order']],
        ],
    ],
    [
        'term' => 'cheap',
        'cases' => [
            ['when' => '/\bcheap (quality|material|made|build|product|copy|stuff|looking)\b|\b(quality|material|build)\b.{0,20}\bcheap\b|\bcheap or (good|original|genuine)\b/u', 'meaning' => 'asking about quality, not a price filter', 'canonical' => 'quality', 'examples' => ['is it cheap quality', 'cheap material naki']],
            ['when' => '/./u', 'meaning' => 'a price filter (says nothing about quality)', 'canonical' => null, 'examples' => ['cheap watches', 'something cheap under 1000']],
        ],
    ],
    [
        'term' => 'card',
        'cases' => [
            ['when' => '/\b(gift|greeting|birthday|wedding|anniversary|thank you|invitation|visiting)\s+cards?\b/u', 'meaning' => 'a card product, not a payment card', 'canonical' => null, 'examples' => ['birthday card ache', 'greeting card price']],
            ['when' => '/\b(memory|sd|sim|id|nid|graphics|sound)\s+cards?\b/u', 'meaning' => 'a technical card', 'canonical' => null, 'examples' => ['memory card ache', 'sd card price']],
            ['when' => '/\b(pay|payment|visa|master|mastercard|debit|credit|bank|bkash|nagad|checkout|online)\b|পেমেন্ট|ডেবিট|ক্রেডিট|ভিসা/u', 'meaning' => 'a payment card', 'canonical' => 'payment', 'examples' => ['can i pay by card', 'card payment ache']],
        ],
    ],
];
