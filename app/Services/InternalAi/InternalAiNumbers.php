<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

/** Quantities and budgets in English, Bengali and Banglish. Bangla digits are already 0-9. */
class InternalAiNumbers
{
    private const WORDS = [
        'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10,
        'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17,
        'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20,
        'ekta' => 1, 'ekti' => 1, 'dui' => 2, 'duita' => 2, 'duto' => 2, 'duiti' => 2, 'tinta' => 3, 'tinti' => 3, 'charta' => 4, 'charti' => 4,
        'pachta' => 5, 'panchta' => 5, 'choyta' => 6, 'chhoyta' => 6, 'shatta' => 7, 'atta' => 8, 'noyta' => 9, 'dosta' => 10, 'doshta' => 10,
        'একটা' => 1, 'একটি' => 1, 'এক' => 1, 'দুই' => 2, 'দুইটা' => 2, 'দুইটি' => 2, 'দুটা' => 2, 'দুটি' => 2, 'দুটো' => 2,
        'তিন' => 3, 'তিনটা' => 3, 'তিনটি' => 3, 'চার' => 4, 'চারটা' => 4, 'চারটি' => 4, 'পাঁচ' => 5, 'পাঁচটা' => 5, 'পাঁচটি' => 5,
        'ছয়' => 6, 'ছয়টা' => 6, 'সাত' => 7, 'সাতটা' => 7, 'আট' => 8, 'আটটা' => 8, 'নয়টা' => 9, 'দশ' => 10, 'দশটা' => 10, 'দশটি' => 10,
    ];

    private const UNIT = '(?:x|pcs?|pieces?|units?|copies|ta|ti|টা|টি|খানা|পিস)';

    /**
     * Every quantity the message states, and the message without them. Two
     * different numbers mean the quantity is not clear.
     *
     * @return array{quantities: list<int>, rest: string}
     */
    public function quantities(string $text): array
    {
        $found = [];
        $take = function (string $pattern, callable $value) use (&$text, &$found): void {
            $text = preg_replace_callback($pattern, function (array $match) use (&$found, $value): string {
                $found[] = $value($match);

                return ' ';
            }, $text) ?? $text;
        };

        // "x2"
        $take('/(?<![\p{L}\p{N}\-])x\s*(\d{1,4})(?![\p{L}\p{N}])/u', fn (array $m): int => (int) $m[1]);
        // "2 pcs", "2ta", "২টা"
        $take('/(?<![\p{L}\p{N}\-.])(\d{1,4})\s*'.self::UNIT.'(?![\p{L}\p{M}\p{N}])/u', fn (array $m): int => (int) $m[1]);

        $words = implode('|', array_map(fn (string $word): string => preg_quote($word, '/'), array_keys(self::WORDS)));
        $take('/(?<![\p{L}\p{M}\p{N}\-])('.$words.')(?:\s*'.self::UNIT.')?(?![\p{L}\p{M}\p{N}\-])/u', fn (array $m): int => self::WORDS[$m[1]]);

        // A bare number, unless it names a size.
        $take('/(?<!size )(?<!সাইজ )(?<![\p{L}\p{M}\p{N}\-.])(\d{1,4})(?![\p{L}\p{M}\p{N}\-.])/u', fn (array $m): int => (int) $m[1]);

        return ['quantities' => array_values(array_unique($found)), 'rest' => $text];
    }

    /** Bengali number words that multiply: "পাঁচশো" 500, "দুই হাজার" 2000, "দেড় হাজার" 1500. */
    private const MULTIPLIED = ['শো' => 100, 'শ' => 100, 'sho' => 100, 'hundred' => 100, 'হাজার' => 1000, 'hajar' => 1000, 'hazar' => 1000, 'thousand' => 1000];

    private const HALVES = ['দেড়' => 1.5, 'dhed' => 1.5, 'আড়াই' => 2.5, 'arai' => 2.5];

