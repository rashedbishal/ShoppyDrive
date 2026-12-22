<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

/**
 * English, Bengali script and Banglish (Bengali typed in Latin letters). A
 * reply uses the script the customer is writing in; a short message with no
 * signal of its own ("show black ones") keeps the conversation's language.
 */
class InternalAiLanguage
{
    public const EN = 'en';

    public const BN = 'bn';

    public const BL = 'bl';

    private const BANGLISH_MARKERS = [
        'ami', 'amar', 'amake', 'apni', 'apnar', 'apnader', 'koto', 'dam', 'daam', 'ache', 'ase', 'asey', 'nai', 'chai', 'lagbe',
        'kivabe', 'kibhabe', 'kemne', 'koro', 'korte', 'korbo', 'korun', 'kore', 'din', 'dao', 'kobe', 'kothay', 'koi', 'hobe', 'gulo',
        'taka', 'moddhe', 'dekhan', 'dekhao', 'bhalo', 'valo', 'jonno', 'kinbo', 'kinte', 'pabo', 'ektu', 'ekta', 'duita', 'ferot',
        'batil', 'bolen', 'bolun', 'kichu', 'ji', 'bhai', 'apu', 'korben', 'koren', 'thak', 'lagiye', 'takar', 'ferot', 'dite', 'karon',
        'aro', 'arekta', 'onno', 'onek', 'shob', 'sob', 'tomar', 'eta', 'ota', 'seta', 'etar', 'otar', 'setar', 'eita', 'oita', 'kinche', 'kintese',
        'chacchi', 'chaichi', 'dekhacchi', 'dekhaben', 'dekhte', 'nibo', 'nebo', 'kom', 'dami', 'sasta', 'sosta', 'dhonnobad', 'dhonyobad', 'ghori', 'ghorir',
        'upohar', 'gift', 'pathate', 'pathan', 'pathao', 'kothai', 'ekhon', 'ekhane', 'nei', 'hoy', 'hocche', 'holo', 'jabe', 'jay', 'pabo', 'parben',
        'parbo', 'bolben', 'bujhte', 'bujhlam', 'tobe', 'kintu', 'jodi', 'ekdom', 'khub', 'dorkar', 'lagche', 'shei', 'ei', 'oi', 'konta', 'kon',
        'kemon', 'kotha', 'bhalo', 'vlo', 'valo', 'bhai', 'vai', 'ferat', 'bodle', 'bodlate', 'bad', 'diye', 'niye', 'theke', 'moto',
        'ki', 'ke', 'bolo', 'bolbo', 'gaan', 'gao', 'rajdhani', 'tumi', 'tomake', 'apnake', 'ashe', 'ashbe', 'asbe', 'pathabo', 'pathaben', 'nite', 'jonne',
        'kalo', 'lal', 'sada', 'dekhate', 'dekhaite', 'hobe', 'korbo', 'ferot', 'sobcheye', 'prothom', 'konta', 'konti', 'oita', 'dibo', 'khoj', 'khujchi',
    ];

    /** Latin words that are also Banglish markers but are ordinary English: they do not make a message Banglish alone. */
    private const AMBIGUOUS_MARKERS = ['gift', 'sob', 'bad', 'moto', 'din', 'ei', 'oi', 'kon', 'hoy', 'jay', 'ji', 'bhai', 'kom', 'holo', 'taka', 'takar', 'tk'];

