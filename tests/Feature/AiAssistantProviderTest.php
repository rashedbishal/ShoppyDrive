<?php

declare(strict_types=1);

use App\Models\Admin;
use App\Models\Setting;
use App\Support\AiAssistantConfig;
use Illuminate\Support\Facades\Http;

use function Pest\Laravel\actingAs;

function saveAiSettings(array $data): void
{
    test()->post(route('admin.settings.ai-assistant.update'), $data + ['api_key' => '', 'enabled' => true, 'model' => 'llama-3.1-8b-instant'])
        ->assertSessionHasNoErrors();
}

function fakeGroqChat(): void
{
    Http::fake(['api.groq.com/*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'from groq']]]])]);
}

test('a shop that never chose a provider keeps Groq', function () {
    Setting::updateOrCreate(['key' => AiAssistantConfig::API_KEY_KEY], ['value' => 'key', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => AiAssistantConfig::ENABLED_KEY], ['value' => true, 'group' => 'ai_assistant']);
    fakeGroqChat();

    $this->postJson(route('assistant.chat'), ['message' => 'hello'])->assertJsonPath('reply', 'from groq');
});

test('switching providers changes which engine answers, and back', function () {
    fakeGroqChat();
    actingAs(createMotherAdmin(), 'admin');
    saveAiSettings(['api_key' => 'key', 'provider' => 'internal']);

    // A signed-in admin is redirected away from storefront routes, so the
    // customer's side is asked without that login.
    auth('admin')->logout();
    $this->postJson(route('assistant.chat'), ['message' => 'hello'])->assertOk()
        ->assertJsonPath('reply', fn (string $reply): bool => str_starts_with($reply, 'Hi!'));
    Http::assertNothingSent();

    actingAs(createMotherAdmin(), 'admin');
    saveAiSettings(['provider' => 'groq']);
    auth('admin')->logout();

    $this->postJson(route('assistant.chat'), ['message' => 'hello'])->assertJsonPath('reply', 'from groq');
    expect(AiAssistantConfig::apiKey())->toBe('key');
});

test('Internal AI needs no API key, Groq still does', function () {
    Setting::updateOrCreate(['key' => AiAssistantConfig::ENABLED_KEY], ['value' => true, 'group' => 'ai_assistant']);

    $this->postJson(route('assistant.chat'), ['message' => 'hello'])->assertStatus(404);

    Setting::updateOrCreate(['key' => AiAssistantConfig::PROVIDER_KEY], ['value' => 'internal', 'group' => 'ai_assistant']);

    $this->postJson(route('assistant.chat'), ['message' => 'hello'])->assertOk();
});

test('only a known provider can be saved', function () {
    actingAs(createMotherAdmin(), 'admin');

    $this->post(route('admin.settings.ai-assistant.update'), ['enabled' => true, 'model' => 'llama-3.1-8b-instant', 'provider' => 'openai'])
        ->assertSessionHasErrors('provider');

    expect(AiAssistantConfig::provider())->toBe('groq');
});

test('a save without a provider, as the native app sends, keeps the choice', function () {
    actingAs(createMotherAdmin(), 'admin');
    saveAiSettings(['provider' => 'internal']);
    saveAiSettings([]);

    expect(AiAssistantConfig::provider())->toBe('internal');
});

test('the settings page with Internal AI selected never calls Groq', function () {
    Setting::updateOrCreate(['key' => AiAssistantConfig::API_KEY_KEY], ['value' => 'key', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => AiAssistantConfig::PROVIDER_KEY], ['value' => 'internal', 'group' => 'ai_assistant']);
    Http::fake();
    actingAs(createMotherAdmin(), 'admin');

    $props = $this->get(route('admin.settings.ai-assistant.index'))->assertOk()->viewData('page')['props'];

    expect($props['provider'])->toBe('internal')
        ->and($props['internalStatus'])->toHaveKeys(['products', 'policies', 'contact']);
    Http::assertNothingSent();
});

test('view-only staff cannot change the provider', function () {
    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer@example.com', 'password' => bcrypt('password'), 'permissions' => ['ai_assistant' => ['view']]]);
    actingAs($viewer, 'admin');

    $this->post(route('admin.settings.ai-assistant.update'), ['enabled' => true, 'model' => 'llama-3.1-8b-instant', 'provider' => 'internal'])
        ->assertForbidden();

    expect(AiAssistantConfig::provider())->toBe('groq');
});

test('each provider counts its own limit, and Groq keeps 20 an hour', function () {
    Setting::updateOrCreate(['key' => 'ai_assistant_api_key'], ['value' => 'test-groq-key', 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_enabled'], ['value' => true, 'group' => 'ai_assistant']);
    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'internal', 'group' => 'ai_assistant']);
    $chat = fn () => $this->postJson(route('assistant.chat'), ['message' => 'hello']);

    foreach (range(1, 60) as $i) {
        $chat()->assertOk();
    }
    $chat()->assertStatus(429);

    Setting::updateOrCreate(['key' => 'ai_assistant_provider'], ['value' => 'groq', 'group' => 'ai_assistant']);
    Http::fake(['api.groq.com/*' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Hi']]]])]);
    // Groq has not used any of its allowance.
    foreach (range(1, 20) as $i) {
        $chat()->assertOk();
    }
    $chat()->assertStatus(429);
});
