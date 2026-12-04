<?php

declare(strict_types=1);

/*
 * DISC-124: the native CMS app reads the Received SMS page (search, matched
 * filter, pagination) and deletes an SMS through the CMS's own
 * ReceivedSmsController, which re-checks the admin's password, and the
 * received_sms permissions.
 */

use App\Models\Admin;
use App\Models\ReceivedSms;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appReceivedSmsHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appReceivedSms(array $overrides = []): ReceivedSms
{
    return ReceivedSms::create($overrides + [
        'sender' => 'bKash',
        'provider' => 'bkash',
        'content' => 'You have received Tk 500.00 from 01700000000. TrxID ABC123XYZ',
        'received_at' => now(),
        'parsed_transaction_id' => 'ABC123XYZ',
        'parsed_amount' => 500,
        'is_matched' => false,
    ]);
}

test('the app can read, search and filter received SMS', function () {
    $headers = appReceivedSmsHeaders(createMotherAdmin());
    appReceivedSms();
    appReceivedSms(['parsed_transaction_id' => 'MATCHED999', 'is_matched' => true, 'sender' => 'NAGAD', 'provider' => 'nagad']);

    $this->get(route('admin.received-sms.index'), $headers)
        ->assertOk()
        ->assertJsonPath('props.sms.total', 2);

    $this->get(route('admin.received-sms.index', ['search' => 'ABC123']), $headers)
        ->assertOk()
        ->assertJsonPath('props.sms.total', 1)
        ->assertJsonPath('props.sms.data.0.parsed_transaction_id', 'ABC123XYZ');

    $this->get(route('admin.received-sms.index', ['matched' => 'yes']), $headers)
        ->assertOk()
        ->assertJsonPath('props.sms.total', 1)
        ->assertJsonPath('props.sms.data.0.parsed_transaction_id', 'MATCHED999');
});

test('deleting an SMS from the app still needs the admin password', function () {
    $headers = appReceivedSmsHeaders(createMotherAdmin());
    $sms = appReceivedSms();

    $this->delete(route('admin.received-sms.destroy', $sms), ['password' => 'wrong-password'], $headers)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['password']);
    expect(ReceivedSms::whereKey($sms->id)->exists())->toBeTrue();

    $this->delete(route('admin.received-sms.destroy', $sms), ['password' => 'password'], $headers)
        ->assertOk()
        ->assertJsonPath('flash.success', 'SMS deleted successfully.');
    expect(ReceivedSms::whereKey($sms->id)->exists())->toBeFalse();
});

test('the received SMS permission still decides who may delete from the app', function () {
    $viewer = Admin::create(['name' => 'Staff', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => ['received_sms' => ['view']]]);
    $sms = appReceivedSms();
    $headers = appReceivedSmsHeaders($viewer);

    $this->get(route('admin.received-sms.index'), $headers)->assertOk();
    $this->delete(route('admin.received-sms.destroy', $sms), ['password' => 'password'], $headers)->assertForbidden();

    expect(ReceivedSms::whereKey($sms->id)->exists())->toBeTrue();
});
