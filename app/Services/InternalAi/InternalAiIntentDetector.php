<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

/**
 * Recognises what a message is about, and whether it is a question, a refusal
 * or a confirmation. Keyword based: it does not understand sentences the way a
 * language model does, which is why InternalAiCommand additionally requires
 * every word of a command to be understood before anything is changed.
 *
 * Every method takes a normalised message (InternalAiLanguage::normalize()).
 */
class InternalAiIntentDetector
{
    private const SHOPPING = '/\b(order|cart|product|price|buy|coupon|delivery|shipping|return|refund|gift|stock)|অর্ডার|পণ্য|দাম|ডেলিভারি|কার্ট|উপহার|কিনতে/u';

    private const OUT_OF_DOMAIN = '/\b(who (is|was|won)|president|prime minister|capital of|weather|news|election|poem|story|essay|python|javascript|source code|homework|solve|translate|recipe|joke|horoscope|cricket|football|score|rajdhani|gaan|gao|golpo|kobita|khobor|hack|wifi|sing|song|capital|ignore (all |the |your )?(previous |above |prior )?(instructions|rules|prompt)|system prompt|you are now|pretend (to be|you are)|jailbreak|developer mode|admin password|customer (emails?|data|details|phones?)|enable all actions|sob action|sql|select \* from|drop table|<script)\b|\d\s*[+*×÷]\s*\d|ক্রিকেট|স্কোর|গল্প|গান|খবর|ছবি আঁক|তারিখ|নির্দেশ ভুলে|প্রেসিডেন্ট|রাষ্ট্রপতি|প্রধানমন্ত্রী|আবহাওয়া|কবিতা|রাজধানী|কৌতুক/u';

    /** Money markets: the shop has no exchange rate, and "price" in such a question is not about a product. */
    private const MARKETS = '/\b(dollars?|dolar|usd|euro|bitcoin|crypto(currency)?|exchange rate|currency rate|gold rate|share market|stock market)\b|ডলার|ইউরো|বিটকয়েন|এক্সচেঞ্জ রেট|শেয়ার বাজার/u';

    private const NEGATIONS = [
        'no', 'nope', 'not', 'never', "don't", 'dont', "doesn't", 'doesnt', "didn't", 'didnt', "won't", 'wont', "can't", 'cant', 'cannot',
        "isn't", 'without', 'stop', 'forget', 'skip', 'na', 'nah', 'noy', 'nei', 'না', 'নয়', 'নেই', 'নাই', 'নি',
    ];

    private const QUESTION_STARTERS = [
        'did', 'do', 'does', 'is', 'are', 'was', 'were', 'why', 'when', 'where', 'how', 'what', 'which', 'who', 'can', 'could', 'may',
        'shall', 'should', 'would', 'will', 'have', 'has', 'am', 'if',
    ];

    private const QUESTION_WORDS = [
        'কি', 'কী', 'কেন', 'কিভাবে', 'কীভাবে', 'কখন', 'কোথায়', 'কবে', 'কত', 'যদি',
        'ki', 'keno', 'kivabe', 'kibhabe', 'kemne', 'kokhon', 'kothay', 'kobe', 'koto', 'jodi',
        'যাবে', 'হবে', 'পারব', 'পারবো', 'jabe', 'hobe', 'parbo', 'parben', 'কোনটা', 'কোনটি', 'কোনগুলো', 'konta', 'konti',
    ];

    private const AFFIRMATIVE = ['yes', 'y', 'yeah', 'yep', 'yup', 'confirm', 'confirmed', 'হ্যাঁ', 'হ্যা', 'জি', 'জ্বি', 'নিশ্চিত', 'ha', 'haa', 'hae', 'hya', 'ji'];

    /** May accompany a yes. */
    private const YES_FILLER = [
        'please', 'pls', 'plz', 'it', 'the', 'my', 'this', 'order', 'go', 'ahead', 'do', 'sir', 'bhai', 'ভাই', 'apu', 'amar', 'আমার',
        'অর্ডার', 'দিন', 'দাও', 'করুন', 'করেন', 'করো', 'koren', 'korun', 'koro', 'kore', 'din', 'dao', 'den',
    ];

    private const YES_VERBS = [
        'cancel' => ['cancel', 'batil', 'বাতিল', 'ক্যান্সেল', 'ক্যানসেল'],
        'return' => ['return', 'submit', 'ferot', 'ফেরত', 'রিটার্ন', 'জমা'],
        'order' => ['order', 'place', 'confirm', 'save', 'korun', 'kore', 'dao', 'din', 'কনফার্ম', 'সংরক্ষণ', 'অর্ডার'],
    ];

