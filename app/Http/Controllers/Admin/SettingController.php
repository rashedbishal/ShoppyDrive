<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\CouponType;
use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\ImageOptimizer;
use App\Services\LoyaltyPointsService;
use App\Services\PathaoCourierService;
use App\Services\ReferralService;
use App\Services\SteadfastCourierService;
use App\Support\ImageVariants;
use App\Support\LiveViewerSettings;
use App\Support\LoadingScreenSettings;
use App\Support\ReviewImageSettings;
use App\Support\VideoUploadLimits;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class SettingController extends Controller
{
    /** DISC-35: the most a percentage referral first-order discount may be. */
    private const MAX_REFERRAL_DISCOUNT_PERCENT = 100;

    /**
     * `update()` is one endpoint shared by six sidebar sections (each page
     * posts only its own fields), so — unlike every other admin.can-gated
     * route — permission has to be checked per field group here instead of
     * at the route. Anything not listed falls back to the `settings` group.
     *
     * @var array<string, list<string>>
     */
    private const FIELD_GROUPS = [
        'social_config' => [
            'google_client_id', 'google_client_secret', 'google_redirect_uri',
            'facebook_client_id', 'facebook_client_secret', 'facebook_redirect_uri',
        ],
        'courier_config' => [
            'pathao_environment', 'pathao_client_id', 'pathao_client_secret',
            'pathao_username', 'pathao_password', 'pathao_store_id',
            'steadfast_api_key', 'steadfast_secret_key', 'steadfast_webhook_secret', 'steadfast_webhook_url',
            'shipping_rate_inside_dhaka', 'shipping_rate_outside_dhaka',
        ],
        'about_page' => [
            'about_hero_eyebrow', 'about_hero_title', 'about_hero_title_highlight', 'about_hero_description',
            'about_stats', 'about_mission_eyebrow', 'about_mission_title', 'about_mission_body',
            'about_mission_features', 'about_values', 'about_team', 'about_cta_title', 'about_cta_description',
            // DISC-87: the page's search-engine title and description.
            'about_meta_title', 'about_meta_description',
        ],
        'contact_page' => [
            'contact_page_hero_eyebrow', 'contact_page_hero_title', 'contact_page_hero_title_highlight',
            'contact_page_hero_description', 'contact_page_support_hours',
            'contact_phone', 'contact_email', 'contact_address',
            // BIZ-034: seller identity shown in the storefront footer.
            'legal_business_name', 'trade_licence_number',
            // DISC-87: the page's search-engine title and description.
            'contact_page_meta_title', 'contact_page_meta_description',
        ],
        // DISC-87: the homepage's search-engine title and description, edited
        // on Admin › Homepage, so they follow that section's permission.
        'homepage' => [
            'home_meta_title', 'home_meta_description',
            // DISC-90: the homepage's visible H1 and intro line.
            'home_h1', 'home_intro',
        ],
        'referral_program' => [
            'referral_enabled', 'referral_discount_type', 'referral_discount_value',
            'referral_min_order_amount', 'referral_reward_points', 'referral_reward_delay_days',
            'referral_unlock_order_count', 'referral_reward_cap_amount', 'referral_reward_cap_period',
            'loyalty_earn_rate_bdt_per_point', 'loyalty_earn_delay_days',
            'registration_bonus_points', 'review_bonus_points',
            'daily_login_base_points', 'daily_login_cap_days',
            'points_redeem_value_bdt', 'points_redeem_max_percent',
        ],
    ];

    /**
     * SEC-002: the fields admin/settings/edit.tsx (the general page) itself
     * reads — none of this is secret, but every settings page sending
     * `Setting::all()` meant an admin granted only one page (e.g.
     * about_page) received every courier/OAuth secret in the same
     * response, regardless of the permission check above. Each page
     * method below now passes its own list to settingsProp() instead.
     *
     * @var list<string>
     */
    private const GENERAL_FIELDS = [
        'site_name', 'logo', 'loading_logo', 'favicon', 'loading_spin_seconds', 'loading_ring_size', 'loading_logo_size',
        'loading_ring_thickness', 'currency_symbol', 'guest_checkout_enabled',
        'review_images_enabled', 'review_images_max',
        'live_viewers_enabled',
        'order_notification_email', 'order_cancellation_email', 'stock_alert_email',
        'whatsapp_number', 'messenger_link', 'bkash_number', 'nagad_number', 'social_links',
    ];

    public function __construct(
        private readonly PathaoCourierService $pathao,
        private readonly SteadfastCourierService $steadfast,
    ) {}

    public function edit(): Response
    {
        $videoLimits = VideoUploadLimits::all();

        return Inertia::render('admin/settings/edit', [
            'settings' => $this->settingsProp(self::GENERAL_FIELDS),
            // The video size limits in effect (a field never saved shows its
            // default), with each field's ceiling, and the largest upload
            // this server's PHP accepts so the page can warn above it.
            'videoUploadLimits' => collect(VideoUploadLimits::FIELDS)
                ->map(fn (array $field, string $key): array => [
                    'key' => $key,
                    'label' => $field['label'],
                    'hint' => $field['hint'],
                    'value' => $videoLimits[$key],
                    'default' => $field['default'],
                    'max' => $field['max'],
                ])
                ->values()
                ->all(),
            'serverUploadMaxMb' => VideoUploadLimits::serverUploadMaxMegabytes(),
        ]);
    }

    public function socialConfig(): Response
    {
        return Inertia::render('admin/settings/social', [
            'settings' => $this->settingsProp(self::FIELD_GROUPS['social_config']),
        ]);
    }

    public function courierConfig(): Response
    {
        return Inertia::render('admin/settings/courier', [
            'settings' => $this->settingsProp(self::FIELD_GROUPS['courier_config']),
        ]);
    }

    public function aboutPageConfig(): Response
    {
        return Inertia::render('admin/settings/about-page', [
            'settings' => $this->settingsProp(self::FIELD_GROUPS['about_page']),
        ]);
    }

    public function contactPageConfig(): Response
    {
        return Inertia::render('admin/settings/contact-page', [
            'settings' => $this->settingsProp(self::FIELD_GROUPS['contact_page']),
        ]);
    }

    public function referralConfig(): Response
    {
        // DISC-36: a setting never saved (or saved as null) shows the default
        // the app actually uses for it, not 0, so saving the page can't
        // silently overwrite those defaults with zeros.
        $saved = $this->settingsProp(self::FIELD_GROUPS['referral_program'])
            ->reject(fn ($value) => $value === null)
            ->all();

        return Inertia::render('admin/settings/referral', [
            'settings' => array_merge(
                ReferralService::SETTING_DEFAULTS,
                LoyaltyPointsService::SETTING_DEFAULTS,
                $saved,
            ),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorizeFieldGroups($request);

        $request->validate([
            'site_name' => ['nullable', 'string', 'max:60'],
            'contact_email' => ['nullable', 'email', 'max:150'],
            // Shop-side recipients of the new-order and order-cancelled alerts
            // (see OrderNotificationRecipients); empty means the main admin.
            'order_notification_email' => ['nullable', 'email', 'max:150'],
            'order_cancellation_email' => ['nullable', 'email', 'max:150'],
            // Low-stock alerts from any cause (orders or manual changes);
            // empty means the main admin.
            'stock_alert_email' => ['nullable', 'email', 'max:150'],
            'contact_phone' => ['nullable', 'string', 'max:30'],
            'contact_address' => ['nullable', 'string', 'max:300'],
            'legal_business_name' => ['nullable', 'string', 'max:150'],
            'trade_licence_number' => ['nullable', 'string', 'max:60'],
            'currency_symbol' => ['nullable', 'string', 'max:5'],
            'guest_checkout_enabled' => ['nullable', 'boolean'],
            // Customer review photos: on/off and how many per review (1 to 5).
            'review_images_enabled' => ['nullable', 'boolean'],
            'live_viewers_enabled' => ['nullable', 'boolean'],
            'review_images_max' => ['nullable', 'integer', 'min:1', 'max:'.ReviewImageSettings::MAX_PER_REVIEW_LIMIT],
            // Largest video, in whole MB, for products, hero slides and newsletter attachments.
            ...VideoUploadLimits::rules(),
            'logo' => $request->hasFile('logo') ? ['image', 'max:2048'] : ['nullable'],
            'loading_logo' => $request->hasFile('loading_logo')
                ? ['image', 'max:2048', 'dimensions:max_width='.LoadingScreenSettings::LOGO_UPLOAD_MAX_SIDE.',max_height='.LoadingScreenSettings::LOGO_UPLOAD_MAX_SIDE]
                : ['nullable'],
            ...LoadingScreenSettings::rules(
                $request,
                Setting::whereIn('key', array_keys(LoadingScreenSettings::FIELDS))->pluck('value', 'key')->all(),
            ),
            'favicon' => $request->hasFile('favicon') ? ['file', 'mimes:png,ico,webp,jpg,jpeg', 'max:512'] : ['nullable'],
            'social_links' => ['nullable', 'array'],
            'social_links.facebook' => ['nullable', 'string', 'max:300'],
            'social_links.instagram' => ['nullable', 'string', 'max:300'],
            'social_links.twitter' => ['nullable', 'string', 'max:300'],
            'social_links.youtube' => ['nullable', 'string', 'max:300'],
            'social_links.tiktok' => ['nullable', 'string', 'max:300'],
            'whatsapp_number' => ['nullable', 'string', 'max:20'],
            'messenger_link' => ['nullable', 'string', 'max:300'],
            'bkash_number' => ['nullable', 'string', 'max:15'],
            'nagad_number' => ['nullable', 'string', 'max:15'],
            'google_client_id' => ['nullable', 'string', 'max:255'],
            'google_client_secret' => ['nullable', 'string', 'max:255'],
            'google_redirect_uri' => ['nullable', 'string', 'max:300'],
            'facebook_client_id' => ['nullable', 'string', 'max:255'],
            'facebook_client_secret' => ['nullable', 'string', 'max:255'],
            'facebook_redirect_uri' => ['nullable', 'string', 'max:300'],
            'pathao_environment' => ['nullable', 'in:sandbox,production'],
            'pathao_client_id' => ['nullable', 'string', 'max:100'],
            'pathao_client_secret' => ['nullable', 'string', 'max:255'],
            'pathao_username' => ['nullable', 'email', 'max:150'],
            'pathao_password' => ['nullable', 'string', 'max:255'],
            'pathao_store_id' => ['nullable', 'string', 'max:50'],
            'steadfast_api_key' => ['nullable', 'string', 'max:255'],
            'steadfast_secret_key' => ['nullable', 'string', 'max:255'],
            'steadfast_webhook_secret' => ['nullable', 'string', 'max:255'],
            'steadfast_webhook_url' => ['nullable', 'string', 'max:300'],
            'shipping_rate_inside_dhaka' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'shipping_rate_outside_dhaka' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'about_hero_eyebrow' => ['nullable', 'string', 'max:60'],
            'about_hero_title' => ['nullable', 'string', 'max:100'],
            'about_hero_title_highlight' => ['nullable', 'string', 'max:60'],
            'about_hero_description' => ['nullable', 'string', 'max:200'],
            'about_stats' => ['nullable', 'array', 'max:8'],
            'about_stats.*.value' => ['nullable', 'string', 'max:20'],
            'about_stats.*.label' => ['nullable', 'string', 'max:100'],
            'about_mission_eyebrow' => ['nullable', 'string', 'max:60'],
            'about_mission_title' => ['nullable', 'string', 'max:100'],
            // The 400 limit counts the text a visitor reads, not the HTML
            // markup around it; the 20,000 is a guard on the markup itself.
            'about_mission_body' => ['nullable', 'string', 'max:20000', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && mb_strlen(html_entity_decode(strip_tags($value))) > 400) {
                    $fail('The mission text may not be longer than 400 characters.');
                }
            }],
            'about_mission_features' => ['nullable', 'array', 'max:8'],
            'about_mission_features.*.icon' => ['nullable', 'string', 'max:100'],
            'about_mission_features.*.label' => ['nullable', 'string', 'max:60'],
            'about_values' => ['nullable', 'array', 'max:12'],
            'about_values.*.icon' => ['nullable', 'string', 'max:100'],
            'about_values.*.title' => ['nullable', 'string', 'max:60'],
            'about_values.*.description' => ['nullable', 'string', 'max:250'],
            'about_team' => ['nullable', 'array', 'max:24'],
            'about_team.*.name' => ['nullable', 'string', 'max:60'],
            'about_team.*.role' => ['nullable', 'string', 'max:60'],
            'about_team.*.initials' => ['nullable', 'string', 'max:4'],
            'about_cta_title' => ['nullable', 'string', 'max:100'],
            'about_cta_description' => ['nullable', 'string', 'max:250'],
            'contact_page_hero_eyebrow' => ['nullable', 'string', 'max:60'],
            'contact_page_hero_title' => ['nullable', 'string', 'max:100'],
            'contact_page_hero_title_highlight' => ['nullable', 'string', 'max:60'],
            'contact_page_hero_description' => ['nullable', 'string', 'max:400'],
            'contact_page_support_hours' => ['nullable', 'string', 'max:60'],
            // DISC-87: same limits as every other meta title/description.
            'about_meta_title' => ['nullable', 'string', 'max:70'],
            'about_meta_description' => ['nullable', 'string', 'max:160'],
            'contact_page_meta_title' => ['nullable', 'string', 'max:70'],
            'contact_page_meta_description' => ['nullable', 'string', 'max:160'],
            'home_meta_title' => ['nullable', 'string', 'max:70'],
            'home_meta_description' => ['nullable', 'string', 'max:160'],
            // DISC-90: one heading line and one or two sentences.
            'home_h1' => ['nullable', 'string', 'max:80'],
            'home_intro' => ['nullable', 'string', 'max:300'],
            'referral_enabled' => ['nullable', 'boolean'],
            'referral_discount_type' => ['nullable', 'in:percent,fixed'],
            'referral_discount_value' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'referral_min_order_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'referral_reward_points' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'referral_reward_delay_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'referral_unlock_order_count' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'referral_reward_cap_amount' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'referral_reward_cap_period' => ['nullable', 'in:week,month'],
            'loyalty_earn_rate_bdt_per_point' => ['nullable', 'numeric', 'min:0.01', 'max:10000'],
            'loyalty_earn_delay_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'registration_bonus_points' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'review_bonus_points' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'daily_login_base_points' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'daily_login_cap_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'points_redeem_value_bdt' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'points_redeem_max_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ], [
            'loading_logo.dimensions' => 'The loading logo can be at most '.LoadingScreenSettings::LOGO_UPLOAD_MAX_SIDE.' × '.LoadingScreenSettings::LOGO_UPLOAD_MAX_SIDE.' pixels. Please resize it and upload again.',
            ...VideoUploadLimits::messages(),
        ], LoadingScreenSettings::attributes());

        $this->ensureReferralPercentDiscountWithinCap($request);

        // Handle logo upload separately
        if ($request->hasFile('logo')) {
            $existing = Setting::where('key', 'logo')->first();
            if ($existing?->value && str_starts_with((string) $existing->value, '/storage/')) {
                Storage::disk('public')->delete(substr((string) $existing->value, strlen('/storage/')));
                ImageVariants::delete(substr((string) $existing->value, strlen('/storage/')));
            }

            // Deliberately not through ImageOptimizer: this logo heads every
            // email, and Outlook on desktop can't show WebP. IMG-F6: the
            // storefront header gets small WebP copies beside it instead.
            $path = $request->file('logo')->store('logos', 'public');
            app(ImageOptimizer::class)->storeVariants($path);
            Setting::updateOrCreate(['key' => 'logo'], ['value' => '/storage/'.$path, 'group' => 'general']);
        }

        $this->saveLoadingLogo($request);
        $this->saveFavicon($request);

        foreach (array_keys(LoadingScreenSettings::FIELDS) as $key) {
            if ($request->filled($key)) {
                Setting::updateOrCreate(
                    ['key' => $key],
                    ['value' => LoadingScreenSettings::normalize($key, $request->input($key)), 'group' => 'general'],
                );
            }
        }

        // Handled separately (not via the generic loop below): this request
        // is sent as multipart/form-data (because of the logo upload above),
        // which stringifies booleans — $request->input() would store the
        // literal string "1"/"0" instead of a real boolean.
        if ($request->has('guest_checkout_enabled')) {
            Setting::updateOrCreate(
                ['key' => 'guest_checkout_enabled'],
                ['value' => $request->boolean('guest_checkout_enabled'), 'group' => 'general'],
            );
        }

        // Same reason as guest_checkout_enabled above: a real boolean, and a
        // real integer, not the strings a multipart request carries.
        if ($request->has('review_images_enabled')) {
            Setting::updateOrCreate(
                ['key' => ReviewImageSettings::ENABLED_KEY],
                ['value' => $request->boolean('review_images_enabled'), 'group' => 'reviews'],
            );
        }

        // DISC-161: same reason, a real boolean.
        if ($request->has('live_viewers_enabled')) {
            Setting::updateOrCreate(
                ['key' => LiveViewerSettings::ENABLED_KEY],
                ['value' => $request->boolean('live_viewers_enabled'), 'group' => 'general'],
            );
        }

        if ($request->filled('review_images_max')) {
            Setting::updateOrCreate(
                ['key' => ReviewImageSettings::MAX_PER_REVIEW_KEY],
                ['value' => $request->integer('review_images_max'), 'group' => 'reviews'],
            );
        }

        // Stored as real integers (a multipart request carries strings);
        // already checked to be whole numbers within each field's ceiling.
        foreach (array_keys(VideoUploadLimits::FIELDS) as $key) {
            if ($request->has($key)) {
                Setting::updateOrCreate(
                    ['key' => $key],
                    ['value' => $request->integer($key), 'group' => 'uploads'],
                );
            }
        }

        $fields = [
            'site_name', 'contact_email', 'contact_phone', 'contact_address', 'currency_symbol',
            'legal_business_name', 'trade_licence_number',
            'order_notification_email', 'order_cancellation_email', 'stock_alert_email',
            'social_links',
            'whatsapp_number', 'messenger_link', 'bkash_number', 'nagad_number',
            'google_client_id', 'google_client_secret', 'google_redirect_uri',
            'facebook_client_id', 'facebook_client_secret', 'facebook_redirect_uri',
            'pathao_environment', 'pathao_client_id', 'pathao_client_secret',
            'pathao_username', 'pathao_password', 'pathao_store_id',
            'steadfast_api_key', 'steadfast_secret_key', 'steadfast_webhook_secret', 'steadfast_webhook_url',
            'shipping_rate_inside_dhaka', 'shipping_rate_outside_dhaka',
            'about_hero_eyebrow', 'about_hero_title', 'about_hero_title_highlight', 'about_hero_description',
            'about_stats', 'about_mission_eyebrow', 'about_mission_title', 'about_mission_body',
            'about_mission_features', 'about_values', 'about_team', 'about_cta_title', 'about_cta_description',
            'contact_page_hero_eyebrow', 'contact_page_hero_title', 'contact_page_hero_title_highlight',
            'contact_page_hero_description', 'contact_page_support_hours',
            'about_meta_title', 'about_meta_description',
            'contact_page_meta_title', 'contact_page_meta_description',
            'home_meta_title', 'home_meta_description',
            'home_h1', 'home_intro',
            'referral_enabled', 'referral_discount_type', 'referral_discount_value',
            'referral_min_order_amount', 'referral_reward_points', 'referral_reward_delay_days',
            'referral_unlock_order_count', 'referral_reward_cap_amount', 'referral_reward_cap_period',
            'loyalty_earn_rate_bdt_per_point', 'loyalty_earn_delay_days',
            'registration_bonus_points', 'review_bonus_points',
            'daily_login_base_points', 'daily_login_cap_days',
            'points_redeem_value_bdt', 'points_redeem_max_percent',
        ];

        foreach ($fields as $key) {
            if ($request->has($key)) {
                Setting::updateOrCreate(['key' => $key], ['value' => $request->input($key), 'group' => $this->getGroup($key)]);
            }
        }

        // The shipping rate cards save one field each, same as Profile/Security/Connections
        // (see Inertia::flash('toast', ...) there) — an animated toast reads better for a
        // single-field card than the static "Saved." badge the other courier cards use.
        if ($request->has('shipping_rate_inside_dhaka')) {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Inside Dhaka delivery charge updated.']);
        } elseif ($request->has('shipping_rate_outside_dhaka')) {
            Inertia::flash('toast', ['type' => 'success', 'message' => 'Outside Dhaka delivery charge updated.']);
        }

        return back()->with('success', 'Settings saved.');
    }

    /**
     * DISC-35: a percentage referral discount above 100 would make the
     * referred customer's first order free and advertise "150% off". The check
     * uses the type and value this save leaves in effect (each submitted one,
     * else the saved one), resolved the way ReferralService reads them, so
     * switching a large fixed amount to percent is caught too. Saves of other
     * settings pages, which send neither field, are not affected.
     *
     * @throws ValidationException
     */
    private function ensureReferralPercentDiscountWithinCap(Request $request): void
    {
        $typeSubmitted = $request->has('referral_discount_type');
        $valueSubmitted = $request->has('referral_discount_value');

        if (! $typeSubmitted && ! $valueSubmitted) {
            return;
        }

        $type = $typeSubmitted ? $request->input('referral_discount_type') : Setting::find('referral_discount_type')?->value;
        $value = $valueSubmitted ? $request->input('referral_discount_value') : Setting::find('referral_discount_value')?->value;

        if ((CouponType::tryFrom((string) $type) ?? CouponType::PERCENT) !== CouponType::PERCENT
            || ! is_numeric($value)
            || (float) $value <= self::MAX_REFERRAL_DISCOUNT_PERCENT) {
            return;
        }

        throw ValidationException::withMessages([
            $valueSubmitted ? 'referral_discount_value' : 'referral_discount_type' => 'A percentage discount can be at most '.self::MAX_REFERRAL_DISCOUNT_PERCENT.'%. Enter a value from 0 to '.self::MAX_REFERRAL_DISCOUNT_PERCENT.', or choose a fixed amount.',
        ]);
    }

    /**
     * The image the storefront's page-loading overlay spins
     * (PageLoadingOverlay.tsx). A new upload replaces the old file; an
     * explicitly emptied field removes it, so the overlay falls back to the
     * brand logo again. Any other submitted value (the current URL echoed
     * back by the form) leaves it untouched and is never stored.
     */
    private function saveLoadingLogo(Request $request): void
    {
        $isUpload = $request->hasFile('loading_logo');
        $isRemoval = ! $isUpload && $request->has('loading_logo') && $request->input('loading_logo') === null;

        if (! $isUpload && ! $isRemoval) {
            return;
        }

        $existing = Setting::where('key', 'loading_logo')->first();

        if ($existing?->value && str_starts_with((string) $existing->value, '/storage/')) {
            Storage::disk('public')->delete(substr((string) $existing->value, strlen('/storage/')));
            ImageVariants::delete(substr((string) $existing->value, strlen('/storage/')));
        }

        if ($isRemoval) {
            $existing?->delete();

            return;
        }

        // Resized and re-encoded (WebP where it comes out smaller) so the
        // overlay never has to download and decode an oversized original.
        $path = app(ImageOptimizer::class)->store($request->file('loading_logo'), 'logos', LoadingScreenSettings::LOGO_STORED_MAX_SIDE, alwaysWebp: true);
        Setting::updateOrCreate(['key' => 'loading_logo'], ['value' => '/storage/'.$path, 'group' => 'general']);
    }

    /**
     * The browser-tab / home-screen icon. A new upload replaces the old file;
     * an explicitly emptied field removes it, so the bundled /favicon.ico is
     * used again. Any other submitted value (the current URL echoed back by
     * the form) leaves it untouched and is never stored.
     */
    private function saveFavicon(Request $request): void
    {
        $isUpload = $request->hasFile('favicon');
        $isRemoval = ! $isUpload && $request->has('favicon') && $request->input('favicon') === null;

        if (! $isUpload && ! $isRemoval) {
            return;
        }

        $existing = Setting::where('key', 'favicon')->first();

        if ($existing?->value && str_starts_with((string) $existing->value, '/storage/')) {
            Storage::disk('public')->delete(substr((string) $existing->value, strlen('/storage/')));
            ImageVariants::delete(substr((string) $existing->value, strlen('/storage/')));
        }

        if ($isRemoval) {
            $existing?->delete();

            return;
        }

        $path = $request->file('favicon')->store('logos', 'public');
        Setting::updateOrCreate(['key' => 'favicon'], ['value' => '/storage/'.$path, 'group' => 'general']);
    }

    /**
     * Checks that the admin has `update` on every section whose fields are
     * actually present in this request — anything not listed in
     * FIELD_GROUPS belongs to the main `settings` section.
     */
    private function authorizeFieldGroups(Request $request): void
    {
        $admin = Auth::guard('admin')->user();
        $submitted = array_keys($request->all());
        $accountedFor = [];

        foreach (self::FIELD_GROUPS as $section => $fields) {
            $accountedFor = [...$accountedFor, ...$fields];

            if (array_intersect($fields, $submitted) !== [] && ! $admin->canAccess($section, 'update')) {
                abort(403, "You don't have permission to update {$section}.");
            }
        }

        if (array_diff($submitted, $accountedFor, ['_method']) !== [] && ! $admin->canAccess('settings', 'update')) {
            abort(403, "You don't have permission to update settings.");
        }
    }

    /**
     * List the merchant's Pathao stores so the admin can pick one instead of
     * typing a store_id by hand (per Pathao's "Get Merchant Store Info" API).
     * Requires Client ID/Secret and account email/password to already be saved.
     */
    public function pathaoStores(): JsonResponse
    {
        try {
            $stores = $this->pathao->getStores();
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['stores' => $stores]);
    }

    /**
     * Confirm the configured Steadfast Api Key/Secret Key work by fetching
     * the merchant's current balance.
     */
    public function steadfastBalance(): JsonResponse
    {
        try {
            $balance = $this->steadfast->getBalance();
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json($balance);
    }

    /** @return Collection<string, mixed> */
    /**
     * @param  list<string>  $keys  only these are sent to the browser — see
     *                              the SEC-002 note on GENERAL_FIELDS above.
     */
    private function settingsProp(array $keys): Collection
    {
        return Setting::whereIn('key', $keys)->get()->keyBy('key')->map(fn ($s) => $s->value);
    }

    private function getGroup(string $key): string
    {
        return match (true) {
            in_array($key, ['site_name', 'logo', 'loading_logo', 'loading_spin_seconds', 'loading_ring_size', 'loading_logo_size', 'loading_ring_thickness', 'currency_symbol', 'guest_checkout_enabled']) => 'general',
            in_array($key, ['order_notification_email', 'order_cancellation_email']) => 'notifications',
            in_array($key, ['contact_email', 'contact_phone', 'contact_address', 'legal_business_name', 'trade_licence_number']) => 'contact',
            in_array($key, ['social_links']) => 'social',
            in_array($key, ['whatsapp_number', 'messenger_link']) => 'chat_widgets',
            in_array($key, ['bkash_number', 'nagad_number']) => 'payments',
            in_array($key, ['google_client_id', 'google_client_secret', 'google_redirect_uri', 'facebook_client_id', 'facebook_client_secret', 'facebook_redirect_uri']) => 'social_login',
            in_array($key, ['pathao_environment', 'pathao_client_id', 'pathao_client_secret', 'pathao_username', 'pathao_password', 'pathao_store_id']) => 'courier',
            in_array($key, ['steadfast_api_key', 'steadfast_secret_key', 'steadfast_webhook_secret', 'steadfast_webhook_url']) => 'courier',
            in_array($key, ['shipping_rate_inside_dhaka', 'shipping_rate_outside_dhaka']) => 'shipping',
            str_starts_with($key, 'home_meta_'), in_array($key, ['home_h1', 'home_intro']) => 'homepage',
            str_starts_with($key, 'about_') => 'about_page',
            str_starts_with($key, 'contact_page_') => 'contact_page',
            str_starts_with($key, 'referral_') => 'referral',
            str_starts_with($key, 'loyalty_') => 'referral',
            in_array($key, ['registration_bonus_points', 'review_bonus_points', 'daily_login_base_points', 'daily_login_cap_days', 'points_redeem_value_bdt', 'points_redeem_max_percent']) => 'referral',
            default => 'integrations',
        };
    }
}
