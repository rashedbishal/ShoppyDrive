<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

/**
 * Bengali spelling variation. Bengali has several letters that sound alike
 * (ি ী, ড় র, ন ণ, শ ষ স, ে া in speech), and people type words with a
 * different one, a doubled consonant or a half-letter where there is none
 * (দাম্ম, কিন্তে, পাউয়া). This maps such a spelling to the shop word it is
 * closest to.
 *
 * It is a correction of one word to one listed word, never a general
 * replacement:
 *  - only words on the list below are ever the target;
 *  - words of one or two letters are untouched, as are negations;
 *  - a word the catalogue uses (a product or brand name) is untouched (the
 *    caller checks that);
 *  - if two listed words would both fit, nothing is changed.
 */
class InternalAiBengali
{
    /** Shop words people mistype. Case, order and endings do not matter. */
    public const TARGETS = [
        'ঘড়ি', 'দাম', 'কিনতে', 'কিনব', 'কিনবো', 'চাই', 'দেখাও', 'দেখান', 'দেখাবেন', 'দেখতে', 'পাওয়া', 'যাবে', 'ডেলিভারি', 'চার্জ',
        'অর্ডার', 'বাতিল', 'ফেরত', 'রিটার্ন', 'পলিসি', 'কুপন', 'অফার', 'ডিসকাউন্ট', 'ছাড়', 'স্টক', 'আছে', 'সাজেস্ট', 'উপহার', 'গিফট',
        'টাকা', 'মধ্যে', 'ভালো', 'সস্তা', 'বেশি', 'জুতা', 'শার্ট', 'ব্যাগ', 'খেলনা', 'পেমেন্ট', 'বিকাশ', 'নগদ', 'রিভিউ', 'তুলনা',
        'কার্ট', 'আমার', 'আপনার', 'কোথায়', 'কীভাবে', 'কিভাবে', 'ফোন', 'মোবাইল', 'লাগবে', 'দিন', 'কত', 'বিস্তারিত', 'পণ্য', 'ঠিকানা',
        'শিপিং', 'ট্র্যাক', 'ক্যাশ', 'সাইজ', 'রঙ', 'কালো', 'সাদা', 'নীল', 'সবুজ', 'হলুদ', 'লাল', 'গোলাপি',
    ];

    /** Words that decide an answer's meaning; never altered, never a target. */
    public const NEVER = ['না', 'নেই', 'নাই', 'নয়', 'নি', 'নয়', 'হ্যাঁ', 'হ্যা', 'জি', 'জ্বি', 'বাদ', 'থাক', 'থাকুক', 'ছাড়া'];

    /** Endings Bengali puts on a word. */
    private const ENDINGS = ['গুলোর', 'গুলো', 'গুলি', 'টার', 'টির', 'টাকে', 'টা', 'টি', 'র', 'ের', 'কে', 'তে', 'য়', 'ে'];

    /** Bengali words people type in Latin letters in several ways. */
    public const BANGLISH_TARGETS = [
        'dekhao', 'dekhan', 'dekhaben', 'dekhacchi', 'chai', 'lagbe', 'valo', 'bhalo', 'sosta', 'sasta', 'ghori', 'kinbo', 'kinte', 'pathate',
        'koto', 'kothay', 'kivabe', 'taka', 'takar', 'moddhe', 'ferot', 'batil', 'jante', 'dokan', 'kichu', 'upohar', 'dhonnobad', 'ache',
        'dibo', 'nibo', 'parben', 'korbo', 'amar', 'apnar', 'ekhono', 'kobe', 'beshi', 'khub',
    ];

    /** @var array<string, string>|null skeleton => target */
    private static ?array $index = null;

    /** @var array<string, string>|null */
    private static ?array $latinIndex = null;

    /** The shop word this spelling was meant to be, or null when it needs no change. */
    public static function canonical(string $word): ?string
    {
        if (preg_match('/^\p{Bengali}+$/u', $word) !== 1 || mb_strlen($word) < 3 || in_array($word, self::NEVER, true)) {
            return null;
        }

        foreach (['', ...self::ENDINGS] as $ending) {
            if ($ending !== '' && ! str_ends_with($word, $ending)) {
                continue;
            }

            $stem = $ending === '' ? $word : mb_substr($word, 0, mb_strlen($word) - mb_strlen($ending));

            if (mb_strlen($stem) < 3) {
                continue;
            }

            $target = self::match($stem);

            if ($target !== null) {
                return $target === $stem ? null : $target.$ending;
            }
        }

        return null;
    }