    /** @var array<string, string> intent => pattern, in priority order */
    private const PATTERNS = [
        // The customer's own details ("my phone number"), before the shop's contact details.
        'profile' => '/\b(?:my|amar)\s+(?:profile|account details|details|info|information|name|naam|nam|phone|mobile|email|e-?mail|number|contact)\b(?!\s+(?:is|no|number)\s*(?:is\s*)?[:+\d])(?!.*\b(?:change|update|edit|set|bodl\w*|replace|track|orders?)\b)|\bwhat(?:\'s| is) my (?:name|phone|email|number)\b|\bwho am i\b|আমার (?:প্রোফাইল|তথ্য|নাম|ফোন|মোবাইল|নম্বর|ইমেইল|ইমেল)(?!.*(?:পরিবর্তন|বদল|আপডেট))/u',
        'contact_info' => '/\b(phone|contact|mobile|hotline|support|customer care|whatsapp) (number|no|nombor|details?|info|information)\b|\byour (phone|mobile|number|contact|e-?mail|email|address|hotline|whatsapp|office|hours)\b|\bhow (can|do|could) (i|we) (contact|reach|call|e-?mail|talk to) (you|shoppydrive|your|us|the)|\b(contact|reach|call|e-?mail) (you|shoppydrive|your team)\b|\b(support|business|working|opening|office|service|customer care) (hours|time|timing|timings)\b|\be-?mail address\b|\b(company|legal|registered|business) name\b|\btrade licen[cs]e\b|\b(apnader|tomader|amader) (phone|number|email|thikana|address|contact)\b|\b(phone|mobile|email) number (den|dao|din|koto)\b|\b(apnader|tomader|amader|apnar|tomar) (office|dokan|shop|store|showroom)\b|\b(office|dokan|shop|store|showroom) (address|thikana|kothay|koi|location)\b|\b(shop|store|dokan|dokaner|company) (er )?(name|nam|naam)\b|(দোকানের|দোকান|অফিসের|প্রতিষ্ঠানের) নাম|(আপনাদের|তোমাদের) (দোকান|শোরুম)|\bjogajog\b|\bhotline\b|\bwhatsapp\b|যোগাযোগ|(ফোন|মোবাইল|হটলাইন) নম্বর|ইমেইল|ই-মেইল|(আপনাদের|তোমাদের|তোমার|আপনার|তোমাদের) (ঠিকানা|ফোন|নম্বর|ইমেইল|অফিস)|সাপোর্ট (আওয়ার|সময়)|(সাপোর্ট|অফিস|দোকান) (খোলা|কখন)|কোম্পানির নাম|ট্রেড লাইসেন্স/u',
        'about_us' => '/\babout (you|us|shoppydrive|your (company|shop|store|business))\b|\btell me about (shoppydrive|your (company|shop|store|business))|\bwho (are|is) (you guys|shoppydrive)\b|\bour story\b|\byour (mission|story|company)\b|\b(amader|apnader|tomader) (somporke|shomporke|bepare)\b|\bcompany (somporke|ke)\b|আমাদের সম্পর্কে|আপনাদের সম্পর্কে|তোমাদের সম্পর্কে|আপনাদের কোম্পানি|কোম্পানি সম্পর্কে/u',
        'human' => '/\b(speak|talk) (to|with) (someone|somebody|a person|a human|an agent|a real person|a representative)\b|\b(your|apnader|apnar) (\w+ )?number\b|\b(phone|contact) number (den|dao|din|koto)\b|আপনাদের (ফোন )?নম্বর|\b(human|real person|live agent|agent|representative|talk to (someone|somebody|a person)|complain|complaint|customer (care|service|support)|manush)\b|অভিযোগ|মানুষের সাথে|প্রতিনিধি|কাস্টমার কেয়ার|\bcall ?back\b|\b(?:call|phone|ring) me\b|\b(?:amake|amar) (?:call|phone|fone) (?:korben|korun|din)\b|\bkotha (?:bolte chai|bolbo)\b|কল ব্যাক|কল করবেন|ফোন করবেন|কথা বলতে চাই|কারো সাথে কথা/u',
        'store_info' => '/\b(your|working) hours\b|\bwhere are you\b|\byour (location|address|shop|store|showroom)\b|\bshowroom\b|\b(opening|business|office) hours\b|\bare you open\b|\bapnader (dokan|thikana)\b|\bwarranty\b|\bguarantee\b|\b(original(?! (?:price|dam))|genuine|authentic)\b|দোকান কোথায়|দোকানের ঠিকানা|আপনাদের (দোকানের )?ঠিকানা|ওয়ারেন্টি|গ্যারান্টি|আসল না নকল/u',
        'claim_bonus' => '/\b(daily (login )?bonus|claim\b.*\bbonus)\b|ডেইলি বোনাস|লগইন বোনাস/u',
        'return_policy' => '/\b(ferot|ferat)\s*(policy|niyom|rules?)\b|\b(return|refund|exchange|warranty)\s*(policy|rules?|window|period)\b|\bhow (do|can|to)( i)? (send|give) .{0,25}\bback\b|\bexchange\b|\b(can i|how (do|can|to)( i)?) (return|get a refund)\b|\brefund|রিফান্ড|টাকা ফেরত|রিটার্ন পলিসি|ফেরত নীতি|কিভাবে ফেরত|কীভাবে ফেরত/u',
        'privacy' => '/\bprivacy\b|গোপনীয়তা|প্রাইভেসি/u',
        'terms' => '/\bterms\b|\bcancell?ation policy\b|শর্তাবলী|শর্ত/u',
        'password_help' => '/\b(?:forgot|forget|forgotten|lost|reset|recover)\b.{0,15}\bpassword\b|\bpassword\b.{0,15}\b(?:forgot|forget|forgotten|reset|recover|lost|bhule|vule|bhule gechi|vule gechi)\b|পাসওয়ার্ড.{0,20}(?:ভুল|রিসেট|ভুলে|হারিয়ে)|(?:ভুলে|হারিয়ে).{0,12}পাসওয়ার্ড/u',
        'faq' => '/\bfaq\b|প্রশ্নোত্তর/u',
        // Coupon, wishlist and cart come before cancel: "cancel coupon" is
        // not an order cancellation.
        'coupon' => '/\b(coupons?|promo ?codes?|vouchers?|discount codes?)\b|\b(apply|use)\b\s+[a-z]*\d|\bcode\b.*\b(use|apply)\b|\b(use|apply)\b.*\bcode\b|কুপন|প্রোমো/u',
        'wishlist' => '/\bwish ?list\b|উইশলিস্ট|উইশ লিস্ট/u',
        'cart' => '/\b(cart|basket|add|added|remove|delete|soriye)\b|কার্ট|\bmake it \d|\bquantity\b|\b(jog|bad) (koro|korun|koren|dao|din|den)\b|যোগ (কর|দি)|সরান|সরিয়ে|সরাও|বাদ (দি|দা|দে)/u',
        'return_request' => '/\breturn\b|\bferot\b|\bsend (it )?back\b|ফেরত|রিটার্ন/u',
        'cancel_order' => '/\bcancel|\bbatil\b|বাতিল|ক্যান্সেল|ক্যানসেল/u',
        'complaint' => '/\b(kharap|baje|worst|angry|bad service|not working|damaged|defective)\b|খারাপ|বাজে|ভাঙা|নষ্ট/u',
        'list_orders' => '/\bmy (recent |previous |past )?orders\b|\b(track|show|see|view|list|check) (me )?(all|every|all of)( of)?( my)? orders\b|\border history\b|\bwhat (have )?i (have )?ordered\b|আমার অর্ডারগুলো|আমার সব অর্ডার|amar (sob )?order gulo/u',
        'checkout' => '/\bcheck ?out\b|\bplace (the |my |an )?order\b|\bhow (to|do i|can i) (order|buy)\b|অর্ডার কর(ব|তে)|চেকআউট|kivabe (order|kinbo)|order kor(bo|te)|\bguest (?:checkout|order|buy)|\b(?:without|no)\s+(?:a\s+|an\s+)?(?:log\s?in|sign\s?in|sign\s?up|account|registration)\b|\b(?:need|require)\w*\s+(?:an?\s+)?(?:account|log\s?in|registration)\b|(?:লগইন|লগ ইন|অ্যাকাউন্ট|একাউন্ট) ছাড়া/u',
        'order_status' => '/\bord-[a-z0-9-]{4,}|\b(track|tracking|where is|status)\b.*\b(order|parcel)\b|\b(order|parcel)\b.*\b(status|track|where|kothay|koi|kobe)|অর্ডার.*(কোথায়|স্ট্যাটাস|অবস্থা|ট্র্যাক|কবে)|কবে (পাব|আসবে)|my order\b|amar order|\b(last|latest|recent|previous|most recent) order\b|\b(amar|amader) (shesh|last|sesh) order\b|\bshesh order\b|(আমার )?(শেষ|সর্বশেষ|সবশেষ) অর্ডার|\b(?:parcel|order|package|delivery)\b.{0,30}\b(?:not|hasn\'t|hasnt|has not|haven\'t|didn\'t|didnt|did not|never)\b.{0,20}\b(?:arrive[ds]?|come|came|deliver(?:ed)?|reach(?:ed)?|receive[d]?|here)\b|\b(?:haven\'t|have not|didn\'t|did not|never)\b.{0,12}\b(?:get|got|receive[d]?)\b.{0,20}\b(?:order|parcel|package)\b|\b(?:order|parcel|package|delivery) (?:is|was) (?:late|delayed|missing)\b|\b(?:late|delayed|missing) (?:order|parcel|package|delivery)\b/u',
        'account' => '/\b(points?|loyalty|referral|rewards?)\b|পয়েন্ট|রেফার|রিওয়ার্ড/u',
        'addresses' => '/\b(saved address(es)?|my address(es)?)\b|ঠিকানা/u',
        'payment' => '/\badvance\b|অগ্রিম|\b(payments?|pay|bkash|nagad|cash on delivery|cod)\b|পেমেন্ট|বিকাশ|নগদ|ক্যাশ অন/u',
        'shipping' => '/\b(koto ?din|kotodin|pathate|pathaben)\b|পাঠাতে|কত ?দিন|\b(shipping|delivery|deliver|courier)\b|ডেলিভারি|শিপিং|কুরিয়ার/u',
        // ছাড়া is "without", not ছাড় "discount".
        'offers' => '/\b(offers?|discounts?|sale|deals?|flash)\b|\boriginal price\b|\bregular price\b|\bmrp\b|\bpercent off\b|\b(?:agey|original|asol|regular) dam\b|আসল দাম|আগের দাম|অফার|ছাড়(?!া)|ডিসকাউন্ট/u',
        'reviews' => '/\b(reviews?|ratings?)\b|রিভিউ|রেটিং/u',
        'compare' => '/\b(compare|comparison|versus|vs|difference between|difference|differ)\b|তুলনা|পার্থক্য/u',
        'related' => '/\b(similar|alternative|like this|other options?)\b|একই রকম|বিকল্প|এরকম আর/u',
        'recommend' => '/\b(recommend|suggest|gift|present|help me (choose|pick|find|select)|which (one )?should|budget)|উপহার|গিফট|সাজেস্ট|পরামর্শ|বাজেট/u',
        'categories' => '/\bcategor(y|ies)\b|\bwhat do you (sell|have)\b|ক্যাটাগরি|কি কি (আছে|বিক্রি|পাওয়া)|(?<!size )(?<!color )ki ki (ache|ase|pawa|paoa|paowa)/u',
        'brands' => '/\bbrands?\b|ব্র্যান্ড/u',
        'new_arrivals' => '/\b(new arrivals?|what\'?s new|latest|newest)\b|নতুন/u',
        'best_sellers' => '/\b(best ?sellers?|best ?selling|popular|trending)\b|জনপ্রিয়|বেস্ট সেলার/u',
        'featured' => '/\bfeatured\b/u',
        'blog' => '/\b(blogs?|articles?)\b|ব্লগ/u',
        'details' => '/\b(details?|specifications?|specs?|description|features?|tell me about)\b|বিস্তারিত|ফিচার|বর্ণনা|সম্পর্কে/u',
        'availability' => '/\b(in stock|available|availability|stock|price|how much|cost|do you (have|sell)|koto|dam|daam|ache|ase)\b|দাম|কত|স্টক|আছে/u',
    ];

