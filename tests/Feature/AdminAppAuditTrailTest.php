<?php

declare(strict_types=1);

/*
 * DISC-143: Admin › Audit Trail from the native CMS app — the log with its
 * filter and pages (audit_trail view permission), and clearing it, which
 * AuditTrailController keeps mother-only behind her password
 * (MotherPasswordGate, shared five-wrong-passwords lock).
 */

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Activitylog\Models\Activity;

uses(RefreshDatabase::class);

/** @return array<string, string> */
function appAuditHeaders(Admin $admin): array
{
    return ['Authorization' => 'Bearer '.$admin->createToken('Pixel 8')->plainTextToken];
}

function appAuditStaff(array $permissions): Admin
{
    return Admin::create(['name' => 'Staff Member', 'email' => 'staff-'.uniqid().'@example.com', 'password' => bcrypt('password'), 'permissions' => $permissions]);
}

test('the app reads the audit trail with its filter and pages', function () {
    $mother = createMotherAdmin();
    foreach (range(1, 31) as $i) {
        activity('admin')->causedBy($mother)->event('updated')->log("Admin entry {$i}");
    }
    activity('orders')->event('created')->log('Order entry');
    $headers = appAuditHeaders($mother);

    $this->get(route('admin.audit-trail.index'), $headers)->assertOk()
        ->assertJsonPath('props.activities.total', Activity::count())
        ->assertJsonPath('props.activities.data.0.description', 'Order entry')
        ->assertJsonPath('props.activities.data.1.log_name_label', 'Admin Activity')
        ->assertJsonPath('props.canClear', true);
    $this->get(route('admin.audit-trail.index', ['log_name' => 'orders']), $headers)->assertOk()
        ->assertJsonPath('props.activities.total', 1)
        ->assertJsonPath('props.filters.log_name', 'orders');
    $this->get(route('admin.audit-trail.index', ['page' => 2]), $headers)->assertOk()
        ->assertJsonPath('props.activities.current_page', 2);
});

test('the mother clears the audit trail from the app only with her password', function () {
    $mother = createMotherAdmin();
    activity('admin')->event('updated')->log('Old entry');
    $headers = appAuditHeaders($mother);

    $this->delete(route('admin.audit-trail.destroy'), ['password' => 'wrong'], $headers)
        ->assertUnprocessable()->assertJsonPath('errors.password', 'Incorrect password.');
    expect(Activity::where('description', 'Old entry')->exists())->toBeTrue();

    $this->delete(route('admin.audit-trail.destroy'), ['password' => 'password'], $headers)
        ->assertOk()->assertJsonPath('flash.success', 'Audit trail cleared.');
    expect(Activity::pluck('event')->all())->toBe(['cleared']);
});

test('other admins can at most read the audit trail from the app', function () {
    activity('admin')->event('updated')->log('Kept entry');

    $this->get(route('admin.audit-trail.index'), appAuditHeaders(appAuditStaff(['orders' => ['view']])))->assertForbidden();

    $this->app['auth']->forgetGuards();
    $viewer = appAuditHeaders(appAuditStaff(['audit_trail' => ['view']]));
    $this->get(route('admin.audit-trail.index'), $viewer)->assertOk()->assertJsonPath('props.canClear', false);
    $this->delete(route('admin.audit-trail.destroy'), ['password' => 'password'], $viewer)->assertForbidden();
    expect(Activity::where('description', 'Kept entry')->exists())->toBeTrue();
});
