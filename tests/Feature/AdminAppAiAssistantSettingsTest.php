<?php

declare(strict_types=1);

/*
 * DISC-130: the native CMS app reads and saves the AI Assistant settings
 * through the CMS's AiAssistantSettingsController, so the full key still
 * reaches only admins who may update the section.
 */

use App\Models\Admin;
use App\Models\Setting;
use App\Support\AiAssistantConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    // The page asks Groq which models the saved key can reach.
    Http::fake(['*' => Http::response(['data' => [['id' => 'llama-3.1-8b-instant']]])]);
});

/** @return array<string, string> */
function appAiAssistantHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

test('the app reads the AI assistant settings, with the full key only for editors', function () {
    Setting::updateOrCreate(['key' => AiAssistantConfig::API_KEY_KEY], ['value' => 'gsk_test_key_123456', 'group' => 'ai_assistant']);
    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['ai_assistant' => ['view']]]);

    $this->get(route('admin.settings.ai-assistant.index'), appAiAssistantHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonPath('props.hasKey', true)
        ->assertJsonPath('props.fullKey', 'gsk_test_key_123456')
        ->assertJsonPath('props.maskedKey', '*************123456');

    $response = $this->get(route('admin.settings.ai-assistant.index'), appAiAssistantHeaders($viewer))->assertOk();
    expect($response->json('props'))->not->toHaveKey('fullKey');
});

test('saving the AI assistant settings from the app keeps the CMS rules', function () {
    Setting::updateOrCreate(['key' => AiAssistantConfig::API_KEY_KEY], ['value' => 'gsk_keep_me', 'group' => 'ai_assistant']);
    $headers = appAiAssistantHeaders(createMotherAdmin());

    $this->post(route('admin.settings.ai-assistant.update'), ['enabled' => true, 'model' => 'not-a-model'], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['model']);

    $this->post(route('admin.settings.ai-assistant.update'), ['api_key' => '', 'enabled' => true, 'model' => 'llama-3.3-70b-versatile'], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'AI assistant settings saved.');

    expect(Setting::where('key', AiAssistantConfig::API_KEY_KEY)->value('value'))->toBe('gsk_keep_me')
        ->and(Setting::where('key', AiAssistantConfig::MODEL_KEY)->value('value'))->toBe('llama-3.3-70b-versatile')
        ->and((bool) Setting::where('key', AiAssistantConfig::ENABLED_KEY)->value('value'))->toBeTrue();
});

test('view-only staff cannot save the AI assistant settings from the app', function () {
    $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['ai_assistant' => ['view']]]);

    $this->post(route('admin.settings.ai-assistant.update'), ['api_key' => 'gsk_stolen', 'enabled' => true, 'model' => 'llama-3.1-8b-instant'], appAiAssistantHeaders($viewer))
        ->assertForbidden();

    expect(Setting::where('key', AiAssistantConfig::API_KEY_KEY)->exists())->toBeFalse();
});
