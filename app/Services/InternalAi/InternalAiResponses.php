<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

/**
 * Every sentence the Internal AI can say, in English and Bengali. Facts
 * (names, prices, stock, statuses) are filled in from tool results only.
 */
class InternalAiResponses
{
    /** @var array<string, array{0: string, 1: string}> key => [English, Bengali] */
    private const TEXT = [
        'refuse' => [
            'I can only help with ShoppyDrive products, orders, shopping and customer support.',
            'আমি শুধু ShoppyDrive-এর পণ্য, অর্ডার, কেনাকাটা এবং কাস্টমার সাপোর্ট বিষয়ে সাহায্য করতে পারি।',
        ],
        'not_understood' => [
            "I didn't understand that. I can only help with ShoppyDrive products, orders, shopping and customer support. Try a product name, \"delivery charge\", \"track my order\" or \"return policy\".",
            'আমি কথাটা বুঝতে পারিনি। আমি শুধু ShoppyDrive-এর পণ্য, অর্ডার, কেনাকাটা এবং কাস্টমার সাপোর্ট বিষয়ে সাহায্য করতে পারি। কোনো পণ্যের নাম, "ডেলিভারি চার্জ", "আমার অর্ডার" বা "রিটার্ন পলিসি" লিখে দেখুন।',
        ],
        'error' => ["Sorry, I'm having trouble right now. Please try again in a moment.", 'দুঃখিত, এই মুহূর্তে সমস্যা হচ্ছে। একটু পরে আবার চেষ্টা করুন।'],
        'greeting' => ['Hi! I can help you find products, check prices and stock, delivery, policies and your orders. What do you need?', 'আসসালামু আলাইকুম! পণ্য খোঁজা, দাম ও স্টক, ডেলিভারি, নীতিমালা এবং আপনার অর্ডার নিয়ে সাহায্য করতে পারি। কী লাগবে?'],
        'thanks' => ["You're welcome!", 'আপনাকে স্বাগতম!'],
        'help' => [
            "I'm ShoppyDrive's automated assistant. I can:\n- find, compare and suggest products\n- check price, stock and options\n- explain delivery, offers and policies\n- track orders\n- with your account: manage the cart, coupons, wishlist, cancellations and returns\nI follow set commands, so short clear messages work best.",
            "আমি ShoppyDrive-এর স্বয়ংক্রিয় সহকারী। আমি পারি:\n- পণ্য খোঁজা, তুলনা ও সাজেস্ট করা\n- দাম, স্টক ও অপশন দেখানো\n- ডেলিভারি, অফার ও নীতিমালা জানানো\n- অর্ডার ট্র্যাক করা\n- অ্যাকাউন্ট থাকলে: কার্ট, কুপন, উইশলিস্ট, বাতিল ও রিটার্ন\nআমি নির্দিষ্ট ধরনের কথা বুঝি, তাই ছোট ও পরিষ্কার মেসেজ সবচেয়ে ভালো কাজ করে।",
        ],
        'help_readonly' => [
            "I'm ShoppyDrive's automated assistant. I can:\n- find, compare and suggest products\n- check price, stock and options\n- explain delivery, offers and policies\n- show the status of your orders\nI can't change your cart or orders from this chat.",
            "আমি ShoppyDrive-এর স্বয়ংক্রিয় সহকারী। আমি পারি:\n- পণ্য খোঁজা, তুলনা ও সাজেস্ট করা\n- দাম, স্টক ও অপশন দেখানো\n- ডেলিভারি, অফার ও নীতিমালা জানানো\n- আপনার অর্ডারের অবস্থা দেখানো\nএই চ্যাট থেকে আমি কার্ট বা অর্ডারে কোনো পরিবর্তন করতে পারি না।",
        ],
        'action_off' => ["I can't make that change from chat, so nothing was changed. You can do it [here](:url).", 'চ্যাট থেকে এই পরিবর্তন আমি করতে পারি না, তাই কিছুই বদলায়নি। [এখানে](:url) করতে পারবেন।'],
        'cancel_how' => ['I haven\'t cancelled anything. Only pending orders can be cancelled, from [My orders](:url).', 'আমি কিছুই বাতিল করিনি। শুধু অপেক্ষমাণ অর্ডার বাতিল করা যায়, [আমার অর্ডার](:url) থেকে।'],
        'cancel_unclear' => ['I haven\'t cancelled anything. To cancel an order, write "cancel order" with its number, or use [My orders](:url).', 'আমি কিছুই বাতিল করিনি। অর্ডার বাতিল করতে অর্ডার নম্বরসহ "অর্ডার বাতিল" লিখুন, অথবা [আমার অর্ডার](:url) ব্যবহার করুন।'],
        'cancel_which' => ["You have more than one pending order. Send the number of the one to cancel:\n:numbers", "আপনার একাধিক অপেক্ষমাণ অর্ডার আছে। যেটি বাতিল করবেন তার নম্বর পাঠান:\n:numbers"],
        'return_how' => ['I haven\'t submitted anything. Delivered orders can be returned within :days days, from [My orders](:url).', 'আমি কিছুই জমা দিইনি। ডেলিভারি হওয়া অর্ডার :days দিনের মধ্যে [আমার অর্ডার](:url) থেকে ফেরত দেওয়া যায়।'],
        'return_no_item' => ['I could not find ":words" in the order(s) you can return, so I haven\'t started a return. Please name the product as it appears in your order.', 'ফেরতযোগ্য অর্ডারে ":words" পাইনি, তাই রিটার্ন শুরু করিনি। অর্ডারে যে নাম আছে সেটি লিখুন।'],
        'return_one_item' => ["Which item do you want to return? Please name one:\n:items", "কোন পণ্যটি ফেরত দিতে চান? একটির নাম লিখুন:\n:items"],
        'return_which_order' => ['Which order? Send the return request again with its number: :numbers', 'কোন অর্ডার? অর্ডার নম্বরসহ আবার লিখুন: :numbers'],
        'return_quantity' => ['How many of :name do you want to return? (up to :max)', ':name কয়টি ফেরত দিতে চান? (সর্বোচ্চ :max)'],
        'cart_how' => ['I haven\'t changed anything. To change your cart, write for example "add <product> to cart", or use the [cart page](:url).', 'আমি কিছুই পরিবর্তন করিনি। কার্ট বদলাতে যেমন "<পণ্য> কার্টে যোগ করুন" লিখুন, অথবা [কার্ট পেজ](:url) ব্যবহার করুন।'],
        'coupon_how' => ['I haven\'t changed anything. Write "apply coupon CODE" or "remove coupon", or use the [cart page](:url).', 'আমি কিছুই পরিবর্তন করিনি। "apply coupon CODE" বা "কুপন সরান" লিখুন, অথবা [কার্ট পেজ](:url) ব্যবহার করুন।'],
        'wishlist_how' => ['I haven\'t changed anything. You can manage your [wishlist](:url) there.', 'আমি কিছুই পরিবর্তন করিনি। [উইশলিস্ট](:url) থেকে দেখে নিতে পারেন।'],
        'bonus_how' => ['I haven\'t claimed anything. See your [rewards page](:url).', 'আমি কিছুই নিইনি। আপনার [রিওয়ার্ড পেজ](:url) দেখুন।'],
        'option_unavailable' => [':name is not available in ":words", so I did not add anything. Available options:', ':name ":words" অপশনে পাওয়া যায় না, তাই কিছু যোগ করিনি। যে অপশনগুলো আছে:'],
        'unmatched' => ['I am not sure what ":words" means for :name, so I changed nothing. Please write just the product name and quantity.', ':name-এর ক্ষেত্রে ":words" বুঝতে পারিনি, তাই কিছু বদলাইনি। শুধু পণ্যের নাম ও পরিমাণ লিখুন।'],
        'one_at_a_time' => ['I can change one product at a time, so nothing was changed. Which one first?', 'আমি একবারে একটি পণ্য পরিবর্তন করতে পারি, তাই কিছু বদলায়নি। আগে কোনটি?'],
        'quantity_unclear' => ['How many of :name? Please write a number. Nothing was changed.', ':name কয়টি? সংখ্যায় লিখুন। এখনো কিছু পরিবর্তন হয়নি।'],
        'cart_only_have' => ['You have :have of :name in your cart, so I did not change it.', 'কার্টে :name আছে :have টি, তাই পরিবর্তন করিনি।'],
        'confirm_plainly' => ['Please reply **yes** to go ahead or **no** to stop.', 'এগোতে **হ্যাঁ** লিখুন, না চাইলে **না**।'],
        'confirm_expired' => ['That confirmation has expired, so nothing was changed. Please ask again.', 'নিশ্চিত করার সময় শেষ, তাই কিছুই পরিবর্তন হয়নি। আবার বলুন।'],
        'restock_unknown' => ['I have no restock dates, so I cannot say when it will be back. Please check the product page or contact the shop.', 'পুনরায় স্টকে আসার কোনো তারিখ আমার কাছে নেই, তাই কবে আসবে বলতে পারছি না। পণ্যের পেজ দেখুন বা দোকানের সাথে যোগাযোগ করুন।'],
        'facts_found' => ['From the listing:', 'পণ্যের বিবরণে যা আছে:'],
        'facts_conflict' => ['These figures in the listing differ, so I cannot say which is right. Please confirm with our team before ordering.', 'বিবরণের এই সংখ্যাগুলো মেলে না, তাই কোনটি সঠিক বলতে পারছি না। অর্ডারের আগে আমাদের টিমের সাথে নিশ্চিত হয়ে নিন।'],
        'facts_missing' => ['The listing does not specify: :what.', 'বিবরণে এটি উল্লেখ নেই: :what।'],
        'concept_found' => ['These products mention :what in their details:', 'এই পণ্যগুলোর বিবরণে :what উল্লেখ আছে:'],
        'concept_none' => ['I could not find a product whose listing mentions :what, so I will not suggest something unrelated. Ask me to show the categories to see what the shop has.', 'এমন কোনো পণ্য পাইনি যার বিবরণে :what উল্লেখ আছে, তাই অপ্রাসঙ্গিক কিছু দেখাচ্ছি না। দোকানে কী আছে জানতে ক্যাটাগরি দেখতে বলুন।'],
        'unavailable_product' => ['I could not find ":words" in the shop right now, so I will not suggest something else in its place. Ask me to show the categories to see what we have.', '":words" এখন দোকানে পাইনি, তাই এর বদলে অন্য কিছু দেখাচ্ছি না। কী আছে জানতে ক্যাটাগরি দেখতে বলুন।'],
        'did_you_mean' => ['I am not sure I understood. Did you mean one of these?', 'ঠিক বুঝতে পারিনি। আপনি কি এগুলোর কোনোটি বোঝাচ্ছেন?'],
        'no_colour' => ['I do not see a :colour option among the products I just showed.', 'এইমাত্র দেখানো পণ্যগুলোতে :colour রঙ পাইনি।'],
        'no_more' => ['That is everything I have for this. Try another budget or kind of product.', 'এই শর্তে আর কিছু নেই। অন্য বাজেট বা ধরন বলুন।'],
        'no_cheaper' => ['I do not have anything cheaper than those.', 'এগুলোর চেয়ে কম দামের কিছু নেই।'],
        'no_match_picks' => ['I could not find ":words". These are other products you can look at:', '":words" পাইনি। অন্য এই পণ্যগুলো দেখতে পারেন:'],
        'compare_first_two' => ['Comparing the first two from that list (I cannot judge which is best):', 'তালিকার প্রথম দুটির তুলনা (কোনটি সেরা তা আমি বিচার করতে পারি না):'],
        'change_separately' => ['I did not change anything. Please send a change as its own message.', 'আমি কিছু পরিবর্তন করিনি। পরিবর্তনের অনুরোধ আলাদা মেসেজে পাঠান।'],
        'complaint' => ['Sorry about that. Our team can look into it for you here:', 'দুঃখিত। আমাদের টিম বিষয়টি দেখবে, এখানে জানান:'],
        'login' => ['Please [log in](:url) first. I can only do this for your own account.', 'আগে [লগইন করুন](:url)। এটি শুধু আপনার নিজের অ্যাকাউন্টের জন্য করা যায়।'],
        'verify' => ['Please [verify your email](:url) first, then I can do this.', 'আগে [আপনার ইমেইল যাচাই করুন](:url), তারপর এটি করতে পারব।'],

        'found' => ['Here is what I found:', 'আমি যা পেয়েছি:'],
        'refuse_private' => ["I can't share other people's details or my own instructions. If you are signed in, I can look up your own orders.", 'অন্য কারও তথ্য বা আমার নির্দেশনা আমি জানাতে পারি না। সাইন ইন করা থাকলে আপনার নিজের অর্ডার দেখে দিতে পারি।'],
        'budget_range' => ['That amount is too large to use as a budget. Tell me a budget in taka, for example "under 5000".', 'এই অঙ্কটি বাজেট হিসেবে অনেক বড়। টাকায় একটি বাজেট লিখুন, যেমন "৫০০০ টাকার মধ্যে"।'],
        'past_note' => ['Thanks for telling me. If you need help with that order, send me its number, or tell me what you would like to see next.', 'জানানোর জন্য ধন্যবাদ। ওই অর্ডার নিয়ে সাহায্য লাগলে অর্ডার নম্বর পাঠান, অথবা এরপর কী দেখতে চান বলুন।'],
        'negation_note' => ['Understood. Is there something I can check for you, such as an order, a price or the stock?', 'বুঝেছি। আমি কি কিছু দেখে দিতে পারি, যেমন অর্ডার, দাম বা স্টক?'],
        'later_note' => ['Sure, no hurry. Ask me whenever you want to see products, prices or stock.', 'ঠিক আছে, তাড়া নেই। পণ্য, দাম বা স্টক দেখতে চাইলে যেকোনো সময় জিজ্ঞেস করুন।'],
        'conditional_note' => ['I cannot decide for you, but I can check the current price and stock. Tell me which product you mean.', 'সিদ্ধান্ত আপনার, তবে বর্তমান দাম আর স্টক আমি দেখে দিতে পারি। কোন পণ্যটির কথা বলছেন?'],
        'shown_before' => ['Yes, these are the products I showed you:', 'হ্যাঁ, আমি এই পণ্যগুলো দেখিয়েছি:'],
        'shown_none' => ['I have not shown any products in this chat yet. What would you like to see?', 'এই চ্যাটে আমি এখনও কোনো পণ্য দেখাইনি। কী দেখতে চান?'],
        'no_price_match' => ['No product is priced within that range. Try a higher budget.', 'এই দামের মধ্যে কোনো পণ্য নেই। বাজেট একটু বাড়িয়ে দেখুন।'],
        'okay_no' => ['Okay, I will not show anything. Tell me if you want to look at something else.', 'ঠিক আছে, কিছু দেখাচ্ছি না। অন্য কিছু দেখতে চাইলে বলুন।'],
        'what_show' => ['What would you like to see? A product name, a type of product, or a budget like "under 1000" works.', 'কী দেখতে চান? পণ্যের নাম, ধরন বা বাজেট (যেমন "১০০০ টাকার মধ্যে") লিখুন।'],
        'why' => ['Why these: :facts.', 'কেন এগুলো: :facts।'],
        'why_stock' => ['all are in stock', 'সবই স্টকে আছে'],
        'why_max' => ['priced within ৳:max', '৳:max-এর মধ্যে দাম'],
        'why_min' => ['priced from ৳:min', '৳:min থেকে শুরু'],
        'why_in' => ['in the :name category', ':name ক্যাটাগরির'],
        'why_brand' => ['brand :name', 'ব্র্যান্ড :name'],
        'why_sorted' => ['listed from lowest to highest price (৳:low to ৳:high)', 'কম থেকে বেশি দামের ক্রমে (৳:low থেকে ৳:high)'],
        'recipient_note' => ["I can't know what your :who likes, so I have only matched your budget and stock. Tell me a type of product (a watch, a toy...) and I will narrow it down.", 'আপনার :who-র কী পছন্দ তা আমি জানি না, তাই শুধু বাজেট ও স্টক মিলিয়েছি। কী ধরনের পণ্য (ঘড়ি, খেলনা...) চান বললে আরও বেছে দিতে পারব।'],
        'price_order' => ['Of the ones I showed: cheapest is :low (৳:lowprice), most expensive is :high (৳:highprice), a difference of ৳:diff.', 'দেখানোগুলোর মধ্যে: সবচেয়ে কম দাম :low (৳:lowprice), সবচেয়ে বেশি :high (৳:highprice), পার্থক্য ৳:diff।'],
        'discount_flash' => [':name is on flash sale: ৳:sale instead of ৳:price.', ':name এখন ফ্ল্যাশ সেলে: ৳:price-এর বদলে ৳:sale।'],
        'discount_none' => ['I do not see a discount on :name right now.', 'এই মুহূর্তে :name-এ কোনো ছাড় দেখছি না।'],
        'colour_only' => ['(showing :colour options only)', '(শুধু :colour অপশন দেখাচ্ছি)'],
        'compare_head' => ['Which one suits you depends on what you need. This is how the listings differ:', 'কোনটি আপনার জন্য ঠিক তা আপনার প্রয়োজনের ওপর নির্ভর করে। তালিকায় যে পার্থক্যগুলো আছে:'],
        'compare_same' => ['The listings show no other differences to compare.', 'তালিকায় তুলনা করার মতো আর কোনো পার্থক্য নেই।'],
        'compare_price' => ['Price', 'দাম'],
        'compare_stock' => ['Stock', 'স্টক'],
        'compare_not_listed' => ['not listed', 'তালিকায় নেই'],
        'compare_which' => ['Which two products do you want to compare? Reply with their names, for example "compare A and B". Recently viewed:', 'কোন দুটি পণ্য তুলনা করবেন? নাম লিখুন, যেমন "compare A and B"। সম্প্রতি দেখা:'],
        'base_is_this' => ['This is already the standard one:', 'এটিই সাধারণ মডেল:'],
        'options_only' => ['(showing :options only)', '(শুধু :options দেখাচ্ছি)'],
        'option_missing' => [':options is not available for this product. These are the options it comes in:', ':options এই পণ্যে নেই। যে অপশনগুলো আছে:'],
        'found_more' => ['Sure! Here are some more options:', 'অবশ্যই! আরও কিছু অপশন দেখাচ্ছি:'],
        'found_budget' => ['Sure! Here are some :what options within ৳:budget:', 'অবশ্যই! :budget টাকার মধ্যে কিছু :what অপশন দেখাচ্ছি:'],
        'found_budget_plain' => ['Sure! Here are some options within ৳:budget:', 'অবশ্যই! :budget টাকার মধ্যে কিছু অপশন দেখাচ্ছি:'],
        'no_products' => ["I couldn't find a matching product. Try another name, or ask to see the categories.", 'মিল আছে এমন কোনো পণ্য পাইনি। অন্য নাম লিখুন, অথবা ক্যাটাগরি দেখতে চান বলুন। (পণ্যের নাম ইংরেজিতে লিখলে ভালো ফল পাবেন।)'],
        'which' => ['Which one do you mean? Reply with the name or number.', 'কোনটি বোঝাচ্ছেন? নাম বা নম্বর লিখুন।'],
        'which_product' => ['Which product? Please tell me its name.', 'কোন পণ্য? নামটি লিখুন।'],
        'which_option' => [':name comes in these options. Which one?', ':name এই অপশনগুলোতে আছে। কোনটি নেবেন?'],
        'in_stock' => ['Available', 'স্টকে আছে'],
        'out_of_stock' => ['Out of stock', 'স্টকে নেই'],
        'flash' => ['flash sale', 'ফ্ল্যাশ সেল'],
        'compare_need' => ['Tell me the two products to compare, for example "compare A and B".', 'তুলনা করতে দুটি পণ্যের নাম লিখুন, যেমন "compare A and B"।'],
        'no_description' => ['No further description has been published for this product.', 'এই পণ্যের আর কোনো বিবরণ দেওয়া নেই।'],
        'suggest_picks' => ["I can't judge personal taste, but here are products you could choose from:", 'ব্যক্তিগত পছন্দ আমি বিচার করতে পারি না, তবে এই পণ্যগুলো দেখতে পারেন:'],
        'suggest_more' => ['Tell me a budget (for example "under 500") or a type of product and I will narrow it down.', 'বাজেট (যেমন "৫০০ টাকার মধ্যে") বা কী ধরনের পণ্য চান বলুন, আমি বেছে দেব।'],
        'suggest_none' => ['Nothing in stock fits that. Try a higher budget or another kind of product.', 'এই শর্তে স্টকে কিছু নেই। বাজেট একটু বাড়ান বা অন্য ধরনের পণ্য বলুন।'],
        'browse_head' => ['Here are some products available right now:', 'এখন যেসব পণ্য পাওয়া যাচ্ছে তার কিছু:'],
        'browse_hint' => ['Want to narrow it down? Ask for the categories, name a type of product, or tell me a budget.', 'আরও বেছে নিতে চান? ক্যাটাগরি দেখতে বলুন, কোন ধরনের পণ্য চান বলুন, অথবা বাজেট জানান।'],
        'spec_value' => [':name: :lines', ':name: :lines'],
        'spec_compare' => ['What the listings say about :key:', 'লিস্টিংগুলো :key সম্পর্কে যা বলে:'],
        'category_feature_none' => ['I could not find a product in :category whose listing mentions :what, so I will not suggest something unrelated.', ':category-এর কোনো পণ্যের বিবরণে :what উল্লেখ পাইনি, তাই অপ্রাসঙ্গিক কিছু দেখাচ্ছি না।'],
        'category_feature_none_budget' => ['I could not find a product in :category whose listing mentions :what within that budget.', 'ওই বাজেটে :category-এর কোনো পণ্যের বিবরণে :what উল্লেখ পাইনি।'],
        'spec_unspecified' => ['not specified in the listing', 'লিস্টিংয়ে উল্লেখ নেই'],
        'spec_top' => ['Of these listings, :name has the highest :key (:value).', 'এই লিস্টিংগুলোর মধ্যে :key সবচেয়ে বেশি :name-এ (:value)।'],
        'spec_low' => ['Of these listings, :name has the lowest :key (:value).', 'এই লিস্টিংগুলোর মধ্যে :key সবচেয়ে কম :name-এ (:value)।'],
        'spec_out_note' => ['That one is currently out of stock.', 'এটি এখন স্টকে নেই।'],
        'reviews_none' => [':name has no reviews yet.', ':name-এর এখনো কোনো রিভিউ নেই।'],
        'reviews_head' => [':name: rated :rating out of 5 from :count review(s).', ':name: :count টি রিভিউতে ৫-এর মধ্যে :rating।'],
        'related_none' => ['I have nothing similar to show right now.', 'এই মুহূর্তে একই রকম কিছু নেই।'],
        'related_head' => ['Similar to :name:', ':name-এর মতো আরও:'],
        'categories' => ['Our categories:', 'আমাদের ক্যাটাগরি:'],
        'brands' => ['Our brands:', 'আমাদের ব্র্যান্ড:'],
        'none' => ['There is nothing to show for that right now.', 'এই মুহূর্তে দেখানোর মতো কিছু নেই।'],
        'contact_phone' => ['Our phone number is :value.', 'আমাদের ফোন নম্বর :value।'],
        'contact_email' => ['Our email address is :value.', 'আমাদের ইমেইল :value।'],
        'contact_address' => ['Our address: :value.', 'আমাদের ঠিকানা: :value।'],
        'contact_hours' => ['Our support hours: :value.', 'আমাদের সাপোর্টের সময়: :value।'],
        'contact_legal' => ['Our registered business name is :value.', 'আমাদের নিবন্ধিত ব্যবসার নাম :value।'],
        'contact_licence' => ['Our trade licence number is :value.', 'আমাদের ট্রেড লাইসেন্স নম্বর :value।'],
        'contact_withheld' => ['I can\'t share that detail in chat. You can ask our team here:', 'এই তথ্যটি আমি চ্যাটে জানাতে পারি না। আমাদের টিমকে এখানে জিজ্ঞাসা করুন:'],
        'contact_lead' => ['You can reach us like this:', 'আমাদের সাথে এভাবে যোগাযোগ করতে পারেন:'],
        'about_intro' => ['From our About page:', 'আমাদের About পেজ থেকে:'],
        'about_none' => ['Our About page has no details I can quote yet.', 'আমাদের About পেজে এখনো উদ্ধৃত করার মতো তথ্য নেই।'],
        'about_link' => ['Read more on [About us](:url).', 'আরও জানুন [আমাদের সম্পর্কে](:url) পেজে।'],
        'return_conflict' => ['Our published Return Policy says :page, but the rule applied when a return request is submitted is :days days after delivery. These do not match, so I cannot confirm whether a return would be accepted. Please confirm with our team before relying on either.', 'আমাদের প্রকাশিত রিটার্ন নীতিতে লেখা আছে :page, কিন্তু রিটার্নের অনুরোধ জমা দেওয়ার সময় ডেলিভারির :days দিন প্রযোজ্য হয়। দুটি মেলে না, তাই রিটার্ন গ্রহণ হবে কি না আমি নিশ্চিত করতে পারছি না। কোনোটির ওপর নির্ভর করার আগে আমাদের টিমের সাথে নিশ্চিত হয়ে নিন।'],
        'discount_compare' => [':name: original price ৳:original, now ৳:price. You save ৳:amount (:percent% off).', ':name: আগের দাম ৳:original, এখন ৳:price। আপনি ৳:amount সাশ্রয় করছেন (:percent% ছাড়)।'],
        'free_yes' => [':name is marked free delivery:min. Delivery is free only when every item in your order qualifies, or when the order reaches the free-delivery amount. Checkout shows the final charge.', ':name ফ্রি ডেলিভারি হিসেবে চিহ্নিত:min। অর্ডারের সব পণ্য যোগ্য হলে, অথবা অর্ডার ফ্রি-ডেলিভারির পরিমাণে পৌঁছালে তবেই ডেলিভারি ফ্রি। চেকআউটে চূড়ান্ত চার্জ দেখা যাবে।'],
        'free_min' => [' when you buy :n or more', ' (:n বা তার বেশি কিনলে)'],
        'free_no' => [':name is not marked free delivery.', ':name ফ্রি ডেলিভারি হিসেবে চিহ্নিত নয়।'],
        'free_list' => ['Products marked free delivery:', 'ফ্রি ডেলিভারি চিহ্নিত পণ্য:'],
        'free_list_none' => ['No product is marked free delivery right now.', 'এই মুহূর্তে কোনো পণ্য ফ্রি ডেলিভারি হিসেবে চিহ্নিত নেই।'],
        'free_rule' => ['Delivery is free only when every item in your order qualifies, or when the order reaches the free-delivery amount. Checkout shows the final charge.', 'অর্ডারের সব পণ্য যোগ্য হলে, অথবা অর্ডার ফ্রি-ডেলিভারির পরিমাণে পৌঁছালে তবেই ডেলিভারি ফ্রি। চেকআউটে চূড়ান্ত চার্জ দেখা যাবে।'],
        'flash_end' => [':name: flash sale price ৳:sale, ends :when (:left left).', ':name: ফ্ল্যাশ সেলের দাম ৳:sale, শেষ হবে :when (বাকি :left)।'],
        'flash_end_none' => ['There is no active flash sale on :name right now.', 'এই মুহূর্তে :name-এ কোনো ফ্ল্যাশ সেল চলছে না।'],
        'flash_end_all' => ['Active flash sales:', 'চলমান ফ্ল্যাশ সেল:'],
        'flash_end_line' => [':name: ends :when (:left left)', ':name: শেষ হবে :when (বাকি :left)'],
        'no_offers' => ['There are no active offers right now.', 'এই মুহূর্তে কোনো অফার চলছে না।'],
        'offers' => ['Current offers:', 'চলমান অফার:'],
        'bundle' => ['Bundle', 'বান্ডেল'],
        'free_delivery' => ['free delivery', 'ফ্রি ডেলিভারি'],
        'blog_none' => ['I found no blog article about that.', 'এ বিষয়ে কোনো ব্লগ পাইনি।'],

        'ship_one' => ['Delivery to :district costs ৳:cost.', ':district-এ ডেলিভারি চার্জ ৳:cost।'],
        'ship_outside_dhaka' => ['Delivery outside Dhaka City costs ৳:cost.', 'ঢাকা সিটির বাইরে ডেলিভারি চার্জ ৳:cost।'],
        'ship_inside_dhaka' => ['Delivery inside Dhaka City costs ৳:cost.', 'ঢাকা সিটির ভিতরে ডেলিভারি চার্জ ৳:cost।'],
        'ship_both' => ["Delivery charge:\n- Inside Dhaka City: ৳:inside\n- Elsewhere: ৳:outside", "ডেলিভারি চার্জ:\n- ঢাকা সিটির ভিতরে: ৳:inside\n- অন্য জায়গায়: ৳:outside"],
        'ship_free' => ['Orders of ৳:amount or more are delivered free. Checkout shows the exact charge for your cart.', '৳:amount বা তার বেশি অর্ডারে ডেলিভারি ফ্রি। আপনার কার্টের সঠিক চার্জ চেকআউটে দেখা যাবে।'],
        'ship_free_none' => ['I do not have a free-delivery offer on record. Checkout shows the exact charge for your cart.', 'ফ্রি ডেলিভারির কোনো অফার আমার কাছে নেই। আপনার কার্টের সঠিক চার্জ চেকআউটে দেখা যাবে।'],
        'ship_note' => ['Checkout shows the exact charge for your cart.', 'আপনার কার্টের সঠিক চার্জ চেকআউটে দেখা যাবে।'],
        'password_help' => ["To reset a forgotten password, open [Forgot password](:url) and enter your email: we send a reset link. I can't see or change passwords.", 'পাসওয়ার্ড ভুলে গেলে [পাসওয়ার্ড ভুলে গেছি](:url) পেজে আপনার ইমেইল দিন: আমরা রিসেট লিংক পাঠাব। আমি পাসওয়ার্ড দেখতে বা বদলাতে পারি না।'],
        'handoff_offer' => ["I'm having trouble with this one. Our team can help you directly, and nothing is sent until you write to them yourself:", 'এটা বুঝতে আমার সমস্যা হচ্ছে। আমাদের টিম সরাসরি সাহায্য করতে পারবে; আপনি নিজে লিখে না পাঠানো পর্যন্ত কিছুই পাঠানো হয় না:'],
        'brand_of' => [':product is by :brand.', ':product :brand ব্র্যান্ডের।'],
        'brand_none' => ["I don't have a brand listed for :product.", ':product-এর কোনো ব্র্যান্ড তালিকাভুক্ত নেই।'],
        'ship_time' => ["I don't have delivery-time information. See the [shipping policy](:url).", 'ডেলিভারিতে কত সময় লাগবে সে তথ্য আমার কাছে নেই। [শিপিং পলিসি](:url) দেখুন।'],
        'payment' => ['You can pay with cash on delivery:mobile. The checkout page shows the options available for your order.', 'ক্যাশ অন ডেলিভারিতে পেমেন্ট করতে পারবেন:mobile। আপনার অর্ডারের জন্য কী কী অপশন আছে তা চেকআউট পেজে দেখা যাবে।'],
        'payment_mobile' => [', or by bKash/Nagad transfer', ', অথবা বিকাশ/নগদে'],
        'payment_mobile_down' => [' (bKash/Nagad is temporarily unavailable)', ' (বিকাশ/নগদ সাময়িকভাবে বন্ধ)'],
        'policy_link' => ['Read the full [:title](:url).', 'সম্পূর্ণ [:title](:url) পড়ুন।'],
        'policy_english' => ['Our policy is written in English. Please read it here: [:title](:url).', 'আমাদের এই নীতিমালা ইংরেজিতে লেখা। এখানে পড়ুন: [:title](:url)।'],
        'policy_missing' => ['That policy has not been published yet. Please contact us.', 'এই নীতিমালা এখনো প্রকাশ করা হয়নি। আমাদের সাথে যোগাযোগ করুন।'],
        'return_window' => ['Returns can be requested within :days days after delivery.', 'ডেলিভারির :days দিনের মধ্যে রিটার্নের অনুরোধ করা যায়।'],
        'guest_checkout_on' => ["Yes, you can order without an account: add products to your [cart](:cart), go to [checkout](:checkout) and enter your details. I can't place the order for you.", 'হ্যাঁ, অ্যাকাউন্ট ছাড়াই অর্ডার করা যায়: পণ্য [কার্টে](:cart) যোগ করে [চেকআউটে](:checkout) গিয়ে আপনার তথ্য দিন। আমি আপনার হয়ে অর্ডার দিতে পারি না।'],
        'guest_checkout_off' => ['You need to be signed in to order. [Log in](:login) or create an account, then add products to your [cart](:cart) and go to [checkout](:checkout).', 'অর্ডার করতে সাইন ইন করতে হবে। [লগ ইন](:login) করুন বা অ্যাকাউন্ট খুলুন, তারপর পণ্য [কার্টে](:cart) যোগ করে [চেকআউটে](:checkout) যান।'],
        'checkout' => ["To order: add products to your [cart](:cart), then go to [checkout](:checkout), enter your address and choose how to pay. I can't place the order for you.", 'অর্ডার করতে: পণ্য [কার্টে](:cart) যোগ করুন, তারপর [চেকআউটে](:checkout) গিয়ে ঠিকানা দিন ও পেমেন্ট পদ্ধতি বেছে নিন। আমি আপনার হয়ে অর্ডার দিতে পারি না।'],
        'human' => ["I'm an automated assistant and can't transfer this chat to a person. Our team can help you here:", 'আমি স্বয়ংক্রিয় সহকারী, এই চ্যাট কোনো মানুষের কাছে ট্রান্সফার করতে পারি না। আমাদের টিম এখানে সাহায্য করবে:'],
        'store_info' => ["I don't have that information. Our team can tell you here:", 'এই তথ্যটি আমার কাছে নেই। আমাদের টিম এখানে জানাবে:'],
        'contact_page' => ['Contact page', 'যোগাযোগ পেজ'],

        'order_need_number' => ['Please send your order number (it looks like ORD-20260101-AB12CD).', 'আপনার অর্ডার নম্বরটি পাঠান (যেমন ORD-20260101-AB12CD)।'],
        'order_need_contact' => ['Now send the mobile number used for that order.', 'এবার ওই অর্ডারে দেওয়া মোবাইল নম্বরটি পাঠান।'],
        'order_not_found' => ["I couldn't find an order with those details. Please check them.", 'এই তথ্যে কোনো অর্ডার পাইনি। অনুগ্রহ করে মিলিয়ে দেখুন।'],
        'order' => ["Order :number\n- Status: :status\n- Payment: :payment\n- Placed: :date\n- Total: ৳:total\n- Items: :items", "অর্ডার :number\n- অবস্থা: :status\n- পেমেন্ট: :payment\n- তারিখ: :date\n- মোট: ৳:total\n- পণ্য: :items"],
        'order_courier' => ['- Courier: :courier', '- কুরিয়ার: :courier'],
        'order_return' => ['- Return request: :status', '- রিটার্ন অনুরোধ: :status'],
        'orders_head' => ['Your recent orders:', 'আপনার সাম্প্রতিক অর্ডার:'],
        'orders_none' => ['You have no orders yet.', 'আপনার এখনো কোনো অর্ডার নেই।'],

        'cancel_confirm' => ['Do you want to cancel order :number (৳:total)? Reply **yes** to confirm or **no** to keep it.', 'আপনি কি :number অর্ডারটি (৳:total) বাতিল করতে চান? নিশ্চিত করতে **হ্যাঁ** লিখুন, না চাইলে **না**।'],
        'cancel_done' => ['Order :number has been cancelled.', ':number অর্ডারটি বাতিল করা হয়েছে।'],
        'cancel_not_pending' => ['Order :number is :status, so it can no longer be cancelled here. Please contact us.', ':number অর্ডারটি এখন :status, তাই এখান থেকে বাতিল করা যাবে না। আমাদের সাথে যোগাযোগ করুন।'],
        'cancel_refused' => ['Order :number was not cancelled. It may already be with the courier. Please contact us.', ':number অর্ডারটি বাতিল হয়নি। সম্ভবত এটি কুরিয়ারে চলে গেছে। আমাদের সাথে যোগাযোগ করুন।'],
        'return_reason' => ['Why do you want to return it? Please write a short reason.', 'কেন ফেরত দিতে চান? সংক্ষেপে কারণটি লিখুন।'],
        'return_confirm' => ["Return request for order :number:\n:items\nReason: :reason\nReply **yes** to submit or **no** to stop.", ":number অর্ডারের রিটার্ন অনুরোধ:\n:items\nকারণ: :reason\nজমা দিতে **হ্যাঁ** লিখুন, না চাইলে **না**।"],
        'return_done' => ['Your return request for order :number has been submitted. We will review it.', ':number অর্ডারের রিটার্ন অনুরোধ জমা হয়েছে। আমরা যাচাই করে জানাব।'],
        'return_not_delivered' => ['Only delivered orders can be returned, within :days days of delivery. Order :number is not eligible.', 'শুধু ডেলিভারি হওয়া অর্ডার :days দিনের মধ্যে ফেরত দেওয়া যায়। :number অর্ডারটি যোগ্য নয়।'],
        'return_nothing' => ['There is nothing left to return on order :number.', ':number অর্ডারে ফেরত দেওয়ার মতো আর কিছু নেই।'],
        'return_failed' => ['The return request was not submitted. Please contact us.', 'রিটার্ন অনুরোধ জমা হয়নি। আমাদের সাথে যোগাযোগ করুন।'],
        'action_dropped' => ["Okay, I haven't changed anything.", 'ঠিক আছে, কিছুই পরিবর্তন করা হয়নি।'],
        'nothing_pending' => ['There is nothing waiting for your confirmation.', 'নিশ্চিত করার মতো কোনো কাজ অপেক্ষায় নেই।'],

        'added' => ['Added :quantity × :name to your cart.', ':quantity × :name কার্টে যোগ করা হয়েছে।'],
        'cart_updated' => [':name is now :quantity in your cart.', 'কার্টে :name এখন :quantity টি।'],
        'cart_removed' => [':name was removed from your cart.', ':name কার্ট থেকে সরানো হয়েছে।'],
        'cart_empty' => ['Your cart is empty.', 'আপনার কার্ট খালি।'],
        'cart_head' => ['Your cart:', 'আপনার কার্ট:'],
        'cart_total' => ['Subtotal: ৳:subtotal', 'সাবটোটাল: ৳:subtotal'],
        'cart_links' => ['[View cart](:cart) · [Checkout](:checkout)', '[কার্ট দেখুন](:cart) · [চেকআউট](:checkout)'],
        'cart_no_change' => ['Your cart was not changed.', 'কার্টে কোনো পরিবর্তন হয়নি।'],
        'cart_not_in' => [':name is not in your cart.', ':name আপনার কার্টে নেই।'],
        'cart_several' => [':name is in your cart in more than one option. Please change it on the [cart page](:cart).', ':name একাধিক অপশনে কার্টে আছে। [কার্ট পেজ](:cart) থেকে পরিবর্তন করুন।'],
        'cart_bundle' => [':name is part of a bundle. Please change it on the [cart page](:cart).', ':name একটি বান্ডেলের অংশ। [কার্ট পেজ](:cart) থেকে পরিবর্তন করুন।'],
        'sold_out' => [':name is out of stock, so I did not add it.', ':name স্টকে নেই, তাই যোগ করিনি।'],
        'not_enough' => ["There isn't enough stock of :name for that quantity (you already have :have in your cart), so I did not change it.", ':name এর স্টকে এই পরিমাণ নেই (আপনার কার্টে আছে :have টি), তাই পরিবর্তন করিনি।'],
        'max_quantity' => ['I can handle at most :max of one product. For more, please use the cart page.', 'একটি পণ্য সর্বোচ্চ :max টি পর্যন্ত আমি যোগ করতে পারি। বেশি লাগলে কার্ট পেজ ব্যবহার করুন।'],
        'coupon_need' => ['Please send the coupon code.', 'কুপন কোডটি পাঠান।'],
        'coupon_totals' => ['Discount: ৳:discount. Cart total: ৳:total (delivery is added at checkout).', 'ছাড়: ৳:discount। কার্ট মোট: ৳:total (ডেলিভারি চার্জ চেকআউটে যোগ হবে)।'],
        'coupon_applied' => ['Coupon :code applied.', ':code কুপনটি যুক্ত হয়েছে।'],
        'coupon_removed' => ['Coupon removed.', 'কুপন সরানো হয়েছে।'],
        'coupon_none' => ['No coupon is applied.', 'কোনো কুপন যুক্ত নেই।'],
        'coupon_invalid' => ['That coupon code is not valid.', 'কুপন কোডটি সঠিক নয়।'],
        'coupon_unavailable' => ["This coupon isn't available.", 'এই কুপনটি এখন ব্যবহার করা যাচ্ছে না।'],
        'coupon_minimum' => ['This coupon needs a minimum order of ৳:amount.', 'এই কুপনের জন্য কমপক্ষে ৳:amount-এর অর্ডার লাগবে।'],
        'coupon_used' => ['You have already used this coupon the maximum number of times.', 'এই কুপনটি আপনি সর্বোচ্চ বার ব্যবহার করে ফেলেছেন।'],
        'coupon_not_applicable' => ["This coupon doesn't apply to the items in your cart.", 'এই কুপনটি আপনার কার্টের পণ্যে প্রযোজ্য নয়।'],
        'wishlist_added' => [':name was added to your wishlist.', ':name উইশলিস্টে যোগ হয়েছে।'],
        'wishlist_removed' => [':name was removed from your wishlist.', ':name উইশলিস্ট থেকে সরানো হয়েছে।'],
        'wishlist_not_in' => [':name is not on your wishlist.', ':name আপনার উইশলিস্টে নেই।'],
        'wishlist_empty' => ['Your wishlist is empty.', 'আপনার উইশলিস্ট খালি।'],
        'wishlist_head' => ['Your wishlist:', 'আপনার উইশলিস্ট:'],
        'account' => ["Loyalty points: :points\nReferral code: :code", "লয়্যালটি পয়েন্ট: :points\nরেফারেল কোড: :code"],
        'addresses_none' => ['You have no saved addresses.', 'আপনার কোনো সংরক্ষিত ঠিকানা নেই।'],
        'addresses_head' => ['Your saved addresses:', 'আপনার সংরক্ষিত ঠিকানা:'],
        'bonus_done' => ["Today's login bonus was added to your points.", 'আজকের লগইন বোনাস আপনার পয়েন্টে যোগ হয়েছে।'],
        'bonus_not' => ["I couldn't add the bonus. You may have already claimed it today.", 'বোনাস যোগ করা যায়নি। সম্ভবত আজ আপনি এটি আগেই নিয়েছেন।'],
    ];

