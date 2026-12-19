<?php

declare(strict_types=1);

namespace App\Services\InternalAi;

use App\Models\Setting;
use App\Support\LayoutCache;

/**
 * The shop's public business information, read from the CMS at the moment a
 * customer asks: contact details (Admin ▸ Settings / Contact Page), the About
 * page, and the day figures written on the return policy page.
 *
 * Only values an admin actually saved are used. The storefront shows built-in
 * placeholder text (a sample phone number, sample team and statistics on the
 * About page) until something is saved; none of that is ever repeated here.
 * Which contact fields may be shared is decided by `internal_ai.public_business_fields`;
 * the trade licence number is not on that list unless the owner adds it.
 */
final class InternalAiBusinessInfo
{
    /** Contact field => the CMS setting that holds it. */
    public const CONTACT_FIELDS = [
        'phone' => 'contact_phone',
        'email' => 'contact_email',
        'address' => 'contact_address',
        'hours' => 'contact_page_support_hours',
        'legal_name' => 'legal_business_name',
        'licence' => 'trade_licence_number',
    ];

    /** The About page settings that carry real text (not the page's built-in sample content). */
    private const ABOUT_KEYS = [
        'about_hero_title', 'about_hero_title_highlight', 'about_hero_description',
        'about_mission_title', 'about_mission_body', 'about_values', 'about_stats',
    ];

    /**
     * @return array<string, string|null> field => value; null when it is not saved, is a placeholder, or is not public
     */
    public function contact(): array
    {
        $settings = LayoutCache::settings();
        $public = (array) config('internal_ai.public_business_fields', ['contact_phone', 'contact_email', 'contact_address', 'contact_page_support_hours', 'legal_business_name']);
        $values = [];

        foreach (self::CONTACT_FIELDS as $field => $key) {
            $value = InternalAiProductFacts::safe($settings[$key] ?? '', 200);
            $placeholder = $field === 'phone' && preg_match('/x{2,}/i', $value) === 1;
            $values[$field] = in_array($key, $public, true) && $value !== '' && ! $placeholder ? $value : null;
        }

        return $values;
    }

    /** Whether a field exists in the CMS but is deliberately not shared. */
    public function isWithheld(string $field): bool
    {
        $key = self::CONTACT_FIELDS[$field] ?? null;

        return $key !== null && ! in_array($key, (array) config('internal_ai.public_business_fields', []), true);
    }

    /**
     * @return array{intro: string, mission: string, values: list<string>, stats: list<string>}|null null when the admin has saved no About text
     */
    public function about(): ?array
    {
        $settings = Setting::whereIn('key', self::ABOUT_KEYS)->pluck('value', 'key');
        $text = fn (string $key, int $limit): string => InternalAiProductFacts::safe($settings[$key] ?? '', $limit);
        $title = trim($text('about_hero_title', 80).' '.$text('about_hero_title_highlight', 80));
        $intro = trim($title !== '' ? rtrim($title, '.').'. '.$text('about_hero_description', 300) : $text('about_hero_description', 300));
        $mission = trim($text('about_mission_title', 120).' '.$text('about_mission_body', 400));
        $values = collect((array) ($settings['about_values'] ?? []))
            ->filter(fn (mixed $row): bool => is_array($row))
            ->map(fn (array $row): string => trim(InternalAiProductFacts::safe($row['title'] ?? '', 60).': '.InternalAiProductFacts::safe($row['description'] ?? '', 120), ': '))
            ->filter()->take(4)->values()->all();
        $stats = collect((array) ($settings['about_stats'] ?? []))
            ->filter(fn (mixed $row): bool => is_array($row))
            ->map(fn (array $row): string => trim(InternalAiProductFacts::safe($row['value'] ?? '', 30).' '.InternalAiProductFacts::safe($row['label'] ?? '', 50)))
            ->filter()->take(4)->values()->all();

        if ($intro === '' && $mission === '' && $values === []) {
            return null;
        }

        return ['intro' => $intro, 'mission' => $mission, 'values' => $values, 'stats' => $stats];
    }

    /**
     * The numbers of days a return policy page states ("7 days", "৩০ দিন", "14-day").
     *
     * @return list<int>
     */
    public function returnPolicyDays(string $content): array
    {
        $content = strtr(strip_tags($content), ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9']);
        preg_match_all('/(\d{1,3})\s*(?:-|\s)?\s*(?:calendar |working |business )?(?:days?|দিন|din)\b/iu', $content, $found);

        return array_values(array_unique(array_map('intval', $found[1])));
    }

    /**
     * How the published return policy page compares with the rule the system
     * enforces when a return request is submitted.
     *
     * Any day figure other than the enforced one is a conflict: the page then promises a window
     * the system does not apply, so the customer is sent to confirm rather than guessed for.
     *
     * @return array{status: 'unstated'|'matches'|'conflict', days: list<int>}
     */
    public function compareReturnWindow(string $pageContent, int $enforcedDays): array
    {
        $days = $this->returnPolicyDays($pageContent);

        return ['days' => $days, 'status' => $days === [] ? 'unstated' : ($days === [$enforcedDays] ? 'matches' : 'conflict')];
    }
}
