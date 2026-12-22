<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

/**
 * Whether a message, sent in the middle of an ordering (or address, or phone) conversation, is the
 * customer leaving it instead of answering the question that was asked. It is checked before any
 * answer is read as a name, a phone number or an address, whichever of them is being asked for, and
 * it only ever runs while such a conversation is active: outside one, "cancel" and "stop" keep
 * their ordinary meaning.
 *
 * Two kinds of exit are told apart. A strong one says that the order itself is off ("cancel",
 * "I don't want to order", "অর্ডার করবো না", "order korbo na"). A soft one ("থাক", "ar lagbe na",
 * "stop", "never mind") also means "no more" when the customer was asked whether they want to
 * add another product, so it only leaves the conversation at the other steps.
 *
 * A message is an exit only when all of it is: an exit phrase with, at most, a few filler words
 * around it. A name, an address or a product that merely contains such a word ("Thakur", "Bus Stop
 * Road", "noise cancelling earbuds") is never one. Common typing slips in the longer English words
 * ("cancle", "ordr", "forgit") and Bengali spellings of "order" are read as the word they were
 * meant to be; the short words are matched exactly.
 */
final class InternalAiFlowExit
{
    /** Words that may follow an exit word without adding anything of their own. */
    private const TAIL = '(?:\s+(?:it|this|that|all|everything|my|the|a|an|order|orders|process|ordering|purchase|checkout|please|pls|plz|now|whole|thing|entire|request|buying|here|too|and|anymore|any more|koro|korun|kore|den|dao|din|deo|dite|korte|chai|chacchi|ami|amar|ekhon|ekhoni|ei|eta|sob|shob|hok|bhai|vai|apu|sir))*';

    private const LEAD = '(?:(?:ok|okay|oh|hey|hi|sorry|actually|well|just|then|no|nah|hm|hmm|bhai|vai|apu|sir|please|pls|plz|ওহ|আচ্ছা|ভাই|আপু|প্লিজ|দয়া করে|না)\s+)*';

    private const END = '(?:\s+(?:please|pls|plz|thanks|thank you|bhai|vai|apu|sir|ধন্যবাদ|ভাই|আপু|প্লিজ|দয়া করে|আপনারা|এখন))*';

    private const MAX_WORDS = 10;

    /**
     * @param  string  $text  The customer's message.
     * @param  bool  $soft  Whether a plain "I need nothing more" counts (not while asking "any more
     *                      products?", where it answers the question and the order goes on).
     */
    public static function wants(string $text, bool $soft = true): bool
    {
        $clauses = [];

        foreach (preg_split('/[,;.!?।\n]+/u', $text) ?: [] as $part) {
            $clause = self::canonical($part);

            // "no," "ok," "sorry," on their own add nothing.
            if ($clause === '' || preg_match('/^'.self::LEAD.'$/u', $clause.' ') === 1) {
                continue;
            }

            $clauses[] = $clause;
        }

        if ($clauses === [] || count(explode(' ', implode(' ', $clauses))) > self::MAX_WORDS) {
            return false;
        }

        foreach ($clauses as $clause) {
            $kind = self::kind($clause);

            if ($kind === null || ($kind === 'negative' && ! $soft)) {
                return false;
            }
        }

        return true;
    }

    /** 'strong' (the order is off), 'stop' (leave it), 'negative' (nothing more is needed) or null. */
    private static function kind(string $clause): ?string
    {
        $kinds = ['strong' => self::strong(), 'stop' => self::stop(), 'negative' => self::negative()];

        foreach ($kinds as $kind => $patterns) {
            foreach ($patterns as $core) {
                if (preg_match('/^'.self::LEAD.'(?:'.$core.')'.self::END.'$/u', $clause) === 1) {
                    return $kind;
                }
            }
        }

        return self::aboutProduct($clause) ? 'strong' : null;
    }