    /** "1,000" → "1000", "5k", "৫ হাজার" and "পাঁচশো" → "5000" and "500". */
    public function expand(string $text): string
    {
        $text = str_replace(['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], $text);
        $text = preg_replace('/(?<=\d),(?=\d{2,3}(?!\d))/', '', $text) ?? $text;
        $units = implode('|', array_map(fn (string $unit): string => preg_quote($unit, '/'), array_keys(self::MULTIPLIED)));

        // "পাঁচশো", "দুই হাজার", "দেড় হাজার": a number word, then what multiplies it.
        $words = implode('|', array_map(fn (string $word): string => preg_quote($word, '/'), [...array_keys(self::WORDS), ...array_keys(self::HALVES)]));
        $text = preg_replace_callback(
            '/(?<![\p{L}\p{M}])('.$words.')\s*('.$units.')(?:ের|er(?![\p{L}\p{M}]))?(?![\p{L}\p{M}])/u',
            fn (array $m): string => (string) (int) round((self::WORDS[$m[1]] ?? self::HALVES[$m[1]]) * self::MULTIPLIED[$m[2]]),
            $text,
        ) ?? $text;

        // "500/-" is the way Bangladeshi shops write a price.
        $text = preg_replace('/(?<![\d.])(\d+(?:\.\d+)?)\s*\/-/u', '$1 taka', $text) ?? $text;

        return preg_replace_callback(
            '/(\d+(?:\.\d+)?)\s*(?:k(?![\p{L}\p{N}])|thousand|hajar|hazar|হাজার)(?:ের|er(?![\p{L}\p{M}]))?/u',
            fn (array $m): string => (string) (int) round((float) $m[1] * 1000),
            $text,
        ) ?? $text;
    }

    private const MONEY = '\s*(?:৳|tk\.?|taka|takar|takay|bdt|টাকা|টাকার|টাকায়)?\s*';

    /**
     * The expressions that state a budget, as [kind, pattern]. A one-digit
     * budget counts only after "under" and the like, or with a money word.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function budgetPatterns(): array
    {
        $money = self::MONEY;
        $tk = '(?:৳|tk\b|taka|takar|takay|bdt|টাকা)';
        $number = '(?<!\d)(\d{2,7}|\d(?=\s*'.$tk.'))(?!\d)';

        $patterns = [
            ['between', '/(\d{2,7})'.$money.'(?:-|–|to|and|theke|থেকে)\s*(?:৳|tk\.?)?\s*(\d{2,7})/u'],
            // "not more than 1000" and "1000 এর বেশি নয়" are ceilings, so they come before the floors.
            ['max', '/(?:not more than|no more than|at most|maximum of|maximum|সর্বোচ্চ|sorboccho)'.$money.'(\d{2,7})/u'],
            ['max', '/(\d{2,7})'.$money.'(?:er |এর |র )?(?:বেশি|beshi|besi)\s*(?:নয়|না|noy|na)(?![\p{L}\p{M}])/u'],
            ['min', '/(?<!not )(?<!no )(?:over|above|more than|at least|minimum|starting from|starts from|সর্বনিম্ন|sornonimno)'.$money.'(\d{2,7})/u'],
            ['min', '/(\d{2,7})'.$money.'(?:er |এর |র )?(?:upore|beshi|উপরে|বেশি|ওপরে|above|over|and above|or more|plus|theke shuru|থেকে শুরু)(?!\s*(?:নয়|না|noy|na)(?![\p{L}\p{M}]))/u'],
            ['max', '/\b(?:get|buy)\b.*\b(?:with|for|in)\s*(\d{3,7})\b/u'],
            ['max', '/(?:under|below|less than|within|max(?:imum)?|up ?to|budget(?: is| of)?|i have|i got|my budget is)'.$money.'(\d{1,7})/u'],
            ['around', '/(?:around|about|roughly|approx\.?|approximately|প্রায়|আশেপাশে|আশপাশে|কাছাকাছি|prai|ashepashe|kachakachi)'.$money.'(\d{3,7})/u'],
            ['around', '/(\d{3,7})\s*'.$tk.'\s*(?:er |এর |র )?(?:আশেপাশে|আশপাশে|কাছাকাছি|মতো|মত|প্রায়|ashepashe|kachakachi|moto|mato|prai)(?![\p{L}\p{M}])/u'],
            ['max', '/'.$number.$money.'(?:er |e )?(?:kom|কম)(?: e| এ|ে)?(?![\p{L}\p{M}])/u'],
            ['max', '/'.$number.$money.'(?:er )?(?:moddhe|modhe|moddhey|niche|vitore|bhitore|within|or less|মধ্যে|মাঝে|নিচে|নীচে|ভিতরে|ভেতরে)/u'],
            ['max', '/(?:budget|বাজেট)\D{0,10}(\d{2,7})/u'],
            ['max', '/(\d{2,7})\s*'.$tk.'?\s*(?:budget|বাজেট)/u'],
        ];

        // A number of eight digits or more is not cut down to seven.
        return array_map(fn (array $pattern): array => [$pattern[0], preg_replace('/\(\\\\d\{(\d),7\}\)/', '(?<!\\d)(\\d{$1,7})(?!\\d)', $pattern[1])], $patterns);
    }

    /** The message with every budget phrase removed, so its numbers are not mistaken for quantities. */
    public function withoutBudget(string $text): string
    {
        $text = $this->expand($text);

        foreach ($this->budgetPatterns() as [, $pattern]) {
            $text = preg_replace($pattern, ' ', $text) ?? $text;
        }

        return $text;
    }

    /** @return array{min: ?float, max: ?float} */
    public function budget(string $text): array
    {
        $text = $this->expand($text);
        $min = null;
        $max = null;

        foreach ($this->budgetPatterns() as [$kind, $pattern]) {
            if (preg_match($pattern, $text, $m) !== 1) {
                continue;
            }

            if ($kind === 'between') {
                return ['min' => (float) min($m[1], $m[2]), 'max' => (float) max($m[1], $m[2])];
            }

            if ($kind === 'around' && $min === null && $max === null) {
                // "around 800" is a range, not a promise: a fifth either side.
                $min = (float) round((float) $m[1] * 0.8);
                $max = (float) round((float) $m[1] * 1.2);

                continue;
            }

            if ($kind === 'min' && $min === null) {
                $min = (float) $m[1];
            } elseif ($kind === 'max' && $max === null) {
                $max = (float) $m[1];
            }
        }

        // A bare "৳500" is a ceiling only when no minimum was given.
        if ($max === null && $min === null && preg_match('/৳\s*(\d{2,7})/u', $text, $m) === 1) {
            $max = (float) $m[1];
        }

        return ['min' => $min, 'max' => $max];
    }
}