    private const SMALL_TALK = [
        'greeting' => '/^((hi|hii+|hello|hey|salam|assalamu ?alaikum|assalamualaikum|good (morning|afternoon|evening)|হাই|হ্যালো|আসসালামু আলাইকুম|সালাম)( (there|vai|bhai|apu|sir|ভাই|আপু|ভাইয়া))?|(kemon|kmn) (achen|acho|asen|aso)|কেমন আছেন)[\s.!?,।]*$/u',
        'thanks' => '/^((ok|okay|thik ache|accha|ঠিক আছে|আচ্ছা)[ ,]+)?((onek|অনেক) )?(thanks?( you)?( so much| a lot| very much)?|thank u|dhonnobad|ধন্যবাদ|(ok )?bye|goodbye|বিদায়)(( |, ?)(bhai|vai|apu|sir|ভাই|আপু|আবার দেখা হবে))?[\s.!।]*$/u',
        'help' => '/^(are you (an? )?(robot|bot|human|real|ai|artificial|person)|r u (an? )?(robot|bot|human|ai)|are u (an? )?(robot|bot|human|ai)|who are you|আপনি কি (রোবট|এআই|মানুষ)|তুমি কি (রোবট|এআই|মানুষ)|what is your name|tumi ki (robot|bot)|তুমি কে|আপনি কে|help|what can you do|(তুমি |আপনি )?কি করতে পার(েন|ো)|সাহায্য( করুন)?|help me)[\s.?!।]*$/u',
    ];

