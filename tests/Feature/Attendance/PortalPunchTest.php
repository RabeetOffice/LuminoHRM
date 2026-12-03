<?php

use App\Models\Attendance;
use App\Models\Device;
use App\Models\DevicePunch;
use App\Models\Employee;
use App\Models\User;
use App\Support\Attendance\PunchIngestor;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Activitylog\Models\Activity;

/*
| Clock in / out from the portal (PortalPunchController, App\Support\Attendance\PortalPunch). "Now" is 2026-11-24
| 09:10 in Karachi (the company zone): a Tuesday, attendance day 2026-11-24, default shift 09:00-18:00.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-11-24 09:10:00', 'Asia/Karachi'));
    Settings::set('attendance', ['start_date' => '2026-01-01']);
});

/** A user with the given role whose employee record may (or may not) punch from the portal. */
function ppUser(string $role = 'employee', array $attrs = []): User
{
    $user = userWithRole($role);
    employeeFor($user, array_merge(['joining_date' => '2026-01-01', 'status' => 'active', 'portal_punch' => true], $attrs));

    return $user->fresh();
}

function ppPunch(User $user, string $ip = '203.0.113.7'): TestResponse
{
    return test()->actingAs($user)->withServerVariables(['REMOTE_ADDR' => $ip])->from('/dashboard')->post('/my/attendance/punch');
}

// ---------------------------------------------------------------- punching

it('stores a portal punch with the company wall-clock time and the IP, and decides the day at once', function () {
    $user = ppUser();

    ppPunch($user)->assertRedirect('/dashboard')->assertSessionHas('success', 'Clocked in at 09:10.');

    $punch = DevicePunch::query()->sole();
    expect($punch->getRawOriginal('punch_time'))->toBe('2026-11-24 09:10:00')
        ->and($punch->punch_date)->toBe('2026-11-24')
        ->and($punch->source)->toBe('portal')
        ->and($punch->device_id)->toBeNull()
        ->and($punch->ip_address)->toBe('203.0.113.7')
        ->and($punch->employee_id)->toBe($user->employee_id)
        ->and($punch->device_user_id)->toBe(DevicePunch::PORTAL_USER_PREFIX.$user->employee_id);

    // Decided straight away (not left for the every-minute rebuild): late by 10 minutes is within the 15-minute grace.
    $day = Attendance::query()->where('employee_id', $user->employee_id)->sole();
    expect($day->status)->toBe('present')
        ->and($day->needs_rebuild)->toBeFalse()
        ->and(substr((string) $day->getRawOriginal('clock_in'), 0, 19))->toBe('2026-11-24 09:10:00');
});

it('labels the next punch a clock-out after an odd number of punches, and decides the closed pair', function () {
    $user = ppUser();
    ppPunch($user)->assertSessionHas('success');

    $this->travelTo(CarbonImmutable::parse('2026-11-24 18:05:00', 'Asia/Karachi'));
    ppPunch($user)->assertSessionHas('success', 'Clocked out at 18:05.');

    $day = Attendance::query()->where('employee_id', $user->employee_id)->sole();
    expect($day->worked_minutes)->toBe(535)
        ->and(substr((string) $day->getRawOriginal('clock_out'), 11, 8))->toBe('18:05:00');
});

it('refuses a second portal punch within 60 seconds', function () {
    $user = ppUser();
    ppPunch($user)->assertSessionHas('success');

    $this->travel(59)->seconds();
    ppPunch($user)->assertSessionHas('error');
    expect(DevicePunch::query()->count())->toBe(1);

    $this->travel(1)->seconds();
    ppPunch($user)->assertSessionHas('success');
    expect(DevicePunch::query()->count())->toBe(2);
});

it('refuses a punch in a locked payroll month', function () {
    $user = ppUser();
    payrollRun('2026-11', 'approved');

    ppPunch($user)->assertSessionHas('error');

    expect(DevicePunch::query()->count())->toBe(0)
        ->and(Attendance::query()->count())->toBe(0);
});

