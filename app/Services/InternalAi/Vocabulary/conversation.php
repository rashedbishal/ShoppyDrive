<?php

declare(strict_types=1);

/*
 * Short follow-ups that point at what was just shown. Yes, no, cancel and
 * return words are deliberately absent: they decide actions, so only the
 * command parser reads them (see InternalAiVocabularyLibrary::forbiddenWords()).
 */
return [
    [
        'id' => 'conversation.more', 'canonical' => 'more',
        'en' => ['another one', 'one more', 'another please', 'see more', 'more options', 'more please', 'any more', 'anything more', 'what else', 'what else do you have', 'something more', 'a few more', 'next one', 'the next one', 'next ones', 'load more'],
        'bn' => ['আরেকটা', 'আরেকটি', 'আরও কিছু', 'আরো কিছু', 'আর কিছু', 'আর কী আছে', 'আর কি আছে', 'আর কী কী আছে', 'আর কিছু আছে', 'আর একটা', 'আরও অপশন', 'পরেরটা', 'পরের টা', 'পরেরগুলো'],
        'bl' => ['arekta', 'arekti', 'arek ta', 'aro kichu', 'ar kichu', 'ar ki ache', 'ar ki ki ache', 'ar kichu ache', 'ar ekta', 'aro option', 'porerta', 'porer ta', 'porergulo'],
        'mixed' => ['আরেকটা one', 'আরও more', 'more options আছে', 'another one আছে'],
        'typo_en' => ['anther one', 'anotehr one', 'anohter one', 'anothr one', 'shwo more', 'sho more', 'more opitons', 'more optons', 'more otpions', 'whta else', 'what els', 'what esle'],
        'typo' => ['arektaa', 'aarekta', 'arekta ta', 'arakta', 'aro dekao'],
    ],
    [
        'id' => 'conversation.this', 'canonical' => 'this one',
        'en' => ['this one', 'this item', 'this product', 'this piece', 'the one above', 'the above one', 'the one you showed', 'the one you just showed', 'the one on top', 'the top one', 'this watch', 'this bag', 'this toy'],
        'bn' => ['এইটা', 'এইটি', 'এই টা', 'এই পণ্যটা', 'এই পণ্যটি', 'এই জিনিসটা', 'এই আইটেমটা', 'এই পিসটা', 'উপরেরটা', 'উপরের টা', 'উপরেরটি', 'যেটা দেখালেন', 'যেটা দেখালে', 'যেটা দেখিয়েছেন', 'যেটা দেখিয়েছ', 'যেটা এইমাত্র দেখালেন'],
        'bl' => ['eitta', 'ei ta', 'ei ponnota', 'ei jinisota', 'ei itemta', 'ei pista', 'uporerta', 'upor er ta', 'jeta dekhaachen', 'jeta dekhalen', 'jeta dekhiyechen', 'jeta ekhuni dekhalen'],
        'mixed' => ['এই one', 'this one টা', 'this one এর', 'this item টা', 'this product টা', 'এই product টা', 'এই item টা', 'এই piece টা'],
        'typo_en' => ['ths one', 'tis one', 'thsi one', 'this on', 'thiss one', 'this oen', 'this prodcut', 'this porduct', 'this prduct'],
        'typo' => ['eitaa', 'eittaa', 'eitta ta', 'ei tah', 'eitah'],
    ],
    [
        'id' => 'conversation.that', 'canonical' => 'that one',
        'en' => ['that one', 'that item', 'that product', 'that piece', 'the one below', 'the below one', 'the last one', 'the one at the bottom', 'the bottom one', 'that watch', 'that bag', 'that toy'],
        'bn' => ['ওইটা', 'ওইটি', 'ওই টা', 'ওই পণ্যটা', 'ওই পণ্যটি', 'ওই জিনিসটা', 'ওই আইটেমটা', 'ওই পিসটা', 'নিচেরটা', 'নিচের টা', 'নিচেরটি', 'শেষেরটা', 'শেষের টা', 'শেষেরটি'],
        'bl' => ['oitta', 'oi ta', 'oi ponnota', 'oi jinisota', 'oi itemta', 'oi pista', 'nicherta', 'nicher ta', 'sheshertah', 'shesherta', 'shesher ta'],
        'mixed' => ['ওই one', 'that one টা', 'that one এর', 'that item টা', 'that product টা', 'ওই product টা', 'ওই item টা', 'ওই piece টা'],
        'typo_en' => ['taht one', 'tht one', 'thta one', 'that on', 'thatt one', 'that oen', 'that prodcut', 'that porduct', 'that prduct'],
        'typo' => ['oitaa', 'oittaa', 'oitta ta', 'oi tah', 'oitah'],
    ],
    [
        'id' => 'conversation.previous', 'canonical' => 'the previous one',
        'en' => ['previous one', 'the previous one', 'the one before', 'the one before that', 'the earlier one', 'earlier one', 'the one from before', 'the one i saw before', 'the one you showed before', 'the one you showed earlier', 'the first one you showed', 'go back', 'go back to the previous one', 'back to the previous one', 'the old one', 'the older one'],
        'bn' => ['আগেরটা', 'আগের টা', 'আগেরটি', 'আগেরগুলো', 'আগের যেটা', 'আগের যেটা দেখিয়েছিলেন', 'আগে যেটা দেখিয়েছিলেন', 'আগে যেটা দেখিয়েছিলে', 'আগে যেটা দেখালেন', 'আগে যেটা দেখালে', 'আগের পণ্যটা', 'আগের পণ্যটি', 'আগের জিনিসটা', 'আগের আইটেমটা', 'আগের পিসটা', 'আগেরটাই', 'আগেরটাতে ফিরে যাই', 'আগেরটায় যাই', 'পুরনোটা', 'পুরোনোটা', 'পুরাতনটা', 'আগে দেখা'],
        'bl' => ['agerta', 'ager ta', 'agerti', 'agergulo', 'ager jeta', 'ager jeta dekhiyechilen', 'age jeta dekhiyechilen', 'age jeta dekhiyechile', 'age jeta dekhalen', 'age jeta dekhale', 'ager ponnota', 'ager jinisota', 'ager itemta', 'ager pista', 'agertai', 'agertay jai', 'puranota', 'purontota', 'age dekha'],
        'mixed' => ['previous one টা', 'previous one এর', 'previous টা', 'আগের one', 'আগের product', 'আগের item', 'আগের piece', 'আগের product টা', 'আগের item টা', 'আগের piece টা', 'earlier one টা', 'the one before টা'],
        'typo_en' => ['previos one', 'previus one', 'prevous one', 'previouse one', 'previoius one', 'prevoius one', 'previuos one', 'prevoious one', 'erlier one', 'earlir one', 'earleir one', 'eariler one'],
        'typo' => ['agerta', 'agerta ta', 'ager tah', 'agertah', 'agerti ta'],
    ],
    [
        'id' => 'conversation.second', 'canonical' => 'second',
        'en' => ['second one', 'the second one', 'number two', 'number 2 one', 'second item', 'the second item', 'second product', 'the second product', 'second piece', 'the second piece', 'second option', 'the second option', 'second choice', 'the second choice', '2nd one', 'the 2nd one', 'no 2', 'option 2', 'item 2', 'product 2', 'piece 2', 'choice 2'],
        'bn' => ['দ্বিতীয়টা', 'দ্বিতীয়টি', 'দ্বিতীয় টা', 'দুই নম্বরটা', 'দুই নম্বর', 'দুই নাম্বারটা', 'দুই নাম্বার', 'দ্বিতীয় পণ্য', 'দ্বিতীয় পণ্যটা', 'দ্বিতীয় আইটেম', 'দ্বিতীয় আইটেমটা', 'দ্বিতীয় অপশন', 'দ্বিতীয় অপশনটা', 'দ্বিতীয় পছন্দ', 'দ্বিতীয় পছন্দটা', 'দ্বিতীয় জিনিস', 'দ্বিতীয় জিনিসটা', '২ নম্বরটা', '২ নম্বর', '২ নাম্বারটা', '২ নাম্বার'],
        'bl' => ['ditiyota', 'ditiyoti', 'ditiyo ta', 'dui numberta', 'dui number', 'dui namberta', 'dui namber', 'ditiyo ponno', 'ditiyo ponnota', 'ditiyo item', 'ditiyo itemta', 'ditiyo option', 'ditiyo optionta', 'ditiyo pochondo', 'ditiyo pochondota', 'ditiyo jinis', 'ditiyo jinisota', '2 numberta', '2 number', '2 namberta', '2 namber', 'ditio ta'],
        'mixed' => ['second one টা', 'second one এর', 'second টা', 'দ্বিতীয় one', 'দ্বিতীয় product', 'দ্বিতীয় item', 'দ্বিতীয় option', '2 নম্বরটা', '2 নম্বর', '2 নাম্বারটা', '2 নাম্বার', 'option 2 টা', 'item 2 টা', 'product 2 টা'],
        'typo_en' => ['secnd one', 'secod one', 'seocnd one', 'sceond one', 'seond one', 'secound one', 'secnod one', 'secon one', 'second on', 'seccond one', 'secondd one', 'second oen'],
        'typo' => ['ditioyota', 'ditiyotaa', 'ditiyo taa', 'dutiyota', 'dutiyo ta', 'dwitiyota', 'dwitiyo ta'],
    ],
    [
        'id' => 'conversation.first', 'canonical' => 'first',
        'en' => ['first one', 'the first one', 'number one', 'number 1 one', 'first item', 'the first item', 'first product', 'the first product', 'first piece', 'the first piece', 'first option', 'the first option', 'first choice', 'the first choice', '1st one', 'the 1st one', 'no 1', 'option 1', 'item 1', 'product 1', 'piece 1', 'choice 1'],
        'bn' => ['প্রথমটা', 'প্রথমটি', 'প্রথম টা', 'এক নম্বরটা', 'এক নম্বর', 'এক নাম্বারটা', 'এক নাম্বার', 'প্রথম পণ্য', 'প্রথম পণ্যটা', 'প্রথম আইটেম', 'প্রথম আইটেমটা', 'প্রথম অপশন', 'প্রথম অপশনটা', 'প্রথম পছন্দ', 'প্রথম পছন্দটা', 'প্রথম জিনিস', 'প্রথম জিনিসটা', '১ নম্বরটা', '১ নম্বর', '১ নাম্বারটা', '১ নাম্বার', 'একদম প্রথমটা', 'সবার আগেরটা', 'সবার প্রথমটা'],
        'bl' => ['prothomta', 'prothomti', 'prothom ta', 'ek numberta', 'ek number', 'ek namberta', 'ek namber', 'prothom ponno', 'prothom ponnota', 'prothom item', 'prothom itemta', 'prothom option', 'prothom optionta', 'prothom pochondo', 'prothom pochondota', 'prothom jinis', 'prothom jinisota', '1 numberta', '1 number', '1 namberta', '1 namber', 'ekdom prothomta', 'sobar agerta', 'sobar prothomta'],
        'mixed' => ['first one টা', 'first one এর', 'first টা', 'প্রথম one', 'প্রথম product', 'প্রথম item', 'প্রথম option', '1 নম্বরটা', '1 নম্বর', '1 নাম্বারটা', '1 নাম্বার', 'option 1 টা', 'item 1 টা', 'product 1 টা'],
        'typo_en' => ['frist one', 'firts one', 'fisrt one', 'firs one', 'frst one', 'firt one', 'first on', 'firstt one', 'first oen', 'fist one', 'fisr one', 'firsst one'],
        'typo' => ['prothomtaa', 'prothom taa', 'prothomta ta', 'prothom tah', 'prothomtah', 'prothomota'],
    ],
];