    /** The Banglish word a Latin-letter spelling stands for ("dakhao" is not listed, "dekhaw" is "dekhao"), or null. */
    public static function banglish(string $word): ?string
    {
        if (preg_match('/^[a-z]{5,}$/', $word) !== 1) {
            return null;
        }

        if (self::$latinIndex === null) {
            $index = [];
            $clash = [];

            foreach (self::BANGLISH_TARGETS as $target) {
                $key = self::latinSkeleton($target);
                isset($index[$key]) && $index[$key] !== $target ? $clash[$key] = true : null;
                $index[$key] = $target;
            }

            self::$latinIndex = array_diff_key($index, $clash);
        }

        $target = self::$latinIndex[self::latinSkeleton($word)] ?? null;

        return $target !== null && $target !== $word && $target[0] === $word[0] ? $target : null;
    }

    /** Sounds that people spell differently ("bh"/"v", "ee"/"i", "w"/"o") are written one way. */
    public static function latinSkeleton(string $word): string
    {
        $word = strtr($word, ['bh' => 'v', 'ph' => 'f', 'kh' => 'k', 'gh' => 'g', 'dh' => 'd', 'th' => 't', 'ch' => 'c', 'sh' => 's', 'jh' => 'j',
            'mb' => 'nb', 'mp' => 'np', 'ee' => 'i', 'oo' => 'u', 'ou' => 'o', 'ow' => 'o', 'aw' => 'o', 'w' => 'o', 'y' => 'i', 'z' => 'j']);

        return preg_replace('/(.)\1+/', '$1', $word) ?? $word;
    }

    /** @return array<string, string> skeleton => target; words that would collide are left out. */
    public static function index(): array
    {
        if (self::$index !== null) {
            return self::$index;
        }

        $index = [];
        $clash = [];

        foreach (self::TARGETS as $target) {
            $key = self::skeleton($target);

            if (isset($index[$key]) && $index[$key] !== $target) {
                $clash[$key] = true;
            }

            $index[$key] = $target;
        }

        return self::$index = array_diff_key($index, $clash);
    }

    /** Letters that sound alike become one letter, half-letters and doubles go. */
    public static function skeleton(string $word): string
    {
        // ড় and ঢ় sound like র; a plain ড or ঢ sounds like দ.
        $word = strtr($word, ["\u{09A1}\u{09BC}" => "\u{09B0}", "\u{09A2}\u{09BC}" => "\u{09B0}"]);
        $word = strtr($word, [
            "\u{09C0}" => "\u{09BF}", "\u{09C2}" => "\u{09C1}", "\u{09A3}" => "\u{09A8}", "\u{09B7}" => "\u{09B8}", "\u{09B6}" => "\u{09B8}",
            "\u{09CE}" => "\u{09A4}", "\u{09AF}" => "\u{099C}", "\u{0993}" => "\u{0989}", "\u{09A1}" => "\u{09A6}", "\u{09A2}" => "\u{09A6}",
        ]);
        // The nukta and chandrabindu change a sound, not the word; the
        // hasanta joins letters ("ন্ত" is "নত" to a typist).
        $word = str_replace(["\u{09BC}", "\u{0981}", "\u{09CD}"], '', $word);

        return preg_replace('/(\p{Bengali})\1+/u', '$1', $word) ?? $word;
    }

    /**
     * The words of a vocabulary, ready for {@see nearest()}: each with its letters and with the case endings
     * a customer may have typed after it ("ঘড়ি" and "ঘড়ির"), so the work is done once, not per message.
     *
     * @param  list<string>  $vocabulary  Known Bengali words.
     * @return list<array{word: string, letters: list<string>, surface: string}>
     */
    public static function prepare(array $vocabulary): array
    {
        $prepared = [];

        foreach ($vocabulary as $word) {
            foreach (['', ...self::ENDINGS] as $ending) {
                // The stem's repeats are collapsed on its own, so "ঘর" + "র" is not read as "ঘর".
                $letters = [...self::letters($word), ...($ending === '' ? [] : mb_str_split($ending))];

                if (count($letters) >= 3) {
                    $prepared[] = ['word' => $word, 'letters' => $letters, 'surface' => $word.$ending];
                }
            }
        }

        return $prepared;
    }

