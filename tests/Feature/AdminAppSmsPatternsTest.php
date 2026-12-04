<?php

declare(strict_types=1);

/*
 * DISC-123: the native CMS app reads the SMS Patterns page and adds, edits,
 * deletes and bulk-updates patterns through the CMS's own
 * SmsPatternController, SafeSmsRegex rule and sms_patterns permissions.
 */

use App\Models\Admin;
use App\Models\SmsPattern;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appSmsPatternHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

/** @return array<string, mixed> */
function appSmsPatternPayload(array $overrides = []): array
{
    return $overrides + [
        'provider' => 'bkash',
        'name' => 'App bKash received',
        'identifier' => 'TrxID',
        'sender_regex' => '',
        'txn_id_regex' => 'TrxID\s+([A-Z0-9]+)',
        'amount_regex' => 'received Tk\s+([\d,]+(?:\.\d+)?)',
        'sort_order' => 5,
    ];
}

test('the app can read the SMS patterns page', function () {
    SmsPattern::create(appSmsPatternPayload(['is_active' => true]));

    $this->get(route('admin.sms-patterns.index'), appSmsPatternHeaders(createMotherAdmin()))
        ->assertOk()
        ->assertJsonFragment(['name' => 'App bKash received']);
});

test('adding, editing and deleting a pattern works from the app', function () {
    $headers = appSmsPatternHeaders(createMotherAdmin());

    $this->post(route('admin.sms-patterns.store'), appSmsPatternPayload(), $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Pattern added.');
    $pattern = SmsPattern::where('name', 'App bKash received')->firstOrFail();
    expect($pattern->is_active)->toBeTrue()
        ->and($pattern->sender_regex)->toBeNull();

    $this->patch(route('admin.sms-patterns.update', $pattern), appSmsPatternPayload(['provider' => 'nagad', 'sender_regex' => '(NAGAD)', 'is_active' => false]), $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Pattern updated.');
    expect($pattern->fresh()->provider)->toBe('nagad')
        ->and($pattern->fresh()->sender_regex)->toBe('(NAGAD)')
        ->and($pattern->fresh()->is_active)->toBeFalse();

    $this->delete(route('admin.sms-patterns.destroy', $pattern), [], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'Pattern deleted.');
    expect(SmsPattern::whereKey($pattern->id)->exists())->toBeFalse();
});

test('unsafe or broken expressions are still refused, and bulk actions work from the app', function () {
    $headers = appSmsPatternHeaders(createMotherAdmin());
    $before = SmsPattern::count();

    $this->post(route('admin.sms-patterns.store'), appSmsPatternPayload(['provider' => 'rocket', 'txn_id_regex' => '([A-Z', 'amount_regex' => '(a+)+$']), $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['provider', 'txn_id_regex', 'amount_regex']);
    expect(SmsPattern::count())->toBe($before);

    $first = SmsPattern::create(appSmsPatternPayload(['name' => 'One', 'is_active' => true]));
    $second = SmsPattern::create(appSmsPatternPayload(['name' => 'Two', 'is_active' => true]));

    $this->patch(route('admin.sms-patterns.updateStatusMany'), ['ids' => [$first->id, $second->id], 'active' => false], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 SMS pattern(s) deactivated.');
    expect($first->fresh()->is_active)->toBeFalse();

    $this->delete(route('admin.sms-patterns.destroyMany'), ['ids' => [$first->id, $second->id]], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', '2 pattern(s) deleted.');
    expect(SmsPattern::count())->toBe($before);
});

test('the SMS patterns permission still decides who may change patterns from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['sms_patterns' => ['view']]]);
    $pattern = SmsPattern::create(appSmsPatternPayload(['is_active' => true]));
    $headers = appSmsPatternHeaders($viewer);
    $before = SmsPattern::count();

    $this->get(route('admin.sms-patterns.index'), $headers)->assertOk();
    $this->post(route('admin.sms-patterns.store'), appSmsPatternPayload(), $headers)->assertForbidden();
    $this->patch(route('admin.sms-patterns.update', $pattern), appSmsPatternPayload(['is_active' => false]), $headers)->assertForbidden();
    $this->delete(route('admin.sms-patterns.destroy', $pattern), [], $headers)->assertForbidden();

    expect(SmsPattern::count())->toBe($before)
        ->and($pattern->fresh()->is_active)->toBeTrue();
});
