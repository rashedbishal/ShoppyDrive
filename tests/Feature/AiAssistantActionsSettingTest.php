<?php

use App\Models\Setting;
use App\Support\AiAssistantConfig;

function actionsAdmin()
{
    return createMotherAdmin();
}

function savePayload(array $extra = []): array
{
    return array_merge(['enabled' => true, 'model' => AiAssistantConfig::DEFAULT_MODEL, 'provider' => 'internal'], $extra);
}

it('is read-only until an admin ticks actions', function () {
    expect(AiAssistantConfig::internalActions())->toBe([]);
});

it('saves ticked actions from the CMS and ignores unknown ones', function () {
    $this->actingAs(actionsAdmin(), 'admin')
        ->post(route('admin.settings.ai-assistant.update'), savePayload(['actions' => ['place_order', 'wishlist']]))
        ->assertRedirect();

    expect(AiAssistantConfig::internalActions())->toBe(['place_order', 'wishlist']);

    $this->actingAs(actionsAdmin(), 'admin')
        ->post(route('admin.settings.ai-assistant.update'), savePayload(['actions' => ['cart_add']]))
        ->assertSessionHasErrors('actions.0');

    expect(AiAssistantConfig::internalActions())->toBe(['place_order', 'wishlist']);
});

it('switches every action off with an empty list, even if the env default lists some', function () {
    config(['internal_ai.actions' => ['place_order']]);
    expect(AiAssistantConfig::internalActions())->toBe(['place_order']);

    $this->actingAs(actionsAdmin(), 'admin')
        ->postJson(route('admin.settings.ai-assistant.update'), savePayload(['actions' => []]))
        ->assertRedirect();

    expect(Setting::where('key', AiAssistantConfig::ACTIONS_KEY)->first()->value)->toBe([])
        ->and(AiAssistantConfig::internalActions())->toBe([]);
});

it('keeps the saved actions when a save omits them (native app)', function () {
    $admin = actionsAdmin();
    $this->actingAs($admin, 'admin')->post(route('admin.settings.ai-assistant.update'), savePayload(['actions' => ['coupon']]));
    $this->actingAs($admin, 'admin')->post(route('admin.settings.ai-assistant.update'), savePayload());

    expect(AiAssistantConfig::internalActions())->toBe(['coupon']);
});

it('shows the checkboxes data on the settings page', function () {
    $this->actingAs(actionsAdmin(), 'admin')
        ->get(route('admin.settings.ai-assistant.index'))
        ->assertInertia(fn ($page) => $page->has('internalActions.place_order')->where('enabledActions', []));
});
