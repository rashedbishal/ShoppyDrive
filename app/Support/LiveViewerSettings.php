<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;

/**
 * DISC-161: whether product pages show the live "N people watching" badge
 * (Admin › Settings). On unless the admin has switched it off.
 */
class LiveViewerSettings
{
    public const ENABLED_KEY = 'live_viewers_enabled';

    public static function enabled(): bool
    {
        $stored = Setting::where('key', self::ENABLED_KEY)->first()?->value;

        return $stored === null ? true : (bool) $stored;
    }
}