it('refuses people who may not punch from the portal', function (array $attrs) {
    $user = ppUser('employee', $attrs);

    ppPunch($user)->assertForbidden();
    expect(DevicePunch::query()->count())->toBe(0);
})->with([
    'flag off' => [['portal_punch' => false]],
    'inactive' => [['status' => 'inactive']],
    'resigned' => [['status' => 'resigned']],
]);

it('allows a probation employee and any role with the flag', function (string $role, string $status) {
    ppPunch(ppUser($role, ['status' => $status]))->assertSessionHas('success');
})->with([['employee', 'probation'], ['manager', 'active'], ['hr', 'active']]);

it('refuses an account with no employee record and a guest', function () {
    $this->actingAs(userWithRole('employee'))->post('/my/attendance/punch')->assertForbidden();
    auth()->logout();
    $this->post('/my/attendance/punch')->assertRedirect('/login');

    expect(DevicePunch::query()->count())->toBe(0);
});

it('stores the punch on the attendance day under the day cutoff', function () {
    $user = ppUser();
    $this->travelTo(CarbonImmutable::parse('2026-11-25 00:30:00', 'Asia/Karachi'));

    ppPunch($user)->assertSessionHas('success');

    expect(DevicePunch::query()->sole()->punch_date)->toBe('2026-11-24');
});

it('never moves portal punches when the machine user ID changes', function () {
    $user = ppUser();
    ppPunch($user);
    $employee = Employee::query()->findOrFail($user->employee_id);

    $employee->forceFill(['device_user_id' => '555'])->save();
    app(PunchIngestor::class)->relink($employee, null);
    $employee->forceFill(['device_user_id' => '556'])->save();
    app(PunchIngestor::class)->relink($employee, '555');

    expect(DevicePunch::query()->sole()->employee_id)->toBe($employee->id);
});

// ---------------------------------------------------------------- the cards

it('shows the punch card on the dashboard and My Attendance only to people allowed to punch', function () {
    $user = ppUser();
    punch(Employee::query()->findOrFail($user->employee_id), '2026-11-24 09:01:00');

    $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($p) => $p
        ->where('portalPunch.date', '2026-11-24')
        ->where('portalPunch.punches', ['09:01'])
        ->where('portalPunch.next', 'out'));
    $this->actingAs($user)->get('/my/attendance')->assertInertia(fn ($p) => $p->where('portalPunch.next', 'out'));

    $other = ppUser('employee', ['portal_punch' => false]);
    $this->actingAs($other)->get('/dashboard')->assertInertia(fn ($p) => $p->missing('portalPunch'));
    $this->actingAs($other)->get('/my/attendance')->assertInertia(fn ($p) => $p->where('portalPunch', null));
});

it('shares the header clock (punchClock) on every page only with people allowed to punch', function () {
    $user = ppUser();

    $this->actingAs($user)->get('/my/attendance')->assertInertia(fn ($p) => $p
        ->where('punchClock.date', '2026-11-24')
        ->where('punchClock.punches', [])
        ->where('punchClock.next', 'in'));

    ppPunch($user)->assertSessionHas('success');
    $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($p) => $p
        ->where('punchClock.punches', ['09:10'])
        ->where('punchClock.next', 'out'));

    // Not allowed: the flag is off, the person is not working, or the account has no employee record.
    $off = ppUser('employee', ['portal_punch' => false]);
    $this->actingAs($off)->get('/dashboard')->assertInertia(fn ($p) => $p->where('punchClock', null));

    $resigned = ppUser('employee', ['status' => 'resigned']);
    $this->actingAs($resigned)->get('/dashboard')->assertInertia(fn ($p) => $p->where('punchClock', null));

    $admin = userWithRole('admin');
    $this->actingAs($admin)->get('/dashboard')->assertInertia(fn ($p) => $p->where('punchClock', null));
});

// ---------------------------------------------------------------- the employee flag

