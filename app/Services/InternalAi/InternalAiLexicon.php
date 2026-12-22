<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

/**
 * Built-in vocabulary of the understanding layer: different ways of saying
 * the same thing, mapped to the word the intent patterns know. Used only to
 * understand questions, never to decide what a command changes.
 */
class InternalAiLexicon
{
    /** @var array<string, list<string>> canonical => other ways of writing it */
    public const SYNONYMS = [
        'watch' => ['wristwatch', 'হাতঘড়ি', 'ঘড়ি', 'ঘড়িটা', 'ঘড়িটার', 'ঘড়ির', 'ghori', 'ghorir'],
        'gift' => ['present', 'উপহার', 'গিফট', 'upohar'],
        'price' => ['dam', 'daam', 'দাম', 'দামটা', 'মূল্য', 'rate'],
        'good' => ['valo', 'bhalo', 'vhalo', 'ভালো', 'ভাল', 'nice', 'sundor', 'সুন্দর'],
        'show' => ['dekhao', 'dekhan', 'dekhaw', 'dekhaben', 'dekhte', 'dakhao', 'dakhan', 'dekao', 'dekan', 'dekhate', 'dekhaite', 'দেখাতে', 'দেখাও', 'দেখান', 'দেখাবেন', 'দেখতে'],
        'want' => ['chai', 'chay', 'chacchi', 'lagbe', 'need', 'চাই', 'চাচ্ছি', 'লাগবে', 'নিব', 'নিবো', 'nibo'],
        'it' => ['eta', 'ota', 'eita', 'oita', 'etar', 'otar', 'eitar', 'setar', 'seta', 'etir', 'এটা', 'ওটা', 'সেটা', 'এটার', 'ওটার', 'সেটার', 'এটি', 'এটির'],
        'expensive' => ['costly', 'pricey', 'dami', 'দামি', 'দামী', 'expensive'],
        'more' => ['aro', 'arro', 'আরো', 'আরও', 'another'],
        'cheap' => ['cheaper', 'cheapest', 'affordable', 'sasta', 'sosta', 'সস্তা', 'সস্তায়', 'inexpensive'],
        'buy' => ['purchase', 'kinbo', 'kinte', 'কিনতে', 'কিনব', 'কিনবো'],
        'hello' => ['hlw', 'helo', 'hy', 'hlo'],
        'thanks' => ['tnx', 'thx', 'thanx', 'tks'],
        'delivery' => ['dlvry', 'delivary', 'delivry', 'ডেলিভারী'],
    ];

    /** @var array<string, string> phrase => canonical, applied before single words */
    public const PHRASES = [
        'budget friendly' => 'cheap', 'low price' => 'cheap', 'kom dami' => 'cheap', 'kom damer' => 'cheap', 'kom dame' => 'cheap',
        'কম দামের' => 'cheap', 'কম দামি' => 'cheap', 'কম দামে' => 'cheap', 'wrist watch' => 'watch', 'হাত ঘড়ি' => 'watch',
        'টি-শার্ট' => 't-shirt', 'টি শার্ট' => 't-shirt', 'টিশার্ট' => 't-shirt',
    ];

    /** Bengali spellings of districts, plus the older English ones. */
    public const DISTRICT_ALIASES = [
        'ঢাকা' => 'Dhaka', 'চট্টগ্রাম' => 'Chattogram', 'chittagong' => 'Chattogram', 'সিলেট' => 'Sylhet', 'রাজশাহী' => 'Rajshahi',
        'খুলনা' => 'Khulna', 'বরিশাল' => 'Barishal', 'barisal' => 'Barishal', 'রংপুর' => 'Rangpur', 'ময়মনসিংহ' => 'Mymensingh',
        'কুমিল্লা' => 'Cumilla', 'comilla' => 'Cumilla', 'গাজীপুর' => 'Gazipur', 'নারায়ণগঞ্জ' => 'Narayanganj', 'বগুড়া' => 'Bogura',
        'bogra' => 'Bogura', 'যশোর' => 'Jashore', 'jessore' => 'Jashore', 'কক্সবাজার' => "Cox's Bazar", 'নোয়াখালী' => 'Noakhali',
        'ফেনী' => 'Feni', 'দিনাজপুর' => 'Dinajpur', 'পাবনা' => 'Pabna', 'কুষ্টিয়া' => 'Kushtia', 'ফরিদপুর' => 'Faridpur',
        'টাঙ্গাইল' => 'Tangail',
    ];

