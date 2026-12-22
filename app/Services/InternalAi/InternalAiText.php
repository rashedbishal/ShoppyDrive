<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

/**
 * Word splitting that works for Bengali. `\b` is not used on Bengali text: a
 * word that ends in a vowel sign (না) has no boundary after it.
 */
class InternalAiText
{
    /** Case endings Bengali attaches to a word (অর্ডারটি, কার্টে). */
    private const ENDINGS = ['গুলো', 'টির', 'টার', 'টি', 'টা', 'খানা', 'ের', 'র', 'ে'];

    /** @return list<string> */
    public static function tokens(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{M}\p{N}\'\-]+/u', str_replace(['’', '‘'], "'", $text), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter(
            array_map(fn (string $word): string => trim($word, "'-"), $words),
            fn (string $word): bool => $word !== '',
        ));
    }

    /** @return list<string> The token, and the token without a Bengali ending. */
    public static function forms(string $token): array
    {
        $forms = [$token];

        foreach (self::ENDINGS as $ending) {
            if (str_ends_with($token, $ending) && mb_strlen($token) - mb_strlen($ending) >= 2) {
                $forms[] = mb_substr($token, 0, -mb_strlen($ending));
            }
        }

        return $forms;
    }

    /** @param  list<string>  $words */
    public static function in(string $token, array $words): bool
    {
        return array_intersect(self::forms($token), $words) !== [];
    }

    /** @param  list<string>  $words */
    public static function has(string $text, array $words): bool
    {
        foreach (self::tokens($text) as $token) {
            if (self::in($token, $words)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Bengali spelling variants that people type interchangeably, folded to one form for MATCHING vocabulary only
     * (ী to ি, ূ to ু). Never applied to a message that is shown or stored: "কি" and "কী" differ in meaning, so the
     * customer's own words stay as typed. Both signs are three bytes in UTF-8, so a match found in the folded text sits
     * at the same byte offset in the original.
     */
    public static function foldBengali(string $text): string
    {
        return strtr($text, ['ী' => 'ি', 'ূ' => 'ু']);
    }

    /** Removes a whole word or phrase, leaving everything else. */
    public static function without(string $text, string $phrase): string
    {
        return preg_replace(self::pattern($phrase), ' ', $text) ?? $text;
    }

    public static function contains(string $text, string $phrase): bool
    {
        return $phrase !== '' && preg_match(self::pattern($phrase), $text) === 1;
    }

    private static function pattern(string $phrase): string
    {
        return '/(?<![\p{L}\p{M}\p{N}\-\'])'.preg_quote($phrase, '/').'(?![\p{L}\p{M}\p{N}\-\'])/u';
    }
}
