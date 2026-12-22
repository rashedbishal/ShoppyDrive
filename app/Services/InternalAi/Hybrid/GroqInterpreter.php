<?php

declare(strict_types=1);

namespace App\Services\InternalAi\Hybrid;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Category;
use App\Models\Product;
use App\Services\InternalAi\InternalAiText;
use App\Services\InternalAi\InternalAiUnknownLog;
use App\Support\AiAssistantConfig;
use App\Support\InternalAiHybridConfig;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Groq as an UNDERSTANDING-ONLY service: one small request with the anonymised message and the shop's category names,
 * one small JSON answer. It has no tools, writes no reply, sees no customer data and never acts. Everything it says is
 * checked against the real catalogue before anything uses it. Never throws: a budget stop, a timeout, an API error or
 * a malformed answer all come back as null, and the Internal AI carries on locally.
 */
final class GroqInterpreter
{
    /** What the single call may mean; each maps to wording the local engine already answers. */
    public const FIXED_INTENTS = ['delivery' => 'delivery charge', 'returns' => 'return policy', 'payment' => 'payment methods', 'store_info' => 'contact us'];

    public const INTENTS = ['product_search', 'product_detail', 'delivery', 'returns', 'payment', 'store_info', 'other'];

    private const SYSTEM = 'You help an online shop in Bangladesh understand one customer message (English, Bengali or Banglish). Reply ONLY with JSON: '
        .'{"i":intent,"c":category,"a":attribute,"k":[keywords],"l":"en|bn|bl","n":"short English meaning","f":0-1,"q":true if unclear}. '
        .'intent is one of: product_search, product_detail, delivery, returns, payment, store_info, other. '
        .'c must be one of the listed categories or null. a is one product attribute in English (e.g. "water resistant") or null. Never invent products.';

    public function __construct(private readonly HybridStats $stats, private readonly InternalAiUnknownLog $log) {}

    /** The text that may leave the server: anonymised, trimmed, or null when it must not be sent at all. */
    public function sanitise(string $message): ?string
    {
        $clean = $this->log->sanitise(preg_replace('/\s+/u', ' ', $message) ?? $message);

        if ($clean === null || str_contains($clean, '[') || preg_match('/\d{4,}/', $clean) === 1) {
            // A removed email, number, name or address means private details were in it: not worth sending.
            return null;
        }

        return mb_substr($clean, 0, 160);
    }