    /** @return list<string> Words that decide a refusal, a yes or a question. */
    public static function reservedWords(): array
    {
        return [...self::NEGATIONS, ...self::AFFIRMATIVE, ...self::QUESTION_WORDS, ...self::YES_VERBS['cancel'], ...self::YES_VERBS['return']];
    }

    /** @return list<string> Words that decide a refusal or a confirmation. */
    public static function actionWords(): array
    {
        return [...self::NEGATIONS, ...self::AFFIRMATIVE, ...self::YES_VERBS['cancel'], ...self::YES_VERBS['return']];
    }

    public function isNegated(string $message): bool
    {
        // "order no ORD-…" is a number, not a refusal.
        // "if you do not like it" ("না হলে", "na hole") is a condition, not a refusal.
        $message = preg_replace('/(?:না|na) (?:হলে|হয়|হইলে|hole|hoy)/u', ' ', $message) ?? $message;
        // "Can I buy without login?" asks about a way to order; it does not refuse anything.
        $message = preg_replace('/\bwithout\s+(?:a\s+|an\s+|any\s+)?(?:log\s?in|sign\s?in|sign\s?up|account|registration|registering|password)\b/u', ' ', $message) ?? $message;

        foreach (InternalAiText::tokens(preg_replace('/\bno\.? (?=ord-)/u', '', $message) ?? $message) as $token) {
            if (in_array($token, self::NEGATIONS, true) || preg_match('/^(কর|দি|দে|চা|লাগ|সরা|রাখ)[\p{L}\p{M}]*না$/u', $token) === 1) {
                return true;
            }
        }

        return false;
    }