    /** Bengali and Banglish shop words, so they can match English product names. */
    private const PRODUCT_WORDS = [
        'ঘড়ি' => 'watch', 'ghori' => 'watch', 'ghorir' => 'watch',
        'ছাতা' => 'umbrella', 'chata' => 'umbrella', 'chhata' => 'umbrella', 'ইয়ারবাড' => 'earbuds', 'ইয়ারবাডস' => 'earbuds', 'ওয়ালেট' => 'wallet', 'মানিব্যাগ' => 'wallet', 'ব্যাকপ্যাক' => 'backpack', 'বোতল' => 'bottle',
        'খেলনা' => 'toy', 'khelna' => 'toy',
        'লাইট' => 'light', 'বাতি' => 'lamp', 'bati' => 'lamp', 'ল্যাম্প' => 'lamp',
        'উপহার' => 'gift', 'গিফট' => 'gift', 'upohar' => 'gift',
        'ব্যাগ' => 'bag', 'জুতা' => 'shoe', 'juta' => 'shoe', 'joota' => 'shoe', 'jutar' => 'shoe',
        'শার্ট' => 'shirt', 'ফোন' => 'phone', 'মোবাইল' => 'mobile',
        'হেডফোন' => 'headphone', 'চার্জার' => 'charger',
        // English words written in Bengali letters.
        'ক্লাসিক' => 'classic', 'ওয়াচ' => 'watch', 'নাইট' => 'night', 'লেদার' => 'leather', 'বেল্ট' => 'belt', 'ম্যাজিক' => 'magic',
        'বল' => 'ball', 'কটন' => 'cotton', 'ক্রিস্টাল' => 'crystal', 'ইয়ারফোন' => 'earphone', 'স্পিকার' => 'speaker', 'টয়' => 'toy',
        'আরজিবি' => 'rgb', 'বেল্টটা' => 'belt',
    ];

    private const COLOUR_NAMES = ['red', 'blue', 'green', 'black', 'white', 'yellow', 'pink', 'silver', 'gold', 'brown', 'grey', 'gray', 'purple', 'orange'];

    private const COLOURS = [
        'লাল' => 'red', 'lal' => 'red', 'নীল' => 'blue', 'neel' => 'blue', 'nil' => 'blue',
        'সবুজ' => 'green', 'sobuj' => 'green', 'কালো' => 'black', 'kalo' => 'black',
        'সাদা' => 'white', 'sada' => 'white', 'হলুদ' => 'yellow', 'holud' => 'yellow',
        'গোলাপি' => 'pink', 'golapi' => 'pink',
    ];

    /** Bangla digits become 0-9, lower case, single spaces. */
    public function normalize(string $message): string
    {
        $message = str_replace(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], $message);

        // ড়, ঢ় and য় can be typed as one code point or two; keyboards differ.
        // Everything is compared in the two-code-point (NFC) form.
        $message = str_replace(["\u{09DC}", "\u{09DD}", "\u{09DF}"], ["\u{09A1}\u{09BC}", "\u{09A2}\u{09BC}", "\u{09AF}\u{09BC}"], $message);