    /** @return list<string> */
    public function significantTokens(string $message): array
    {
        $out = [];

        foreach (InternalAiText::tokens(mb_strtolower(InternalAiText::foldBengali($message))) as $token) {
            $token = InternalAiText::forms($token)[count(InternalAiText::forms($token)) - 1];

            if (mb_strlen($token) >= 2) {
                $out[$token] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * @return array{intent: string, category: ?string, attribute: ?string, keywords: list<string>, language: string, meaning: string, confidence: float, clarify: bool, tokens_in: int, tokens_out: int, cached: bool}|null
     */
    public function interpret(string $message, string $visitorKey): ?array
    {
        $cfg = InternalAiHybridConfig::all();
        $text = $this->sanitise($message);
        $apiKey = AiAssistantConfig::apiKey();

        if (! $cfg['enabled'] || $text === null || $apiKey === '' || mb_strlen($text) < 6) {
            return null;
        }

        // The same unresolved message (in any word order or case) is not asked again inside the window.
        $tokens = $this->significantTokens($text);
        sort($tokens);
        $cacheKey = 'internal-ai:hybrid:seen:'.sha1(implode(' ', $tokens));
        $window = now()->addMinutes((int) $cfg['duplicate_window_minutes']);

        if (Cache::has($cacheKey)) {
            $this->stats->add('cache_hits');
            $cached = Cache::get($cacheKey);

            return is_array($cached) ? [...$cached, 'cached' => true, 'tokens_in' => 0, 'tokens_out' => 0] : null;
        }

        $today = $this->stats->today();

        if ($today['fallback_calls'] >= $cfg['daily_requests'] || $cfg['daily_tokens'] <= $today['tokens_in'] + $today['tokens_out']) {
            $this->stats->add('budget_blocked');

            return null;
        }

        if ((int) $cfg['cooldown_seconds'] > 0 && ! Cache::add('internal-ai:hybrid:cooldown:'.sha1($visitorKey), 1, (int) $cfg['cooldown_seconds'])) {
            return null;
        }

        $categories = $this->categoryNames((int) $cfg['max_input_tokens']);
        $user = 'Categories: '.implode(', ', $categories)."\nMessage: ".$text;

        // Refuse (rather than send) anything beyond the configured input size; ~3 characters per token is the safe side.
        if ((int) ceil((mb_strlen(self::SYSTEM) + mb_strlen($user)) / 3) > (int) $cfg['max_input_tokens'] * 2) {
            return null;
        }

        $this->stats->add('fallback_calls');
        $payload = [
            'model' => AiAssistantConfig::model(),
            'messages' => [['role' => 'system', 'content' => self::SYSTEM], ['role' => 'user', 'content' => $user]],
            'temperature' => 0,
            'max_tokens' => (int) $cfg['max_output_tokens'],
            'response_format' => ['type' => 'json_object'],
        ];
        $attempts = 1 + (int) $cfg['retries'];

        for ($try = 0; $try < $attempts; $try++) {
            try {
                $response = Http::withToken($apiKey)->acceptJson()->timeout((int) $cfg['timeout_seconds'])->post((string) config('internal_ai_hybrid.endpoint'), $payload);
            } catch (\Throwable) {
                continue;
            }

            $in = (int) $response->json('usage.prompt_tokens', 0);
            $out = (int) $response->json('usage.completion_tokens', 0);
            $this->stats->add('tokens_in', $in);
            $this->stats->add('tokens_out', $out);

            if (! $response->successful()) {
                if ($response->status() === 429 || $response->serverError()) {
                    continue;
                }
                break;
            }

            $parsed = $this->parse((string) $response->json('choices.0.message.content'));

            if ($parsed === null) {
                break;
            }

            $this->stats->add('fallback_success');
            $result = $parsed + ['tokens_in' => $in, 'tokens_out' => $out, 'cached' => false];
            Cache::put($cacheKey, array_diff_key($result, ['tokens_in' => 0, 'tokens_out' => 0, 'cached' => 0]), $window);

            return $result;
        }

        $this->stats->add('fallback_failed');
        // A failed answer is remembered too, so a broken message does not cost a call every time it is typed.
        Cache::put($cacheKey, false, $window);

        return null;
    }

    /**
     * Strict shape check of Groq's JSON; anything outside it is discarded.
     *
     * @return array{intent: string, category: ?string, attribute: ?string, keywords: list<string>, language: string, meaning: string, confidence: float, clarify: bool}|null
     */
    public function parse(string $content): ?array
    {
        $data = json_decode($content, true);

        if (! is_array($data) || ! is_string($data['i'] ?? null) || ! in_array($data['i'], self::INTENTS, true)) {
            return null;
        }

        $text = fn (mixed $v, int $max): ?string => is_string($v) && trim($v) !== '' ? mb_substr(trim(strip_tags($v)), 0, $max) : null;
        $keywords = array_values(array_filter(array_map(fn ($k): ?string => $text($k, 30), is_array($data['k'] ?? null) ? array_slice($data['k'], 0, 6) : [])));
        $confidence = is_numeric($data['f'] ?? null) ? max(0.0, min(1.0, (float) $data['f'])) : 0.0;

        return [
            'intent' => $data['i'], 'category' => $text($data['c'] ?? null, 100), 'attribute' => $text($data['a'] ?? null, 60), 'keywords' => $keywords,
            'language' => in_array($data['l'] ?? null, ['en', 'bn', 'bl'], true) ? $data['l'] : 'en', 'meaning' => (string) $text($data['n'] ?? null, 190),
            'confidence' => $confidence, 'clarify' => (bool) ($data['q'] ?? false),
        ];
    }

    /** @return list<string> */
    private function categoryNames(int $maxInputTokens): array
    {
        return Category::query()->where('is_active', true)->orderBy('sort_order')->limit(40)->pluck('name')
            ->map(fn (string $n): string => mb_substr($n, 0, 24))->take(max(10, (int) ($maxInputTokens / 8)))->values()->all();
    }

    /** A real category the answer names, or null: Groq's word is never trusted on its own. */
    public function realCategory(?string $name): ?Category
    {
        if ($name === null) {
            return null;
        }

        return Category::query()->where('is_active', true)->get()->first(fn (Category $c): bool => Str::lower($c->name) === Str::lower($name) || Str::singular(Str::lower($c->name)) === Str::singular(Str::lower($name)));
    }

    /** Whether the catalogue itself mentions the attribute (an attribute, a value, or a visible product's own text). */
    public function attributeInCatalogue(string $attribute): bool
    {
        $needle = Str::lower(trim($attribute));

        if ($needle === '' || mb_strlen($needle) < 3) {
            return false;
        }

        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $needle).'%';

        return Attribute::query()->whereRaw('LOWER(name) = ?', [$needle])->exists()
            || AttributeValue::query()->whereRaw('LOWER(value) = ?', [$needle])->exists()
            || Product::query()->visible()->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('description', 'like', $like)->orWhere('short_description', 'like', $like)->orWhere('specifications', 'like', $like))->exists();
    }
}