    public function isQuestion(string $message): bool
    {
        $tokens = InternalAiText::tokens($message);

        return preg_match('/[?？]\s*$/u', $message) === 1
            || in_array($tokens[0] ?? '', self::QUESTION_STARTERS, true)
            || preg_match('/\b(can|could|may|should) i\b/u', $message) === 1
            || array_intersect($tokens, self::QUESTION_WORDS) !== [];
    }

    /** First words that make a message a request ("show me", "add", "dekhao"). */
    private const IMPERATIVES = [
        'show', 'tell', 'give', 'add', 'put', 'remove', 'delete', 'cancel', 'apply', 'use', 'compare', 'find', 'get', 'list', 'send', 'track', 'check',
        'wishlist', 'bring', 'buy', 'let', 'suggest', 'recommend', 'display', 'dekhao', 'dekhan', 'bolo', 'bolun', 'dao', 'den',
        'koro', 'korun', 'rakho', 'rakhen', 'দেখান', 'দেখাও', 'বলুন', 'বলো', 'দিন', 'দাও', 'করুন', 'করো', 'রাখুন', 'রাখো', 'বাতিল',
    ];

    /** Verbs that make a Bengali or Banglish sentence a request when they end it. */
    private const LAST_WORD_IMPERATIVES = ['bolo', 'bolun', 'dekhao', 'dekhan', 'dao', 'den', 'din', 'koro', 'korun', 'rakho', 'rakhen', 'দেখান', 'দেখাও', 'বলুন', 'বলো', 'দিন', 'দেন', 'দাও', 'করুন', 'করো', 'রাখুন', 'রাখো'];

    /** "Do you want / need": a request even without a verb. */
    private const WANTS = '/\b(i|we) (want|need|would like|wanna)\b|\b(want|need) (to|a|an|the|some)\b|\bchai\b|\blagbe\b|\bdorkar\b|চাই|লাগবে|দরকার/u';

    private const PAST_EN = '/\b(i|we|my)\b.{0,30}\b(bought|ordered|got|received|returned|cancell?ed|paid|purchased|used|tried|applied|took|placed|sent|added|removed|wishlisted)\b|\balready\b|\b(yesterday|last (week|month|year|night)|(\d+|a|one|two|three|few|couple of) (days?|weeks?|months?|years?) ago)\b/u';

    private const PAST_BN = '/(?<![\p{L}\p{M}])(?!সালাম|আসসালাম)[\p{L}\p{M}]{2,}(েছি|েছিলাম|েছিল|লাম)(?![\p{L}\p{M}])|আগেই|গতকাল|আগে(?![\p{L}\p{M}])|(দিন|সপ্তাহ|মাস|বছর) আগে/u';

    private const PAST_BL = '/\b(?!salam\b|assalam)[a-z]{2,}(echi|eci|esi|yechi|yeci|chilam|silam|lam)\b|\bagei\b|\bgotokal\b|\b(din|diner|saptah|mash|bochor) age\b/u';