it('lets HR and Admin turn the flag on from the employee form, audited and shown on the profile', function (string $role) {
    $by = userWithRole($role);
    $employee = Employee::factory()->create(['joining_date' => '2026-01-01']);

    $this->actingAs($by)->put("/employees/{$employee->id}", [
        'first_name' => $employee->first_name, 'last_name' => $employee->last_name, 'email' => $employee->email,
        'department_id' => $employee->department_id, 'designation_id' => $employee->designation_id,
        'joining_date' => '2026-01-01', 'employment_type' => 'full_time', 'role' => 'employee',
        'employee_code' => $employee->employee_code, 'portal_punch' => true,
    ])->assertSessionHasNoErrors();

    expect($employee->fresh()->portal_punch)->toBeTrue();

    $entry = Activity::query()->where('log_name', 'employees')->where('subject_id', $employee->id)->latest('id')->firstOrFail();
    expect($entry->properties['old']['portal_punch'])->toBeFalse()
        ->and($entry->properties['attributes']['portal_punch'])->toBeTrue();

    $this->actingAs($by)->get("/employees/{$employee->id}/edit")->assertInertia(fn ($p) => $p->where('employee.portal_punch', true));
    $this->actingAs($by)->get("/employees/{$employee->id}")->assertInertia(fn ($p) => $p->where('employee.employment.portal_punch', true));
})->with(['admin', 'hr']);

it('does not let managers or employees change the flag', function (string $role) {
    Notification::fake();
    $by = userWithRole($role);
    $employee = Employee::factory()->create(['joining_date' => '2026-01-01']);

    $this->actingAs($by)->put("/employees/{$employee->id}", [
        'first_name' => $employee->first_name, 'last_name' => $employee->last_name, 'email' => $employee->email,
        'department_id' => $employee->department_id, 'designation_id' => $employee->designation_id,
        'joining_date' => '2026-01-01', 'employment_type' => 'full_time', 'portal_punch' => true,
    ])->assertForbidden();

    expect($employee->fresh()->portal_punch)->toBeFalse();
})->with(['manager', 'employee']);

// ---------------------------------------------------------------- machines and raw punches

it('never lists the portal as a machine and keeps the iclock endpoint closed to it', function () {
    Device::factory()->create(['name' => 'Front door', 'serial_no' => 'SNFRONT']);
    ppPunch(ppUser());

    $this->actingAs(userWithRole('admin'))->get('/hrm-settings/devices')
        ->assertInertia(fn ($p) => $p->has('devices', 1)->where('devices.0.serial_no', 'SNFRONT'));

    expect(Device::query()->count())->toBe(1);
    $this->get('/iclock/cdata?SN=PORTAL')->assertStatus(403);
});

it('shows portal punches on Raw Punches as Web portal with the IP, filterable by source', function () {
    $user = ppUser();
    ppPunch($user, '198.51.100.20');
    punch('777', '2026-11-24 08:55:00');
    $admin = userWithRole('admin');

    $this->actingAs($admin)->get('/attendance/punches')->assertInertia(fn ($p) => $p
        ->has('punches.data', 2)
        ->where('punches.data.0.source', 'portal')
        ->where('punches.data.0.device', 'Web portal')
        ->where('punches.data.0.ip_address', '198.51.100.20')
        ->where('punches.data.1.ip_address', null)
        ->where('sources', ['device', 'import', 'manual', 'portal']));

    $this->actingAs($admin)->get('/attendance/punches?source=portal')
        ->assertInertia(fn ($p) => $p->has('punches.data', 1)->where('filters.source', 'portal'));
    $this->actingAs($admin)->get('/attendance/punches?source=device')
        ->assertInertia(fn ($p) => $p->has('punches.data', 1)->where('punches.data.0.source', 'device'));
    $this->actingAs($admin)->get('/attendance/punches?source=bogus')
        ->assertInertia(fn ($p) => $p->has('punches.data', 2)->where('filters.source', ''));
});