    /**
     * Who a gift is for: role => [English pattern, Banglish pattern, Bengali pattern, Bengali name, Banglish name].
     * Only the role is kept, never a name, and nothing is inferred about taste.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: string}>
     */
    public const RECIPIENTS = [
        'brother' => ['brother|bro', 'bhai|bhaiya|bhaiyer|bhaier', 'ভাই|ভাইয়া', 'ভাই', 'bhai'],
        'sister' => ['sister|sis', 'bon|bonu|bonner|boner|apu|apur', 'বোন|আপু', 'বোন', 'bon'],
        'mother' => ['mother|mom|mum|mama', 'ma|amma|mayer', 'মা|আম্মু|মায়ের', 'মা', 'ma'],
        'father' => ['father|dad|papa', 'baba|abbu|abba|babar', 'বাবা|আব্বু|বাবার', 'বাবা', 'baba'],
        'wife' => ['wife', 'bou|stri|biye', 'বউ|স্ত্রী|বৌ', 'স্ত্রী', 'stri'],
        'husband' => ['husband', 'shami|swami|bor', 'স্বামী|হাজব্যান্ড', 'স্বামী', 'shami'],
        'friend' => ['friend|buddy', 'bondhu|bondhur|dost', 'বন্ধু|দোস্ত', 'বন্ধু', 'bondhu'],
        'son' => ['son', 'chele|cheler', 'ছেলে|ছেলের', 'ছেলে', 'chele'],
        'daughter' => ['daughter', 'meye|meyer', 'মেয়ে|মেয়ের', 'মেয়ে', 'meye'],
        'child' => ['child|kid|baby', 'baccha|bachar|shishu', 'বাচ্চা|শিশু|বাচ্চার', 'বাচ্চা', 'baccha'],
        'girlfriend' => ['girlfriend|gf', 'girlfriend|gf', 'গার্লফ্রেন্ড', 'গার্লফ্রেন্ড', 'girlfriend'],
        'boyfriend' => ['boyfriend|bf', 'boyfriend|bf', 'বয়ফ্রেন্ড', 'বয়ফ্রেন্ড', 'boyfriend'],
        'boss' => ['boss|manager', 'boss|manager', 'বস|ম্যানেজার', 'বস', 'boss'],
        'teacher' => ['teacher', 'sir|madam|teacher', 'শিক্ষক|টিচার', 'শিক্ষক', 'teacher'],
        'colleague' => ['colleague|coworker', 'colleague', 'কলিগ|সহকর্মী', 'কলিগ', 'colleague'],
    ];

    /** Words a typo may be corrected to, besides the words in the catalogue. */
    public const SHOP_WORDS = [
        'delivery', 'charge', 'price', 'order', 'cancel', 'return', 'refund', 'policy', 'coupon', 'offer', 'discount', 'payment',
        'watch', 'gift', 'stock', 'available', 'compare', 'recommend', 'suggest', 'review', 'category', 'brand', 'cart', 'wishlist',
        'details', 'shipping', 'warranty', 'track', 'status', 'product', 'budget', 'under', 'show', 'cheap', 'color', 'size',
    ];

    /**
     * Words a request depends on that a product list does not contain: gift recipients and the words
     * around a delivery question. A misspelling of one ("moher", "delivry") is read as that word; the
     * same one-edit, unique-closest rule applies as for the shop's own words.
     */
    public const REQUEST_WORDS = [
        'mother', 'father', 'brother', 'sister', 'husband', 'friend', 'daughter', 'children', 'teacher', 'outside', 'inside', 'within',
        'wireless', 'bluetooth', 'customer', 'tracking', 'methods', 'method', 'dhaka', 'payment', 'cash', 'bkash', 'nagad',
        'refund', 'exchange', 'replace', 'replacement', 'invoice', 'receipt', 'address', 'phone', 'mobile', 'number', 'please',
        'show', 'find', 'display', 'search', 'hello', 'thanks', 'orders', 'products', 'cheapest', 'expensive', 'battery', 'warranty', 'guarantee', 'discount', 'checkout', 'delivered', 'shipped', 'pending',
    ];

    /** Ordinary words that are never "corrected" into a shop word. */
    public const REAL_WORDS = [
        'while', 'whole', 'whilst',
        'match', 'catch', 'patch', 'which', 'water', 'waste', 'what', 'that', 'this', 'with', 'want', 'went', 'were', 'where', 'when',
        'then', 'than', 'them', 'they', 'there', 'here', 'have', 'some', 'same', 'sale', 'sell', 'send', 'sent', 'best', 'last',
        'list', 'like', 'live', 'love', 'more', 'most', 'move', 'much', 'many', 'must', 'mine', 'card', 'care', 'case', 'cash',
        'code', 'come', 'cost', 'cast', 'call', 'card', 'part', 'past', 'pick', 'pack', 'paid', 'pays', 'near', 'need', 'next',
        'night', 'right', 'light', 'fight', 'girl', 'give', 'gave', 'gone', 'good', 'gold', 'bold', 'sold', 'told', 'cold', 'show',
        'shop', 'ship', 'shoe', 'shot', 'other', 'over', 'ever', 'even', 'does', 'done', 'down', 'long', 'look', 'book', 'took',
        'work', 'word', 'wood', 'would', 'could', 'should', 'your', 'yours', 'about', 'after', 'again', 'also', 'back', 'been',
        'just', 'make', 'made', 'take', 'time', 'tell', 'told', 'very', 'well', 'will', 'into', 'from', 'only', 'open', 'really',
        'think', 'thing', 'still', 'offer', 'other', 'often', 'under', 'until', 'wait', 'want', 'wear', 'year', 'money', 'honey',
    ];
}