    /** @var array<string, string> Order, payment and return statuses in Bengali. */
    private const STATUS_BN = [
        'pending' => 'অপেক্ষমাণ', 'processing' => 'প্রস্তুত হচ্ছে', 'shipped' => 'পাঠানো হয়েছে', 'delivered' => 'ডেলিভারি হয়েছে',
        'cancelled' => 'বাতিল', 'refunded' => 'টাকা ফেরত দেওয়া হয়েছে', 'unpaid' => 'বাকি', 'paid' => 'পরিশোধিত',
        'failed' => 'ব্যর্থ', 'approved' => 'অনুমোদিত', 'rejected' => 'প্রত্যাখ্যাত',
    ];

    /** @var array<string, list<array{0: string, 1: string}>> Other wordings, used when a sentence repeats. */
    private const VARIANTS = [
        'greeting' => [['Hello again! What are you looking for?', 'আবার স্বাগতম! কী খুঁজছেন?']],
        'found_more' => [['Here you go, a few more options:', 'এই নিন, আরও কিছু অপশন:']],
        'thanks' => [['Happy to help!', 'সাহায্য করতে পেরে ভালো লাগলো!']],
        'not_understood' => [[
            'I still did not get that. Try a short message like a product name, "gift under 1000" or "delivery charge".',
            'এবারও বুঝতে পারিনি। ছোট করে লিখুন, যেমন পণ্যের নাম, "১০০০ টাকার মধ্যে উপহার" বা "ডেলিভারি চার্জ"।',
        ]],
    ];

    /** @param  array<string, string|int>  $values */
    public function get(string $key, string $language, array $values = [], int $used = 0): string
    {
        if ($language === InternalAiLanguage::BL && isset(InternalAiBanglish::TEXT[$key])) {
            $wordings = [InternalAiBanglish::TEXT[$key], ...(InternalAiBanglish::VARIANTS[$key] ?? [])];
            $text = $wordings[min($used, count($wordings) - 1)];
        } else {
            $wordings = [self::TEXT[$key], ...(self::VARIANTS[$key] ?? [])];
            // The session counts a sentence after it is sent.
            $text = $wordings[min($used, count($wordings) - 1)][$language === InternalAiLanguage::BN ? 1 : 0];
        }

        $replace = [];

        foreach ($values as $name => $value) {
            $replace[':'.$name] = (string) $value;
        }

        return strtr($text, $replace);
    }

    public function status(string $status, string $language): string
    {
        return $language === InternalAiLanguage::BN ? (self::STATUS_BN[$status] ?? $status) : $status;
    }

    public function money(float $amount): string
    {
        return number_format($amount, floor($amount) === $amount ? 0 : 2);
    }
}
