<?php

declare(strict_types=1);

/*
 * Cart and purchase wording. Recognition only: the chat cannot change a
 * cart, and no phrase here contains a word that asks for a change (those
 * stay with the command parser). A match makes the assistant explain how
 * to do it on the page, never do it.
 */
return [
    [
        'id' => 'cart.noun', 'canonical' => 'cart',
        'en' => ['shopping cart', 'shopping basket', 'basket', 'trolley', 'my basket', 'my trolley', 'cart page', 'cart items', 'items in cart', 'my cart items', 'what is in my cart', 'whats in my cart', 'view cart', 'view my cart', 'open cart', 'open my cart', 'show my basket', 'show basket'],
        'bn' => ['শপিং কার্ট', 'কার্টে', 'কার্টের', 'কার্টটা', 'আমার কার্ট', 'ঝুড়ি', 'ঝুড়িতে', 'শপিং ঝুড়ি', 'ট্রলি', 'কার্টে কী আছে', 'কার্টে কি আছে', 'কার্ট দেখাও', 'কার্ট দেখান'],
        'bl' => ['shopping cart', 'kartey', 'karte', 'carte', 'cart e', 'cart er', 'cartta', 'amar cart', 'jhuri', 'jhurite', 'trolley', 'carte ki ache', 'cart e ki ache', 'cart dekhao', 'cart dekhan'],
        'mixed' => ['cart এ', 'cart এর', 'cart টা', 'আমার cart', 'cart এ কী আছে', 'cart এ কি আছে', 'cart দেখাও', 'cart দেখান', 'basket এ', 'ঝুড়ি basket'],
        'typo_en' => ['crat', 'cartt', 'catr', 'cat page', 'bascket', 'baskit', 'basekt', 'trolly', 'trollie'],
        'typo' => ['kart', 'kartt', 'kaart', 'karter'],
    ],
    [
        'id' => 'cart.checkout', 'intent' => 'checkout',
        'en' => ['buy now', 'order now', 'place order', 'place my order', 'place an order', 'place the order', 'make an order', 'make a purchase', 'complete my order', 'complete the order', 'complete my purchase', 'complete purchase', 'finish my order', 'finish the order', 'proceed to checkout', 'go to checkout', 'ready to checkout', 'ready to order', 'how to order', 'how do i order', 'how can i order', 'how to buy', 'how do i buy', 'how can i buy', 'how to purchase', 'how do i purchase', 'how to place an order', 'how do i place an order', 'how can i place an order', 'how to checkout', 'how do i checkout', 'order process', 'ordering process', 'purchase process', 'buying process', 'steps to order', 'steps to buy', 'finish ordering'],
        'bn' => ['এখনই কিনতে চাই', 'এখনই অর্ডার', 'এখনই অর্ডার করতে চাই', 'এখন অর্ডার করব', 'অর্ডার করতে চাই', 'অর্ডার করব', 'অর্ডার করব কীভাবে', 'অর্ডার করব কিভাবে', 'অর্ডার দিতে চাই', 'অর্ডার দেব', 'অর্ডার দেব কীভাবে', 'অর্ডার প্লেস', 'অর্ডার প্লেস করতে চাই', 'অর্ডার প্লেস করব', 'অর্ডার সম্পূর্ণ', 'অর্ডার সম্পূর্ণ করতে চাই', 'অর্ডার শেষ করতে চাই', 'চেকআউট', 'চেকআউটে যাব', 'চেকআউট করব', 'চেকআউট করব কীভাবে', 'কীভাবে অর্ডার করব', 'কিভাবে অর্ডার করব', 'কীভাবে কিনব', 'কিভাবে কিনব', 'কীভাবে কেনা যায়', 'কিভাবে কেনা যায়', 'কেনার নিয়ম', 'কেনার পদ্ধতি', 'অর্ডারের নিয়ম', 'অর্ডারের পদ্ধতি', 'অর্ডার প্রক্রিয়া', 'অর্ডারের প্রক্রিয়া', 'অর্ডার শেষ করব', 'অর্ডারটা শেষ করতে চাই', 'অর্ডার শেষ করতে'],
        'bl' => ['ekhoni kinte chai', 'ekhoni order', 'ekhoni order korte chai', 'ekhon order korbo', 'order korte chai', 'order korbo', 'order korbo kivabe', 'order dite chai', 'order dibo', 'order dibo kivabe', 'order place', 'order place korte chai', 'order place korbo', 'order sompurno', 'order sompurno korte chai', 'order shesh korte chai', 'checkout', 'checkout e jabo', 'checkout korbo', 'checkout korbo kivabe', 'kivabe order korbo', 'kibhabe order korbo', 'kivabe kinbo', 'kibhabe kinbo', 'kivabe kena jay', 'kibhabe kena jay', 'kenar niyom', 'kenar poddhoti', 'orderer niyom', 'orderer poddhoti', 'order prokriya', 'orderer prokriya', 'order shesh korbo', 'ordar shesh korte chai', 'order shesh korte'],
        'mixed' => ['এখনই buy', 'এখনই order', 'এখনই order করতে চাই', 'order করতে চাই', 'order করব', 'order করব কীভাবে', 'order দিতে চাই', 'order দেব', 'order place করতে চাই', 'order place করব', 'checkout করব', 'checkout করব কীভাবে', 'checkout এ যাব', 'কীভাবে order করব', 'কিভাবে order করব', 'কীভাবে buy করব', 'কিভাবে buy করব', 'buy করার নিয়ম', 'order করার নিয়ম', 'order এর process', 'ordering process কী', 'ordering process কি', 'order process কী', 'order process কি'],
        'typo_en' => ['by now', 'buynow', 'buy nw', 'oder now', 'order nw', 'ordr now', 'plase order', 'place oder', 'place ordr', 'plce order', 'chekout', 'checkot', 'chekcout', 'check-out', 'chek out', 'chcekout', 'checkut', 'cehckout', 'proced to checkout', 'proceed to chekout', 'procced to checkout', 'purchse', 'purchas'],
        'typo' => ['chekaut', 'chekout korbo', 'check aut', 'checkaut', 'cheakout', 'cheakaut', 'order korbo ki', 'oder korbo', 'oder korte chai', 'ordar korbo', 'ordar korte chai'],
    ],
    [
        'id' => 'cart.wishlist', 'canonical' => 'wishlist',
        'en' => ['wish list', 'wishlist', 'my wishlist', 'favourites', 'favorites', 'my favourites', 'my favorites', 'favourite list', 'favorite list', 'favourite items', 'favorite items', 'saved items', 'my saved items', 'saved for later', 'items saved for later', 'later list', 'watch list', 'watchlist', 'bookmarks', 'bookmarked', 'liked items', 'liked products', 'my likes', 'heart icon', 'heart button'],
        'bn' => ['উইশ লিস্ট', 'উইশলিস্ট', 'আমার উইশলিস্ট', 'উইশলিস্টে', 'পছন্দের তালিকা', 'পছন্দের তালিকায়', 'আমার পছন্দের তালিকা', 'পছন্দের পণ্য', 'আমার পছন্দের পণ্য', 'পছন্দের জিনিস', 'পছন্দের জিনিসগুলো', 'প্রিয় তালিকা', 'প্রিয় পণ্য', 'প্রিয়গুলো', 'সেভ করা পণ্য', 'সেভ করা জিনিস', 'পরের জন্য রাখা', 'পরের জন্য রাখা পণ্য', 'বুকমার্ক', 'বুকমার্ক করা', 'হার্ট আইকন', 'হার্ট বাটন'],
        'bl' => ['wish list', 'wishlist', 'amar wishlist', 'wishliste', 'pochonder talika', 'pochonder talikay', 'amar pochonder talika', 'pochonder ponno', 'amar pochonder ponno', 'pochonder jinis', 'pochonder jinisgulo', 'priyo talika', 'priyo ponno', 'priyogulo', 'save kora ponno', 'save kora jinis', 'porer jonno rakha', 'porer jonno rakha ponno', 'bookmark', 'bookmark kora', 'heart icon', 'heart button'],
        'mixed' => ['wishlist এ', 'wishlist এর', 'wishlist টা', 'আমার wishlist', 'wishlist এ কী আছে', 'wishlist এ কি আছে', 'wishlist দেখাও', 'wishlist দেখান', 'পছন্দের list', 'favourite list', 'favourite list এ', 'favourites এ', 'favorites এ', 'heart icon এ', 'heart button এ', 'bookmark এ', 'saved items এ', 'saved items দেখাও', 'saved items দেখান'],
        'typo_en' => ['wishlst', 'wihslist', 'wishist', 'wishlis', 'wsihlist', 'whislist', 'wish lst', 'wish lis', 'wihs list', 'favrites', 'favorits', 'favoutites', 'favourits', 'faviorites', 'bookmrk', 'bokmark', 'bookmar'],
        'typo' => ['wishlistt', 'wislist', 'wislist e', 'uishlist', 'uish list', 'ouishlist'],
    ],
];
