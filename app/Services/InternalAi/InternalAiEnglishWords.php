<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

/**
 * Whether a word is an ordinary English word (3 to 10 letters), from a bundled list
 * (`resources/data/english-words.txt`, one word per line, derived from the SCOWL American word list;
 * kept outside the engine's own folder because it is general English, not shop vocabulary).
 *
 * It is a safeguard, not a vocabulary: a real word such as "start" or "prize" is never "corrected"
 * into a shop word ("smart", "price"), because a customer who typed a real word meant it, or at least
 * the meaning is ambiguous. The list is read once per process and searched as one string.
 */
final class InternalAiEnglishWords
{
    private static ?string $list = null;

    public static function has(string $word): bool
    {
        if (preg_match('/^[a-z]{3,10}$/', $word) !== 1) {
            return false;
        }

        self::$list ??= (string) @file_get_contents(resource_path('data/english-words.txt'));

        return str_contains(self::$list, "\n".$word."\n");
    }
}