    /**
     * A refusal that names what was being bought ("I don't want to order the watch", "এই পণ্যটা আর
     * অর্ডার করবো না", "I changed my mind about this product"). Naming a product is fine; asking for
     * a different one, or for a change of the selection, is not a refusal of the whole order.
     */
    private static function aboutProduct(string $clause): bool
    {
        if (preg_match('/\b(?:but|instead|rather|except|only|other|another|different|change|replace|remove|delete|swap|exchange|more|less|add|bigger|smaller|size|colou?r)\b|বরং|তবে|কিন্তু|ছাড়া|শুধু|অন্য|বদলে দিন|পরিবর্তন করুন|কমান|বাড়ান/u', $clause) === 1) {
            return false;
        }

        $thing = '(?:\S+ ){0,5}';
        $lead = '(?:i |we |ami |amra )?';

        return array_any([
            // English
            '(?:i |we )?(?:do not|dont|will not|wont|am not going to|im not going to|not going to|no longer) (?:want |need |wish |going |plan )?(?:to )?(?:order|buy|purchase) '.$thing.'?\S+',
            '(?:i |we )?(?:am |im )?(?:not|no longer) (?:ordering|buying|purchasing) '.$thing.'?\S+',
            '(?:i |we )?(?:have |ive )?changed (?:my|our) mind(?: about| on| regarding| for| with)? '.$thing.'?\S+',
            '(?:i |we )?(?:want|wanna|need|would like|wish|like) to cancel '.$thing.'?(?:order|purchase)',
            'cancel '.$thing.'?(?:order|purchase)',
            // Bengali
            '(?:\S+ ){0,6}order (?:করবো|করব|দিবো|দিব|নিবো|নিব|কিনবো|কিনব|করতে চাই|নিতে চাই|কিনতে চাই) ?(?:না|নাহ)',
            '(?:\S+ ){0,6}(?:কিনবো|কিনব|নিবো|নিব|নেবো|নেব) ?(?:না|নাহ)',
            '(?:\S+ ){0,5}order (?:বাতিল|বাদ|ক্যান্সেল|cancel)',
            // Banglish
            '(?:\S+ ){0,6}order (?:korbo|korbona|korina|korchi|dibo|debo|nibo|nebo|kinbo|korte chai|nite chai) ?(?:na|nah)',
            '(?:\S+ ){0,5}order (?:cancel|bad|batil|bondho)(?: (?:dao|den|din|deo|koro|korun))?',
        ], static fn (string $pattern): bool => preg_match('/^'.self::LEAD.'(?:'.$pattern.')'.self::END.'$/u', $clause) === 1);
    }

    /** @return list<string> Patterns for leaving the order altogether. */
    private static function strong(): array
    {
        $t = self::TAIL;
        $negation = '(?:i |we |ami |amra )?(?:do not|dont|will not|wont|am not going to|im not going to|not going to|never will|no longer|not)';

        return [
            // English
            'cancel'.$t,
            'order cancel'.$t,
            '(?:i |we )?(?:want|wanna|need|would like|wish|like) to cancel'.$t,
            '(?:i |we )?(?:want|wanna|need|would like) (?:to )?(?:cancel|stop)'.$t,
            $negation.' (?:want|need|wish|going|plan)? ?(?:to )?(?:order|buy|purchase|continue|proceed|place|go on|go ahead)'.$t,
            $negation.' (?:want|need|wish) (?:it|this|that|anything|any|any more|anymore)'.$t,
            '(?:i )?(?:am |im )?(?:not|no longer) (?:ordering|buying|purchasing|interested|want|need)'.$t,
            '(?:i |we )?(?:have |ive )?changed (?:my|our) mind'.$t,
            'change of mind',
            'start over',
            'restart'.$t,
            // Bengali
            '(?:আমি |আমার |আর )?(?:order )?(?:বাতিল|ক্যান্সেল|ক্যানসেল|cancel)(?: (?:order|করুন|করো|করেন|কর|করে|দিন|দাও|দেন|করতে|চাই|চাচ্ছি|করবো|করব|হোক|করছি|আমি|আমার|এটা|এই|সব|এখন))*',
            '(?:আমি |আমার |আর )?order (?:বাদ|বাতিল)(?: (?:দাও|দেন|দিন|দেও|দিয়ে|দে|করুন|করো))*',
            '(?:আমি |আমার |আর |এখন )?(?:order |এটা |এটি |ওটা |কিছু )?(?:করবো|করব|করবনা|করছি|করতে চাই|করতে চাচ্ছি|দিবো|দিব|দেবো|দেব|দিতে চাই|কিনবো|কিনব|কিনতে চাই|কিনতে চাচ্ছি|নিবো|নিব|নেবো|নেব|নিতে চাই|নিতে চাচ্ছি) ?(?:না|নাহ)(?: (?:আমি|আর|এখন))?',
            '(?:আমি |আমার )?(?:মন|মত) (?:বদলে|বদলাইছি|পাল্টে|পরিবর্তন)\S*(?: (?:ফেলেছি|ফেলেছি|গেছে|গেছি|করেছি|করেছি))?',
            // Banglish
            '(?:ami |ar )?order (?:korbo|korbona|korina|korchi|korsi|dibo|debo|nibo|nebo|kinbo|kinte chai|korte chai|korte parbo|nite chai|dite chai) ?(?:na|nah)',
            'order (?:bad|batil|bondho|cancel)(?: (?:dao|den|din|deo|koro|korun|kore den|kore dao|kore din))?',
            '(?:amar |ami )?(?:mon|mot) (?:bodle|bodlai|bodlaisi|bodlalam|badle|poltaisi|poltechi)(?: (?:gechi|geche|gese|fela|feli))?',
        ];
    }