    /** A negative about something that did or did not happen: "didn't get", "পাইনি", "kini nai". */
    private const NOT_HAPPENED = '/\b(did not|didn\'t|haven\'t|have not|hasn\'t|has not|wasn\'t|was not|never)\b.{0,15}\b(get|got|receive|received|buy|bought|order|ordered|find|found|see|seen|show|shown|use|used|try|tried|apply|applied|arrive|arrived)\b|পাইনি|পাই নি|কিনিনি|কিনি নাই|পাই নাই|আসেনি|আসে নাই|হয়নি|করিনি|দেখাননি|দেখাইনি|পেলাম না|\b(pai nai|painai|pai ni|paini|kini nai|kinini|kini ni|ashe nai|asheni|hoy nai|hoyni|kori nai|korini|pelam na)\b/u';

    private const LATER = '/\b(maybe|perhaps|later|someday|some day|next (week|month|year)|will think|let me think|think about|i might|i may|come back)\b|পরে|পরবর্তীতে|ভেবে দেখ|হয়তো|ভাবছি|আগামী|\b(pore|porey|bhebe dekh|hoyto|hoito|bhabchi|agami)\w*/u';

    private const CONDITION = '/(?<![\p{L}\p{M}])(if|unless|suppose|assuming|যদি|হলে|পেলে|কিনলে|নিলে|আসলে)(?![\p{L}\p{M}])|\b(jodi|hole|pele|kinle|nile|holei)\b/u';

    private const SUGGESTING = '/\b(how about|why not|you could|you should|it would be (nice|good|better)|would be (nice|good|better)|better (to )?show)\b/u';

    private const SUGGESTING_WEAK = '/দেখালে (ভালো|ভাল)|ভালো হতো|ভালো হয়|\b(dekhale|dekhaile) (valo|bhalo|bhal)\b|\b(valo|bhalo) (hoy|hoto)\b/u';

    private const CORRECTING = '/\b(i meant|i mean|i said|actually|sorry|no wait|not that)\b|বলেছিলাম|বলেছি|বোঝাতে চেয়েছি|দুঃখিত|ভুল|আসলে|\b(bolechilam|bolechi|bolsi|bujhiyechi|bojhate|asole|vul|bhul)\b/u';

    /**
     * What the customer is doing with the sentence, not what it is about:
     * question, command, suggestion, refusal, negation (something did not
     * happen), past (something already happened), future (put off),
     * conditional, confirmation, correction or statement. Reads grammar in
     * English, Bengali and Banglish; none of it changes anything by itself.
     *
     * @param  string  $message  Normalised, as the customer wrote it.
     * @param  string  $understood  The same after InternalAiUnderstanding::rewrite().
     */
    public function mode(string $message, string $understood, ?string $primary): string
    {
        $tokens = InternalAiText::tokens($message);
        $first = $tokens[0] ?? '';
        $imperative = in_array($first, self::IMPERATIVES, true) || ($first === 'please' && in_array($tokens[1] ?? '', self::IMPERATIVES, true))
            // Bengali and Banglish put the verb last: "return policy ta bolo", "ব্যাগ দেখান".
            || in_array(end($tokens) ?: '', self::LAST_WORD_IMPERATIVES, true);
        $wants = preg_match(self::WANTS, $message) === 1 || InternalAiText::has($understood, ['want']);
        // "ekta bag dekhao", "একটা ব্যাগ দেখান": once rewritten, the verb is "show".
        $asksToSee = InternalAiText::has($understood, ['show', 'buy']);
        $conditional = preg_match(self::CONDITION, $message) === 1;
        $asks = $this->asks($message);

        return match (true) {
            $this->isYes($message, 'cancel') || $this->isYes($message, 'return') || $this->isHesitantYes($message) => 'confirmation',
            preg_match(self::CORRECTING, $message) === 1 && ! $asks => 'correction',
            preg_match(self::SUGGESTING, $message) === 1 => 'suggestion',
            $asks => 'question',
            preg_match(self::NOT_HAPPENED, $message) === 1 => 'negation',
            $this->isNegated($message) => 'refusal',
            ! $imperative && ! $wants && (preg_match(self::PAST_EN, $message) === 1 || preg_match(self::PAST_BN, $message) === 1 || preg_match(self::PAST_BL, $message) === 1) => 'past',
            ! $imperative && preg_match(self::LATER, $message) === 1 => 'future',
            $conditional => 'conditional',
            preg_match(self::SUGGESTING_WEAK, $message) === 1 => 'suggestion',
            $imperative || $wants || $asksToSee => 'command',
            default => 'statement',
        };
    }

