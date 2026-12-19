<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

/**
 * Universal shopping concepts ("rechargeable", "waterproof", "for travelling",
 * "for children"): what customers say in English, Bengali and Banglish, and the
 * words a product listing would use to state the same thing. Nothing here names
 * a product, category or brand, so it never changes when the catalogue does.
 *
 * A concept only says what to look for. Whether a product has the feature is
 * decided from that product's own data (InternalAiProductFacts), never from here.
 */
final class InternalAiFeatureConcepts
{
    /**
     * concept => [ask: how customers say it (single words match as whole words,
     * several words as a phrase), data: words a listing would use].
     *
     * @var array<string, array{ask: list<string>, data: list<string>}>
     */
    public const CONCEPTS = [
        'rechargeable' => [
            'ask' => ['rechargeable', 'rechargable', 'recharge', 'charge diye', 'charge e', 'charge kore', 'charging', 'battery', 'ব্যাটারি', 'চার্জ দিয়ে', 'চার্জ করে', 'চার্জে', 'রিচার্জেবল', 'রিচার্জ', 'batteri', 'battery te'],
            'data' => ['rechargeable', 'recharge', 'usb', 'charging', 'charge', 'battery', 'type-c', 'type c', 'lithium'],
        ],
        'waterproof' => [
            'ask' => ['waterproof', 'water proof', 'water resistant', 'water-resistant', 'splash proof', 'ওয়াটারপ্রুফ', 'পানিরোধী', 'পানি প্রতিরোধী', 'পানিতে', 'pani proof', 'panir', 'pani te', 'waterproofing'],
            'data' => ['waterproof', 'water resistant', 'water-resistant', 'ipx', 'ip67', 'ip68', 'ip65', 'ip66', 'splash'],
        ],
        'portable' => [
            'ask' => ['portable', 'travel', 'travelling', 'traveling', 'trip', 'carry it', 'carry around', 'easy to carry', 'to carry', 'carrying', 'pocket', 'lightweight', 'light weight', 'ট্রাভেল', 'ভ্রমণ', 'বহনযোগ্য', 'পকেট', 'সাথে নিয়ে', 'সঙ্গে নিয়ে', 'নিয়ে যাওয়া', 'নিয়ে ঘুরতে', 'ছোট', 'hate niye', 'sathe niye', 'bohonjogyo', 'chhoto', 'choto', 'ghurte', 'ghurar'],
            'data' => ['portable', 'lightweight', 'light weight', 'travel', 'carry', 'pocket'],
        ],
        'wireless' => [
            'ask' => ['wireless', 'bluetooth', 'wifi', 'wi-fi', 'cordless', 'ওয়্যারলেস', 'ওয়ারলেস', 'ব্লুটুথ', 'তারবিহীন', 'তার ছাড়া', 'tar chara', 'tarbihin', 'bina tare'],
            'data' => ['wireless', 'bluetooth', 'wifi', 'wi-fi', 'cordless'],
        ],
        'material' => [
            'ask' => ['material', 'made of', 'made from', 'made out of', 'fabric', 'মেটেরিয়াল', 'ম্যাটেরিয়াল', 'উপাদান', 'কিসের তৈরি', 'কী দিয়ে তৈরি', 'কি দিয়ে তৈরি', 'কিসের বানানো', 'kisher tori', 'ki diye tori', 'kisher banano', 'konta diye banano'],
            'data' => ['material', 'made of', 'made from', 'cotton', 'leather', 'plastic', 'metal', 'steel', 'stainless', 'aluminium', 'aluminum', 'wood', 'wooden', 'silicone', 'rubber', 'glass', 'ceramic', 'polyester', 'nylon', 'fabric', 'canvas', 'abs'],
        ],
        'dimensions' => [
            'ask' => ['dimension', 'dimensions', 'how big', 'how large', 'how tall', 'how long is', 'length', 'width', 'height', 'মাপ', 'আকার', 'কত বড়', 'কতটা বড়', 'লম্বা', 'চওড়া', 'maap', 'akar', 'koto boro', 'kototuku boro'],
            'data' => ['dimension', 'dimensions', 'length', 'width', 'height', 'cm', 'mm', 'inch', 'inches'],
        ],
        'weight' => [
            'ask' => ['weight', 'weigh', 'how heavy', 'heavy', 'ওজন', 'কত ভারী', 'ভারী', 'wojon', 'ojon', 'bhari'],
            'data' => ['weight', 'weigh', 'kg', 'gram', 'grams', 'lb', 'lbs'],
        ],
        'capacity' => [
            'ask' => ['capacity', 'mah', 'ক্ষমতা', 'ধারণক্ষমতা', 'kshomota', 'khomota', 'dharon khomota'],
            'data' => ['capacity', 'mah', 'litre', 'liter', 'ml', 'gb', 'tb'],
        ],
        'power' => [
            'ask' => ['watt', 'watts', 'voltage', 'wattage', 'ওয়াট', 'ভোল্ট', 'পাওয়ার কত', 'power rating', 'power consumption'],
            'data' => ['power', 'watt', 'watts', 'voltage', 'volt', 'volts'],
        ],
        'warranty' => [
            'ask' => ['warranty', 'guarantee', 'warrenty', 'waranty', 'ওয়ারেন্টি', 'গ্যারান্টি', 'গ্যারেন্টি', 'warenty', 'garanti', 'guaranty'],
            'data' => ['warranty', 'guarantee', 'guaranty'],
        ],
        'speed' => [
            'ask' => ['speed', 'speeds', 'rpm', 'স্পিড', 'গতি', 'speed settings'],
            'data' => ['speed', 'speeds', 'rpm'],
        ],
        'compatibility' => [
            'ask' => ['compatible', 'compatibility', 'works with', 'support', 'supports', 'কম্প্যাটিবল', 'সাপোর্ট করে', 'সাপোর্ট', 'kaj kore', 'compatible kina'],
            'data' => ['compatible', 'compatibility', 'supports', 'works with', 'fits', 'android', 'ios', 'iphone', 'windows'],
        ],
        'kids' => [
            'ask' => ['kids', 'kid', 'children', 'child', 'baby', 'babies', 'toddler', 'বাচ্চা', 'বাচ্চাদের', 'শিশু', 'শিশুদের', 'ছেলেমেয়ে', 'bachcha', 'baccha', 'bachchader', 'shishu', 'shishuder'],
            'data' => ['kids', 'kid', 'children', 'child', 'baby', 'toddler'],
        ],
        'office' => [
            'ask' => ['office', 'desk', 'workspace', 'অফিস', 'অফিসের', 'অফিসে', 'ডেস্ক', 'officer jonno', 'office er'],
            'data' => ['office', 'desk', 'workspace', 'work', 'study'],
        ],
    ];