    /** @return list<string> Patterns for leaving it ("stop", "never mind", "থাক", "বাদ দাও"). */
    private static function stop(): array
    {
        return [
            '(?:stop|stoop|stopp|quit|exit|abort)'.self::TAIL,
            'end (?:it|this|the order|order|ordering|the process)',
            '(?:nevermind|never mind|nvm)'.self::TAIL,
            'forget (?:it|this|that|about it|about this|all about it|the order|order)',
            '(?:leave|skip|drop) (?:it|this)',
            '(?:maybe |not )?(?:later|some other time|another time)|not (?:now|today)',
            'থাক(?: না| থাক|ুক)?|না থাক',
            'বাদ (?:দাও|দেন|দিন|দেও|দে|দিয়ে দিন|দিয়ে দাও|দেন না|দাও না)',
            '(?:ছেড়ে|রেখে) (?:দিন|দাও|দেন)',
            '(?:থামুন|থামো|থামান|থামাও)',
            'বন্ধ (?:করুন|করো|করেন|কর|করে দিন|করে দাও)',
            'thak(?: na| thak|uk)?|na thak',
            'bad (?:dao|den|din|deo|de)(?: na)?',
            '(?:thamo|thamen|thamun|bondho)(?: (?:koro|korun|den|dao|din|deo))?',
            'cancel korte chai',
        ];
    }

    /**
     * @return list<string> Patterns that say nothing more is needed. They leave the conversation
     *                      anywhere except at "any more products?", where they are the answer "no".
     */
    private static function negative(): array
    {
        return [
            'no thanks?',
            '(?:আমি |আমার |আর )*(?:আর )?(?:লাগবে|দরকার|প্রয়োজন|চাই) ?(?:না|নেই|নাই|নাহ)',
            '(?:amar |ami |ar )*(?:kichu )?dorkar (?:nai|nei|nay|ni|nae)',
            '(?:amar |ami |ar )*(?:ar )?(?:kichu )?lagbe ?(?:na|nah)',
            '(?:ami |ar )*(?:kinbo|nibo|nebo|dibo|debo) ?(?:na|nah)',
            '(?:ami |amar )?chai ?(?:na|nah)',
        ];
    }

    /** The message as lower-case words, with the common slips of the longer words put right. */
    private static function canonical(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = str_replace(["'", '’', '`'], '', $text);
        $text = preg_replace('/[^\p{L}\p{M}\p{N}\s]+/u', ' ', $text) ?? $text;
        // A key held down: "cancelll", "pleeease".
        $text = preg_replace('/([a-z])\1{2,}/u', '$1$1', $text) ?? $text;
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_map(self::word(...), $words));
    }

    private static function word(string $word): string
    {
        if (preg_match('/^(?:অ|আ)র্?ডা?র/u', $word) === 1) {
            return 'order';
        }

        if (preg_match('/^[a-z]+$/', $word) !== 1) {
            return $word;
        }

        return match (true) {
            in_array($word, ['canceled', 'cancelled', 'cancelling', 'canceling'], true) => 'cancel',
            strlen($word) >= 5 && strlen($word) <= 7 && self::distance($word, 'cancel') <= 1 => 'cancel',
            in_array($word, ['orders', 'odar', 'odor', 'oder', 'ordar', 'ordr', 'odr', 'orar'], true) => 'order',
            strlen($word) >= 4 && strlen($word) <= 6 && self::distance($word, 'order') <= 1 && $word !== 'older' => 'order',
            strlen($word) >= 5 && strlen($word) <= 7 && self::distance($word, 'forget') <= 1 => 'forget',
            in_array($word, ['dnt', 'donot'], true) => 'dont',
            in_array($word, ['mynd', 'minde'], true) => 'mind',
            default => $word,
        };
    }

    /** Edit distance counting a swap of two neighbouring letters as one edit. */
    private static function distance(string $a, string $b): int
    {
        $rows = [];

        for ($i = 0; $i <= strlen($a); $i++) {
            for ($j = 0; $j <= strlen($b); $j++) {
                if ($i === 0 || $j === 0) {
                    $rows[$i][$j] = $i + $j;

                    continue;
                }

                $rows[$i][$j] = min($rows[$i - 1][$j] + 1, $rows[$i][$j - 1] + 1, $rows[$i - 1][$j - 1] + ($a[$i - 1] === $b[$j - 1] ? 0 : 1));

                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $rows[$i][$j] = min($rows[$i][$j], $rows[$i - 2][$j - 2] + 1);
                }
            }
        }

        return $rows[strlen($a)][strlen($b)];
    }
}