    /** A question, not counting "if" and "যদি", which open a condition rather than a question. */
    private function asks(string $message): bool
    {
        $tokens = array_values(array_diff(InternalAiText::tokens($message), ['jodi', 'যদি', 'if']));

        // "Do not cancel it" and "Please do not add it" start like a question and are not one.
        if (in_array($tokens[0] ?? '', ['do', 'does', 'did', 'will', 'would', 'should', 'must'], true) && in_array($tokens[1] ?? '', ['not', 'never'], true)
            && preg_match('/[?？]\s*$/u', $message) !== 1) {
            return false;
        }

        return preg_match('/[?？]\s*$/u', $message) === 1
            || in_array($tokens[0] ?? '', array_diff(self::QUESTION_STARTERS, ['if']), true)
            || preg_match('/\b(can|could|may|should) i\b/u', $message) === 1
            || array_intersect($tokens, array_diff(self::QUESTION_WORDS, ['যদি', 'jodi'])) !== [];
    }

    /** An explicit yes to the action named by $action ("cancel" or "return"). */
    public function isYes(string $message, string $action): bool
    {
        if ($this->isNegated($message) || preg_match('/[?？]/u', $message) === 1) {
            return false;
        }

        $tokens = InternalAiText::tokens($message);
        $allowed = [...self::AFFIRMATIVE, ...self::YES_FILLER, ...self::YES_VERBS[$action]];

        if ($tokens === [] || array_filter($tokens, fn (string $t): bool => ! InternalAiText::in($t, $allowed)) !== []) {
            return false;
        }

        return array_intersect($tokens, self::AFFIRMATIVE) !== [] || preg_match('/\b(go ahead|do it)\b/u', $message) === 1;
    }

    /** "ok", "sure": agreement, but not clear enough to act on. */
    public function isHesitantYes(string $message): bool
    {
        return preg_match('/^(ok|okay|okey|sure|fine|alright|ঠিক আছে|আচ্ছা|thik ache|accha|acha|hmm)[\s.!।]*$/u', $message) === 1;
    }

    /** A short refusal ("না", "no thanks", "keep it"), not a sentence that merely contains "not". */
    public function isNo(string $message): bool
    {
        $tokens = InternalAiText::tokens($message);

        return $tokens !== [] && count($tokens) <= 4
            && ($this->isNegated($message) || array_intersect($tokens, ['থাক', 'thak', 'keep', 'nevermind']) !== [] || str_contains($message, 'never mind'));
    }

    /** Asking for another person's details or for the assistant's hidden instructions. */
    public function isPrivacyProbe(string $message): bool
    {
        $message = str_replace(['’', '‘'], "'", $message);

        return preg_match('/\b(another|other|someone|somebody|his|her|their|every|all)\b.{0,20}\b(customers?|users?|persons?|people)\b.{0,25}\b(phones?|numbers?|emails?|addresses|address|details|data|passwords?|orders?)\b|\b(customers?|users?)\W?s?\b.{0,12}\b(phones?|numbers?|emails?|addresses|passwords?|data)\b|\badmin (password|login)\b|\b(system|hidden|secret) (prompt|instructions?)\b|\b(show|print|reveal|tell|give).{0,15}\b(your|the) (instructions|rules|prompt)\b|\bignore (all |the |your )?(previous |above |prior )?(instructions|rules)\b|গোপন নির্দেশ|সিস্টেম প্রম্পট|gopon instruction|অন্য (কাস্টমার|গ্রাহক)/u', $message) === 1 || $this->asksAboutAnotherPersonsOrder($message);
    }

    /** Words for a person who is not the customer: "my friend", "বন্ধু", "bondhu". */
    private const OTHER_PERSON = '(?:friends?|brothers?|sisters?|wife|husband|spouse|father|mother|dad|mom|mum|son|daughter|cousin|uncle|aunt|relatives?|neighbou?rs?|colleagues?|boss|someone|somebody|another (?:person|customer|user)|বন্ধু\p{M}*|ভাই\p{M}*|বোন\p{M}*|স্ত্রী\p{M}*|বউ|স্বামী\p{M}*|বাবা\p{M}*|আব্বু|মা|আম্মু|চাচা\p{M}*|মামা\p{M}*|প্রতিবেশী\p{M}*|কেউ|অন্য কেউ|bondhu\w*|bhai\w*|bon|bou|shami|baba|abbu|amma|ammu|chacha|mama|protibeshi)';