    /**
     * The concepts a message asks about, each with the words to look for in a listing.
     *
     * @return array<string, list<string>>
     */
    public static function detect(string $text): array
    {
        $text = mb_strtolower($text);
        $tokens = InternalAiText::tokens($text);
        $found = [];

        foreach (self::CONCEPTS as $concept => $words) {
            foreach ($words['ask'] as $word) {
                $hit = str_contains($word, ' ')
                    ? str_contains($text, $word)
                    : self::hasToken($tokens, $word);

                if ($hit) {
                    $found[$concept] = $words['data'];

                    break;
                }
            }
        }

        return $found;
    }

    /** @return list<string> Every single word a message uses to ask about a concept. */
    public static function askWords(string $text): array
    {
        $words = [];

        foreach (InternalAiText::tokens(mb_strtolower($text)) as $token) {
            foreach (self::CONCEPTS as $concept) {
                foreach ($concept['ask'] as $word) {
                    if (! str_contains($word, ' ') && self::tokenIs($token, $word)) {
                        $words[$token] = true;
                    }
                }
            }
        }

        // Words of the multi-word phrases the message contains.
        foreach (self::CONCEPTS as $concept) {
            foreach ($concept['ask'] as $word) {
                if (str_contains($word, ' ') && str_contains(mb_strtolower($text), $word)) {
                    foreach (InternalAiText::tokens($word) as $part) {
                        $words[$part] = true;
                    }
                }
            }
        }

        return array_keys($words);
    }

    /** @param  list<string>  $tokens */
    private static function hasToken(array $tokens, string $word): bool
    {
        foreach ($tokens as $token) {
            if (self::tokenIs($token, $word)) {
                return true;
            }
        }

        return false;
    }

    private static function tokenIs(string $token, string $word): bool
    {
        return in_array($word, InternalAiText::forms($token), true);
    }
}