    /**
     * The one known Bengali word that a mistyped one is a single edit away from: a dropped, added, wrong or
     * swapped letter or vowel sign ("ছতা", "ছাত", "ঘড়র" for "ছাতা", "ঘড়ির"). A change of consonant is only
     * allowed in words of six letters or more, so that a short real word ("বোল") is never turned into
     * another ("বোতল"). Two different words that would both fit mean no change.
     *
     * @param  list<array{word: string, letters: list<string>, surface: string}>  $prepared  From {@see prepare()}.
     */
    public static function nearest(string $word, array $prepared): ?string
    {
        if (preg_match('/^\p{Bengali}+$/u', $word) !== 1 || in_array($word, self::NEVER, true)) {
            return null;
        }

        $key = self::letters($word);
        $found = [];

        if (count($key) < 3) {
            return null;
        }

        foreach ($prepared as $entry) {
            // Already a listed form, with or without a case ending: nothing to correct.
            if ($entry['surface'] === $word) {
                return null;
            }

            $other = $entry['letters'];

            if ($other[0] !== $key[0] || abs(count($other) - count($key)) > 1) {
                continue;
            }

            $distance = self::distance($key, $other);

            if ($distance > 1 || ! self::onlyVowelsOrOneDroppedConsonant($key, $other) || (count($key) < 4 && ! self::lacksOnlyAVowelSign($key, $other))) {
                continue;
            }

            $found[$distance][implode('', $other)][] = $entry['word'];
        }

        if ($found === []) {
            return null;
        }

        // The closest spelling wins. Two listed forms with the same letters ("ঘড়ি" and "ঘড়ির", "ডেলিভারী"
        // and "ডেলিভারি") are one word, and the shortest is used; two different words are a tie.
        ksort($found);
        $closest = reset($found);

        if (count($closest) !== 1) {
            return null;
        }

        $words = reset($closest);
        usort($words, fn (string $a, string $b): int => mb_strlen($a) <=> mb_strlen($b));

        return $words[0];
    }