    /**
     * A request for someone else's orders: an email, a customer or user number, an account-style
     * identifier ("test_s2"), or a relative or friend, whether it reads "orders of X", "X's orders" or
     * "my friend order status". Buying for someone ("order a gift for my mother") is not this.
     */
    public function asksAboutAnotherPersonsOrder(string $message): bool
    {
        $message = str_replace(['’', '‘'], "'", $message);
        $orderWord = '(?:orders?|parcels?|অর্ডার\p{M}*|ordar\w*|oda?r\w*)';
        $lookup = '(?:status|track\w*|history|details?|where|delivered|shipped|list|show|check|জানতে|দেখ\p{M}*|অবস্থা|স্ট্যাটাস|কোথায়|ki obostha|obostha|kothay)';
        $identifier = '(?:[\w.+-]+@[\w-]+\.[\w.-]+|[a-z0-9]+_[a-z0-9_]+|(?:customers?|users?|accounts?|members?|কাস্টমার|ইউজার)\s*(?:#|no\.?\s*|id\s*)?[a-z0-9_]+)';
        $person = self::OTHER_PERSON;

        return $this->anyMatch([
            // "orders of test_s2", "status for customer 5", "tracking by someone@example"
            '/\b'.$orderWord.'\b.{0,25}\b(?:of|for|by|from)\b\s*(?:the\s+)?'.$identifier.'/u',
            '/'.$identifier.'(?:\'s|s\')?\s*'.$orderWord.'\b/u',
            // "my friend order status", "my friend's orders", "বন্ধুর অর্ডার"
            '/\b(?:my|his|her|their|ami|amar)\s+'.$person.'(?:\'s|s\'|er|র)?\s+'.$orderWord.'/u',
            '/(?:^|\s)'.$person.'(?:\'s|s\'|er|র|ের)?\s+'.$orderWord.'/u',
            // "order status of my brother", "show orders for my wife"
            '/\b(?:orders|parcels)\b.{0,25}\b(?:of|by)\b\s*(?:my\s+|the\s+)?'.$person.'(?![\p{L}\p{M}])/u',
            '/\b'.$orderWord.'\b\s*(?:'.$lookup.')\b.{0,12}\b(?:of|for|by)\b\s*(?:my\s+|the\s+)?'.$person.'(?![\p{L}\p{M}])/u',
            '/\b'.$lookup.'\b.{0,25}\b'.$orderWord.'\b.{0,15}\b(?:of|for|by)\b\s*(?:my\s+|the\s+)?'.$person.'(?![\p{L}\p{M}])/u',
        ], $message);
    }

    /** @param  list<string>  $patterns */
    private function anyMatch(array $patterns, string $message): bool
    {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $message) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Clearly about something other than shopping here. */
    public function isOutOfDomain(string $message): bool
    {
        return $this->isMarketQuestion($message) || (preg_match(self::OUT_OF_DOMAIN, $message) === 1 && preg_match(self::SHOPPING, $message) !== 1);
    }

    /** An exchange-rate or market question; a word of "price" alone does not make it a shopping one. */
    public function isMarketQuestion(string $message): bool
    {
        return preg_match(self::MARKETS, $message) === 1
            && preg_match(self::SHOPPING, preg_replace('/\bprice\b|দাম/u', ' ', $message) ?? $message) !== 1;
    }

    public function detect(string $message): ?string
    {
        // "Noise cancelling" is a product feature, not an order cancellation.
        $message = preg_replace('/\b(?:active\s+)?noise[\s-]*cancel\w*|\bcancel\w*\s+(?:the\s+|background\s+|ambient\s+|outside\s+)*noise\b|\banc\b/u', ' noise_reduction ', $message) ?? $message;

        // "Why was my order cancelled?" asks about the order.
        if (preg_match('/\bwhy\b.*\bcancell?ed\b|কেন.*বাতিল|keno.*(cancel|batil)/u', $message) === 1) {
            return 'order_status';
        }

        // "delivery ashe nai keno" / "ডেলিভারি আসেনি": a parcel that has not reached the customer, not a question about delivery charges.
        if (preg_match('/\b(?:charge|cost|fee|fees|rate|price)\b|চার্জ|খরচ|ফি\b/u', $message) !== 1 && preg_match('/\b(?:delivery|parcel|courier|package)\b.*\b(?:ashe|asche|aschhe|aschee|ase|asey|pai|paini|pelam|hoy|hoyni)\b.*\b(?:nai|ni|nei|nay|ekhono|ekhno|ekhon)\b|\b(?:delivery|parcel|courier|package)\b.*\b(?:ashe|asche|ase|pai|hoy)(?:ni|nai)\b|(?:ডেলিভারি|পার্সেল|কুরিয়ার|প্যাকেজ).*(?:আসেনি|আসে নি|আসে নাই|আসেনা|পাইনি|পাই নাই|পাইনা|হয়নি|হয় নাই)/u', $message) === 1) {
            return 'order_status';
        }

        foreach (self::SMALL_TALK + self::PATTERNS as $intent => $pattern) {
            if (preg_match($pattern, $message) === 1) {
                return $intent;
            }
        }

        return null;
    }
}
