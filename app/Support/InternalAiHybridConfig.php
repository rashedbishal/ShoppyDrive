<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;

/**
 * The Groq-fallback switches and limits, kept in one Setting row (like the rest of the assistant's configuration) over the
 * defaults in config/internal_ai_hybrid.php. Every value is clamped to its bounds on read, so a bad row can neither remove
 * the budget nor open the fallback wider than intended. Nothing here is a credential.
 */
class InternalAiHybridConfig
{
    public const KEY = 'internal_ai_hybrid';

    /** @return array<string, bool|int|float> */
    public static function all(): array
    {
        $defaults = (array) config('internal_ai_hybrid.defaults');
        $stored = Setting::where('key', self::KEY)->first()?->value;
        $stored = is_array($stored) ? $stored : [];
        $out = ['enabled' => (bool) ($stored['enabled'] ?? $defaults['enabled'])];

        foreach ((array) config('internal_ai_hybrid.bounds') as $key => [$min, $max]) {
            $value = $stored[$key] ?? $defaults[$key];
            $value = is_float($min) || is_float($max) ? (float) $value : (int) $value;
            $out[$key] = max($min, min($max, $value));
        }

        return $out;
    }

    public static function get(string $key): bool|int|float
    {
        return self::all()[$key];
    }

    /** The fallback runs only when switched on AND a Groq key exists (the key itself is read where it is used). */
    public static function enabled(): bool
    {
        return (bool) self::all()['enabled'];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public static function save(array $input): void
    {
        $clean = ['enabled' => (bool) ($input['enabled'] ?? false)];

        foreach ((array) config('internal_ai_hybrid.bounds') as $key => [$min, $max]) {
            if (isset($input[$key])) {
                $clean[$key] = max($min, min($max, is_float($min) || is_float($max) ? (float) $input[$key] : (int) $input[$key]));
            }
        }

        Setting::updateOrCreate(['key' => self::KEY], ['value' => $clean, 'group' => 'ai_assistant']);
    }
}
