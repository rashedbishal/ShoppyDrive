<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;

/**
 * The largest video, in whole megabytes, an admin may upload in each of the
 * three places that accept one, as set on Admin › Settings. Each has a fixed
 * ceiling the admin can't go past. The defaults are the limits that applied
 * before this setting existed (DISC-71), so nothing changes until the admin
 * saves a different number.
 *
 * Only videos are affected: product photos (5 MB), hero slide images
 * (15 MB) and non-video newsletter attachments (10 MB) keep their own fixed
 * limits, and product/hero videos still have to pass WebVideo's format and
 * resolution checks.
 */
class VideoUploadLimits
{
    public const PRODUCTS_KEY = 'video_max_mb_products';

    public const HERO_SLIDES_KEY = 'video_max_mb_hero_slides';

    public const NEWSLETTER_KEY = 'video_max_mb_newsletter';

    /**
     * @var array<string, array{label: string, hint: string, default: int, max: int}>
     */
    public const FIELDS = [
        self::PRODUCTS_KEY => [
            'label' => 'Product videos',
            'hint' => 'Videos in a product\'s image and video gallery. They must still be MP4 (H.264) and 720p or smaller.',
            'default' => 10,
            'max' => 100,
        ],
        self::HERO_SLIDES_KEY => [
            'label' => 'Homepage hero slide videos',
            'hint' => 'The video on a homepage hero slide. It is the first thing a phone loads, so smaller loads faster.',
            'default' => 2,
            'max' => 100,
        ],
        self::NEWSLETTER_KEY => [
            'label' => 'Newsletter video attachments',
            'hint' => 'A video attached to a custom newsletter email. Other attachments stay limited to 10 MB.',
            'default' => 10,
            'max' => 18,
        ],
    ];

    public static function products(): int
    {
        return self::megabytes(self::PRODUCTS_KEY);
    }

    public static function heroSlides(): int
    {
        return self::megabytes(self::HERO_SLIDES_KEY);
    }

    public static function newsletter(): int
    {
        return self::megabytes(self::NEWSLETTER_KEY);
    }

    public static function megabytes(string $key): int
    {
        return self::clamp($key, Setting::where('key', $key)->first()?->value);
    }

    /**
     * Every limit in effect, keyed by setting key, read in one query.
     *
     * @return array<string, int>
     */
    public static function all(): array
    {
        $stored = Setting::whereIn('key', array_keys(self::FIELDS))->get()->keyBy('key');

        $limits = [];

        foreach (array_keys(self::FIELDS) as $key) {
            $limits[$key] = self::clamp($key, $stored->get($key)?->value);
        }

        return $limits;
    }

    /**
     * Validation for a save from the settings page. A field another settings
     * page doesn't send is left alone; one that is sent must be a whole
     * number from 1 to that field's ceiling (no 0, decimals, signs or units).
     *
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        $rules = [];

        foreach (self::FIELDS as $key => $field) {
            $rules[$key] = ['sometimes', 'required', 'regex:/^[1-9][0-9]*$/', 'integer', 'min:1', 'max:'.$field['max']];
        }

        return $rules;
    }

    /**
     * One message for every way a value can be wrong, saying what is allowed.
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        $messages = [];

        foreach (self::FIELDS as $key => $field) {
            $messages[$key] = "Enter a whole number of megabytes from 1 to {$field['max']} for {$field['label']}.";
        }

        return $messages;
    }

    /**
     * The largest file this PHP installation accepts in one upload, in whole
     * megabytes (the smaller of upload_max_filesize and post_max_size), or
     * null when PHP sets no limit. A video above this never reaches the app,
     * whatever is set here, so the settings page warns about it.
     */
    public static function serverUploadMaxMegabytes(): ?int
    {
        $limits = array_filter(
            [self::iniBytes('upload_max_filesize'), self::iniBytes('post_max_size')],
            fn (int $bytes): bool => $bytes > 0,
        );

        return $limits === [] ? null : intdiv(min($limits), 1024 * 1024);
    }

    /**
     * Always between 1 and the field's ceiling; a missing or unreadable
     * stored value means the field's default.
     */
    private static function clamp(string $key, mixed $stored): int
    {
        $field = self::FIELDS[$key];

        if (! is_int($stored) && ! (is_string($stored) && ctype_digit($stored))) {
            return $field['default'];
        }

        $value = (int) $stored;

        if ($value < 1) {
            return $field['default'];
        }

        return min($field['max'], $value);
    }

    private static function iniBytes(string $directive): int
    {
        $value = ini_get($directive);

        if ($value === false || trim($value) === '') {
            return 0;
        }

        return ini_parse_quantity($value);
    }
}
