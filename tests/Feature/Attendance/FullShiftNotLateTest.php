<?php

use App\Models\Attendance;
use App\Models\Employee;
use App\Support\Attendance\AttendanceRebuilder;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/*
| settings('attendance.full_shift_not_late') (default on): a closed day clocked in late is present, 0 late minutes, when
| the worked minutes reach the shift's length. The default shift is 09:00-18:00 (540 minutes), 15 minutes grace.
| "Now" is 2026-11-24 14:00 in Karachi: 2026-11-23 (Monday) is closed, 2026-11-24 is open.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-24 14:00:00', 'Asia/Karachi'));
    Settings::set('attendance', ['start_date' => '2026-01-01']);
});

function fsEmployee(): Employee
{
    return Employee::factory()->create(['joining_date' => '2026-01-01']);
}

function fsRow(Employee $e, string $date): ?Attendance
{
    return Attendance::query()->where('employee_id', $e->id)->where('date', $date)->first();
}

it('is on by default', function () {
    expect(settings('attendance.full_shift_not_late'))->toBeTrue();
});

it('saves and audits the setting like the other attendance rules', function () {
    $admin = userWithRole('admin');

    $this->actingAs($admin)->put('/hrm-settings/attendance', ['full_shift_not_late' => false])->assertSessionHasNoErrors();

    expect(settings('attendance.full_shift_not_late'))->toBeFalse()
        ->and(settings('attendance.late_rule_count'))->toBe(3); // other fields keep their stored values

    $entry = Activity::query()->where('log_name', 'settings')->where('description', 'Attendance settings changed')->latest('id')->first();
    expect($entry->properties['old']['attendance.full_shift_not_late'])->toBeTrue()
        ->and($entry->properties['attributes']['attendance.full_shift_not_late'])->toBeFalse()
        ->and($entry->causer_id)->toBe($admin->id);

    $this->actingAs(userWithRole('hr'))->put('/hrm-settings/attendance', validAttendance(['full_shift_not_late' => true]))
        ->assertSessionHasNoErrors();
    expect(settings('attendance.full_shift_not_late'))->toBeTrue();
});

it('validates the setting as a boolean', function () {
    $this->actingAs(userWithRole('admin'))->put('/hrm-settings/attendance', ['full_shift_not_late' => 'maybe'])
        ->assertSessionHasErrors('full_shift_not_late');

    expect(settings('attendance.full_shift_not_late'))->toBeTrue();
});

it('shows the setting on the Settings screen', function () {
    $this->actingAs(userWithRole('admin'))->get('/hrm-settings?group=attendance')
        ->assertInertia(fn ($page) => $page->where('values.attendance.full_shift_not_late', true));
});

it('makes a closed late day with the full shift worked present, and keeps the open day late until it closes', function () {
    $e = fsEmployee();
    punch($e, '2026-11-23 09:30:00');
    punch($e, '2026-11-23 18:35:00');
    punch($e, '2026-11-24 09:30:00');
    punch($e, '2026-11-24 13:00:00');

    $rebuilder = app(AttendanceRebuilder::class);
    $rebuilder->rebuild($e, '2026-11-23');
    $rebuilder->rebuild($e, '2026-11-24');

    expect(fsRow($e, '2026-11-23')->only(['status', 'late_minutes', 'worked_minutes', 'overtime_minutes']))
        ->toBe(['status' => 'present', 'late_minutes' => 0, 'worked_minutes' => 545, 'overtime_minutes' => 35])
        ->and(fsRow($e, '2026-11-23')->shift_rules)->toMatchArray(['full_shift_not_late' => true])
        ->and(fsRow($e, '2026-11-24')->only(['status', 'late_minutes']))->toBe(['status' => 'late', 'late_minutes' => 30]);
});

it('keeps a closed late day late when the setting is off', function () {
    Settings::set('attendance', ['full_shift_not_late' => false]);
    $e = fsEmployee();
    punch($e, '2026-11-23 09:30:00');
    punch($e, '2026-11-23 18:35:00');

    app(AttendanceRebuilder::class)->rebuild($e, '2026-11-23');

    expect(fsRow($e, '2026-11-23')->only(['status', 'late_minutes']))->toBe(['status' => 'late', 'late_minutes' => 30])
        ->and(fsRow($e, '2026-11-23')->shift_rules)->toMatchArray(['full_shift_not_late' => false]);
});

it('applies the setting in force to a closed day decided before it existed, the next time it is rebuilt', function () {
    Settings::set('attendance', ['full_shift_not_late' => false]);
    $e = fsEmployee();
    punch($e, '2026-11-23 09:30:00');
    punch($e, '2026-11-23 18:35:00');
    $rebuilder = app(AttendanceRebuilder::class);
    $rebuilder->closeDay('2026-11-23');
    $row = fsRow($e, '2026-11-23');
    expect($row->status)->toBe('late');

    // A snapshot written before the key existed: the next rebuild takes the current value (on).
    $old = array_diff_key($row->shift_rules, ['full_shift_not_late' => true]);
    DB::table('attendances')->where('id', $row->id)->update(['shift_rules' => json_encode($old), 'needs_rebuild' => true]);
    Settings::set('attendance', ['full_shift_not_late' => true]);
    $rebuilder->rebuildPending();

    expect(fsRow($e, '2026-11-23')->only(['status', 'late_minutes']))->toBe(['status' => 'present', 'late_minutes' => 0])
        ->and(fsRow($e, '2026-11-23')->shift_rules)->toMatchArray(['full_shift_not_late' => true]);
});

it('applies the setting to a manual correction of a past day', function () {
    $e = fsEmployee();

    $this->actingAs(userWithRole('hr'))->put("/attendance/daily/{$e->id}/2026-11-23", [
        'clock_in' => '09:40', 'clock_out' => '18:45', 'status' => null, 'reason' => 'Machine was down',
    ])->assertSessionHasNoErrors();

    expect(fsRow($e, '2026-11-23')->only(['status', 'late_minutes', 'is_manual']))
        ->toBe(['status' => 'present', 'late_minutes' => 0, 'is_manual' => true]);
});

it('still counts the full shift when the person leaves up to 5 minutes short', function () {
    $short = fsEmployee();
    punch($short, '2026-11-23 09:30:00');
    punch($short, '2026-11-23 18:25:00'); // 535 minutes of 540: 5 short

    $tooShort = fsEmployee();
    punch($tooShort, '2026-11-23 09:30:00');
    punch($tooShort, '2026-11-23 18:24:00'); // 534 minutes: 6 short

    $rebuilder = app(AttendanceRebuilder::class);
    $rebuilder->rebuild($short, '2026-11-23');
    $rebuilder->rebuild($tooShort, '2026-11-23');

    expect(fsRow($short, '2026-11-23')->only(['status', 'late_minutes', 'worked_minutes']))
        ->toBe(['status' => 'present', 'late_minutes' => 0, 'worked_minutes' => 535])
        ->and(fsRow($tooShort, '2026-11-23')->only(['status', 'late_minutes']))->toBe(['status' => 'late', 'late_minutes' => 30]);
});

it('decides the days closed before the rule again when the update runs', function () {
    Settings::set('attendance', ['full_shift_not_late' => false]);
    $e = fsEmployee();
    punch($e, '2026-11-23 10:37:00');
    punch($e, '2026-11-23 19:59:00');
    app(AttendanceRebuilder::class)->closeDay('2026-11-23');
    expect(fsRow($e, '2026-11-23')->status)->toBe('late');

    Settings::set('attendance', ['full_shift_not_late' => true]);
    (require database_path('migrations/2026_12_03_110000_rebuild_attendance_for_full_shift_rule.php'))->up();

    expect(fsRow($e, '2026-11-23')->only(['status', 'late_minutes', 'worked_minutes']))
        ->toBe(['status' => 'present', 'late_minutes' => 0, 'worked_minutes' => 562]);
});
