<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;

/**
 * The Groq API key (used to run Llama 3.1 8B), the model it runs, and the
 * assistant's on/off switch all live in Setting (like every other
 * third-party credential in this app), never in .env — see
 * Admin\AiAssistantSettingsController.
 */
class AiAssistantConfig
{
    public const API_KEY_KEY = 'ai_assistant_api_key';

    public const ENABLED_KEY = 'ai_assistant_enabled';

    public const MODEL_KEY = 'ai_assistant_model';

    public const DEFAULT_MODEL = 'llama-3.1-8b-instant';

    public const PROVIDER_KEY = 'ai_assistant_provider';

    public const PROVIDER_GROQ = 'groq';

    /** The rule-based engine in App\Services\InternalAi: no external AI calls, no API key. */
    public const PROVIDER_INTERNAL = 'internal';

    /** @var array<string, string> provider => label */
    public const PROVIDERS = [
        self::PROVIDER_GROQ => 'Groq AI',
        self::PROVIDER_INTERNAL => 'Internal AI',
    ];

    /**
     * The only models Admin's dropdown offers, regardless of what Groq's
     * account-level model list (AiAssistantService::availableModels())
     * returns. Groq's catalog also includes audio, TTS and safety models —
     * tool calling doesn't apply to those, and search_products/
     * check_product_availability/lookup_order all depend on it, so picking
     * one would silently break the assistant rather than fail loudly.
     *
     * @var array<string, string> model id => display label
     */
    public const CANDIDATE_MODELS = [
        'llama-3.1-8b-instant' => 'Llama 3.1 8B Instant — fastest, most generous free tier',
        'llama-3.3-70b-versatile' => 'Llama 3.3 70B Versatile — stronger reasoning, smaller free-tier quota',
        'openai/gpt-oss-20b' => 'GPT-OSS 20B',
        'openai/gpt-oss-120b' => 'GPT-OSS 120B — stronger reasoning, smaller free-tier quota',
        'qwen/qwen3.8-27b' => 'Qwen3 27B',
    ];

    public const ACTIONS_KEY = 'internal_ai_actions';

    /**
     * The customer-changing actions an admin may switch on for the Internal AI
     * (checkboxes in Admin ▸ AI Assistant). Everything else the engine can do
     * (cart_*, return_request, claim_bonus) stays off and is not offered.
     *
     * @var array<string, array{label: string, help: string}>
     */
    public const INTERNAL_ACTIONS = [
        'place_order' => ['label' => 'Place orders', 'help' => 'Guests and signed-in customers can order through the chat, using the normal checkout rules, after confirming a summary.'],
        'address' => ['label' => 'Manage saved addresses', 'help' => 'Signed-in customers can add, change or set a default address.'],
        'phone_update' => ['label' => 'Change phone number', 'help' => 'Signed-in customers can change their account phone number after confirming.'],
        'wishlist' => ['label' => 'Wishlist', 'help' => 'Signed-in customers can add or remove wishlist items.'],
        'coupon' => ['label' => 'Apply coupons to the cart', 'help' => 'Customers can apply or remove a coupon on their cart.'],
        'cancel_order' => ['label' => 'Cancel orders', 'help' => 'Signed-in customers can cancel their own order while it is still allowed, after confirming.'],
    ];

    /**
     * Actions the Internal AI may carry out right now. A saved choice (even an
     * empty one) wins; with nothing saved the config default applies, which
     * is empty, i.e. read-only. Fails closed.
     *
     * @return list<string>
     */
    public static function internalActions(): array
    {
        $stored = Setting::where('key', self::ACTIONS_KEY)->first()?->value;

        if (! is_array($stored)) {
            return array_values((array) config('internal_ai.actions', []));
        }

        return array_values(array_filter(
            $stored,
            fn ($action): bool => is_string($action) && array_key_exists($action, self::INTERNAL_ACTIONS),
        ));
    }

    public static function apiKey(): string
    {
        return (string) (Setting::where('key', self::API_KEY_KEY)->first()?->value ?? '');
    }

    public static function isEnabled(): bool
    {
        return (bool) (Setting::where('key', self::ENABLED_KEY)->first()?->value ?? false);
    }

    /**
     * Falls back to DEFAULT_MODEL if unset or if the stored value somehow
     * isn't one of CANDIDATE_MODELS (sanitize() on the write side is what's
     * meant to guarantee that, but a read path should never trust it blindly).
     */
    public static function model(): string
    {
        $model = (string) (Setting::where('key', self::MODEL_KEY)->first()?->value ?? '');

        return array_key_exists($model, self::CANDIDATE_MODELS) ? $model : self::DEFAULT_MODEL;
    }

    /**
     * The one place that decides which engine answers. A shop that never
     * chose one keeps Groq, as before this setting existed.
     */
    public static function provider(): string
    {
        $provider = Setting::where('key', self::PROVIDER_KEY)->first()?->value;

        return is_string($provider) && array_key_exists($provider, self::PROVIDERS) ? $provider : self::PROVIDER_GROQ;
    }

    /**
     * Whether the assistant can actually be used right now: toggled on in
     * Admin and, for Groq only, a key configured. Fails closed.
     */
    public static function isAvailable(): bool
    {
        return self::isEnabled()
            && (self::provider() === self::PROVIDER_INTERNAL || self::apiKey() !== '');
    }
}