    /**
     * Whether a typed word and a listed word differ only in vowel signs, or by one consonant the typist left
     * out of a long word. A different consonant is a different word ("স্মার্ট" is not "স্কার্ট").
     *
     * @param  list<string>  $typed
     * @param  list<string>  $listed
     */
    private static function onlyVowelsOrOneDroppedConsonant(array $typed, array $listed): bool
    {
        $typedConsonants = self::consonants($typed);
        $listedConsonants = self::consonants($listed);

        if ($typedConsonants === $listedConsonants) {
            return true;
        }

        if (count($typed) < 6 || count($listedConsonants) !== count($typedConsonants) + 1) {
            return false;
        }

        foreach (array_keys($listedConsonants) as $index) {
            $without = $listedConsonants;
            unset($without[$index]);

            if (array_values($without) === $typedConsonants) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the typed letters are the listed ones with exactly one dependent vowel sign missing ("ছতা" for
     * "ছাতা"). A short typed word may only be completed this way, so that a real short word ("গান") is
     * never grown into another by an added vowel letter.
     *
     * @param  list<string>  $typed
     * @param  list<string>  $listed
     */
    private static function lacksOnlyAVowelSign(array $typed, array $listed): bool
    {
        if ($typed === $listed) {
            return true;
        }

        if (count($listed) !== count($typed) + 1) {
            return false;
        }

        foreach ($listed as $index => $letter) {
            if (preg_match('/^[\x{09BE}-\x{09CC}]$/u', $letter) === 1) {
                $without = $listed;
                unset($without[$index]);

                if (array_values($without) === $typed) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A word as comparable letters: nukta dropped (ড় and ড are one), the long and short vowel signs the
     * same, and a letter typed twice in a row once.
     *
     * @return list<string>
     */
    private static function letters(string $word): array
    {
        $word = \Normalizer::normalize($word, \Normalizer::FORM_D) ?: $word;
        $word = strtr(str_replace("\u{09BC}", '', $word), ["\u{09C0}" => "\u{09BF}", "\u{09C2}" => "\u{09C1}", "\u{0988}" => "\u{0987}", "\u{098A}" => "\u{0989}"]);
        $letters = [];

        foreach (mb_str_split($word) as $letter) {
            if ($letters === [] || end($letters) !== $letter) {
                $letters[] = $letter;
            }
        }

        return $letters;
    }

    /**
     * @param  list<string>  $letters
     * @return list<string>
     */
    private static function consonants(array $letters): array
    {
        return array_values(array_filter($letters, fn (string $letter): bool => preg_match('/^[\x{0995}-\x{09B9}\x{09CD}\x{09CE}]$/u', $letter) === 1));
    }

    /**
     * Edit distance between two letter lists, counting a swap of neighbours as one edit.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private static function distance(array $a, array $b): int
    {
        $rows = [];

        for ($i = 0; $i <= count($a); $i++) {
            for ($j = 0; $j <= count($b); $j++) {
                if ($i === 0 || $j === 0) {
                    $rows[$i][$j] = $i + $j;

                    continue;
                }

                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $rows[$i][$j] = min($rows[$i - 1][$j] + 1, $rows[$i][$j - 1] + 1, $rows[$i - 1][$j - 1] + $cost);

                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $rows[$i][$j] = min($rows[$i][$j], $rows[$i - 2][$j - 2] + 1);
                }
            }
        }

        return $rows[count($a)][count($b)];
    }

    private static function match(string $stem): ?string
    {
        $key = self::skeleton($stem);
        $index = self::index();

        if (isset($index[$key])) {
            return $index[$key];
        }

        // One vowel written as another (দাখাও for দেখাও).
        if (mb_strlen($key) < 5) {
            return null;
        }

        $found = [];

        foreach ($index as $candidate => $target) {
            if (mb_strlen($candidate) === mb_strlen($key) && self::onlyOneVowelDiffers($key, $candidate)) {
                $found[$target] = true;
            }
        }

        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    private static function onlyOneVowelDiffers(string $a, string $b): bool
    {
        $a = mb_str_split($a);
        $b = mb_str_split($b);
        $differences = 0;

        foreach ($a as $i => $letter) {
            if ($letter === $b[$i]) {
                continue;
            }

            if (preg_match('/^[\x{09BE}-\x{09CC}\x{0985}-\x{0994}]$/u', $letter.'') !== 1 || preg_match('/^[\x{09BE}-\x{09CC}\x{0985}-\x{0994}]$/u', $b[$i]) !== 1) {
                return false;
            }

            $differences++;
        }

        return $differences === 1;
    }

    /** Bengali consonants as the Latin consonant that carries the same sound; vowel signs are left out. */
    private const SOUNDS = [
        'ক' => 'k', 'খ' => 'k', 'গ' => 'g', 'ঘ' => 'g', 'ঙ' => 'n', 'চ' => 'c', 'ছ' => 'c', 'জ' => 'j', 'ঝ' => 'j', 'ঞ' => 'n',
        'ট' => 't', 'ঠ' => 't', 'ড' => 'd', 'ঢ' => 'd', 'ণ' => 'n', 'ত' => 't', 'থ' => 't', 'দ' => 'd', 'ধ' => 'd', 'ন' => 'n',
        'প' => 'p', 'ফ' => 'f', 'ব' => 'b', 'ভ' => 'v', 'ম' => 'm', 'য' => 'j', 'র' => 'r', 'ল' => 'l', 'শ' => 's', 'ষ' => 's',
        'স' => 's', 'হ' => 'h', 'ং' => 'n', 'ৎ' => 't',
    ];

    /**
     * The consonants of an English word written in Bengali letters
     * ("পাওয়ার" → "pwr"), or null when it has too few to compare.
     */
    public static function soundOfBengali(string $word): ?string
    {
        $word = str_replace(['ওয়', 'য়'], ['w', 'y'], $word);
        $sound = '';
        $characters = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        foreach ($characters as $index => $character) {
            // The "ya" after a joined consonant ("ব্যাংক") only softens the vowel.
            if ($character === 'য' && ($characters[$index - 1] ?? '') === '্') {
                continue;
            }

            $sound .= self::SOUNDS[$character] ?? ($character === 'w' ? 'w' : '');
        }

        return self::collapse($sound);
    }

    /** The consonants of an English word, spelt the way a Bengali speaker would hear it. */
    public static function soundOfEnglish(string $word): string
    {
        // A silent "gh" (night, light, bought) is not a sound.
        $word = preg_replace('/(?<=[aeiou])ght/', 't', mb_strtolower($word)) ?? $word;
        $word = strtr($word, ['tch' => 'c', 'ch' => 'c', 'sh' => 's', 'ph' => 'f', 'th' => 't', 'kh' => 'k', 'gh' => 'g', 'ck' => 'k', 'q' => 'k', 'x' => 'ks', 'z' => 'j', 'ng' => 'n']);
        $word = preg_replace(['/c(?=[eiy])/', '/g(?=[eiy])/'], ['s', 'j'], $word) ?? $word;
        $word = strtr($word, ['c' => 'k']);
        $word = preg_replace('/[aeiouyh\W\d]/', '', $word) ?? $word;

        return self::collapse($word);
    }

    private static function collapse(string $sound): string
    {
        return preg_replace('/(.)\1+/', '$1', $sound) ?? $sound;
    }

    /**
     * The one catalogue word that sounds like a Bengali spelling of it
     * ("ব্যাংক" → "bank"). Null when none or several do: a guess would
     * name a product the customer did not ask for.
     *
     * @param  array<string, list<string>>  $index  sound => English words
     */
    public static function englishWord(string $word, array $index): ?string
    {
        $sound = self::soundOfBengali($word);

        // A word that begins with a vowel ("উপরে", "above") is not an English word that begins with a consonant ("pro").
        $first = mb_substr($word, 0, 1);

        if ($sound === null || mb_strlen($sound) < 2 || mb_strlen($word) < 3 || (! isset(self::SOUNDS[$first]) && $first !== 'ও')) {
            return null;
        }

        $words = $index[strlen($sound) > 3 ? rtrim($sound, 's') : $sound] ?? [];

        // Several words share the consonants ("fan", "phone"): the first vowel sound of the spelling decides, or nothing does.
        if (count($words) > 1 && ($vowel = self::onlyVowelOfBengali($word)) !== null) {
            $single = fn (string $english): ?string => preg_match_all('/[aeiou]+/', preg_replace('/e$/', '', $english) ?? $english, $m) === 1 ? substr($m[0][0], 0, 1) : null;

            // Only when every candidate has a single vowel sound too ("fan", "phone"), never "night" against "natu".
            if (array_filter($words, fn (string $english): bool => $single($english) === null) === []) {
                $words = array_values(array_filter($words, fn (string $english): bool => $single($english) === $vowel));
            }
        }

        return count($words) === 1 ? $words[0] : null;
    }

    /** The one vowel a short Bengali spelling shows ("ফ্যান" a, "ফোন" o); null when it shows none or several. */
    private static function onlyVowelOfBengali(string $word): ?string
    {
        $signs = ['া' => 'a', 'ি' => 'i', 'ী' => 'i', 'ু' => 'u', 'ূ' => 'u', 'ে' => 'e', 'ৈ' => 'e', 'ো' => 'o', 'ৌ' => 'o'];
        $found = [];

        foreach (mb_str_split($word) as $character) {
            if (isset($signs[$character])) {
                $found[] = $signs[$character];
            } elseif (preg_match('/[অআইঈউঊএঐওঔ]/u', $character) === 1) {
                return null;
            }
        }

        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * @param  list<string>  $words  English words of the catalogue
     * @return array<string, list<string>> sound => words (singular and plural forms count once)
     */
    public static function soundIndex(array $words): array
    {
        $index = [];

        foreach ($words as $word) {
            $word = (string) $word;

            if (strlen($word) < 3 || preg_match('/^[a-z]+$/', $word) !== 1) {
                continue;
            }

            $sound = self::soundOfEnglish($word);
            $sound = strlen($sound) > 3 ? rtrim($sound, 's') : $sound;

            if (strlen($sound) >= 2 && ! in_array($word, $index[$sound] ?? [], true) && ! in_array(rtrim($word, 's'), $index[$sound] ?? [], true)) {
                $index[$sound][] = $word;
            }
        }

        return $index;
    }
}