        return trim(preg_replace('/\s+/u', ' ', mb_strtolower($message)) ?? '');
    }

    /** Null when the message doesn't show a language (a number, "yes", an order number). */
    public function detect(string $normalized): ?string
    {
        if (preg_match('/\p{Bengali}/u', $normalized) === 1) {
            return self::BN;
        }

        $words = preg_split('/[^a-z]+/', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if (array_diff(array_intersect($words, self::BANGLISH_MARKERS), self::AMBIGUOUS_MARKERS) !== []) {
            return self::BL;
        }

        $plain = preg_replace('/ord-[a-z0-9-]+|\S+@\S+|\b(yes|no|ok|okay|confirm|hi|cod|bkash|nagad)\b|\b[a-z]*\d[a-z0-9]*\b/', '', $normalized) ?? '';

        // One Latin word (a brand, a code, "watch") says nothing about the language.
        return preg_match_all('/[a-z]{2,}/', $plain) >= 2 ? self::EN : null;
    }

    /**
     * The language to answer in: the one this message is written in, or for a
     * short message with nothing of its own, the one used so far.
     */
    public function preferred(?string $detected, string $normalized, ?string $previous): string
    {
        $previous ??= self::EN;

        if ($detected === null) {
            return $previous;
        }

        $short = count(preg_split('/[^\p{L}\p{M}]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: []) <= 3;

        // A short English message normally follows the language so far ("ok", "TEST Q"), unless it is plainly an English request.
        return $detected === self::EN && $short && $previous !== self::EN && ! $this->isEnglishRequest($normalized) ? $previous : $detected;
    }

    /**
     * Everyday English request and function words. Two of them make a short message plainly English
     * ("delivery to Sylhet", "price of wallet", "is it in stock"); a product name, "ok" or "yes" has none.
     * Words Banglish also uses ("ache", "ami") are not here, so Banglish never reads as English.
     */
    private const ENGLISH_CUES = [
        'my', 'the', 'is', 'are', 'was', 'what', 'where', 'when', 'which', 'who', 'how', 'why', 'do', 'does', 'did', 'you', 'your', 'have', 'has', 'show', 'track', 'all', 'price', 'prices', 'order', 'orders', 'delivery', 'shipping', 'return', 'returns', 'refund', 'cancel', 'payment', 'help', 'can', 'could', 'will', 'would', 'should', 'me', 'we', 'want', 'need', 'tell', 'about', 'compare', 'under', 'over', 'cheap', 'status', 'new', 'arrivals', 'arrival', 'best', 'seller', 'sellers', 'offer', 'offers', 'discount', 'coupon', 'categories', 'category', 'brands', 'any', 'products', 'gift', 'stock',
        'to', 'for', 'of', 'in', 'on', 'with', 'from', 'and', 'or', 'at', 'an', 'it', 'its', 'this', 'that', 'these', 'those', 'there', 'i', 'am', 'be', 'not', 'no', 'cost', 'charge', 'charges', 'policy', 'warranty', 'available', 'availability', 'buy', 'get', 'find', 'looking', 'size', 'colour', 'color', 'please', 'much', 'many', 'long', 'free', 'pay', 'cash', 'card', 'details', 'info', 'information', 'time', 'days', 'day',
    ];

    /** Two or more everyday English request words: "track all orders", "show me". */
    private function isEnglishRequest(string $normalized): bool
    {
        $words = preg_split('/[^\p{L}\p{M}]+/u', mb_strtolower($normalized), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return count(array_intersect($words, self::ENGLISH_CUES)) >= 2;
    }

    /** @return list<string> The Bengali words the shop knows as products ("ঘড়ি", "ছাতা"). */
    public function productWords(): array
    {
        return array_values(array_filter(array_keys(self::PRODUCT_WORDS), fn (string|int $word): bool => preg_match('/^\p{Bengali}+$/u', (string) $word) === 1));
    }

    /** @return list<string> The token plus its English equivalents. */
    public function productForms(string $token): array
    {
        $forms = [$token];

        foreach (self::PRODUCT_WORDS as $word => $english) {
            // Bengali attaches endings to words (ঘড়িটা, ঘড়ির). Only the
            // endings are stripped: বলুন ("say") is not বল ("ball").
            if (in_array($word, InternalAiText::forms($token), true)) {
                $forms[] = $english;
            }
        }

        if (preg_match('/^[a-z]{4,}(es|s)$/', $token) === 1) {
            $forms[] = preg_replace('/(?<=ch|sh|x|ss)es$|(?<!s)s$/', '', $token);
        }

        return array_values(array_unique($forms));
    }

    /** A colour or a size: an option of a product, not part of its name. */
    public function isOption(string $word): bool
    {
        return isset(self::COLOURS[$word]) || in_array($word, self::COLOUR_NAMES, true) || preg_match('/^(xxl|xl|xs|s|m|l|\d{2})$/', $word) === 1;
    }

    /** Adds the English colour names after any Bengali or Banglish ones, so variant values can match. */
    public function withEnglishColours(string $normalized): string
    {
        $added = [];

        foreach (self::COLOURS as $word => $english) {
            if (preg_match('/(?<![\p{L}\p{M}])'.preg_quote($word, '/').'/u', $normalized) === 1) {
                $added[] = $english;
            }
        }

        return $added === [] ? $normalized : $normalized.' '.implode(' ', $added);
    }

    /** Replaces Bengali and Banglish colour words with the English ones. */
    public function translateColours(string $normalized): string
    {
        foreach (self::COLOURS as $word => $english) {
            // Bengali and Banglish add endings to a colour ("কালোটা", "kalo ta").
            $normalized = preg_replace('/(?<![\p{L}\p{M}])'.preg_quote($word, '/').'(?:টা|টি|গুলো|টার|ta|ti|gulo)?(?![\p{L}\p{M}])/u', $english, $normalized) ?? $normalized;
        }

        return $normalized;
    }
}
