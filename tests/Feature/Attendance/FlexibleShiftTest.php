<?php

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Shift;
use App\Support\Attendance\AttendanceRebuilder;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;

/*
| Flexible shifts (shifts.is_flexible): saved and audited from Attendance > Shifts, snapshotted in each decided day's
| shift_rules, and decided by DayCalculator's flexible rules. "Now" is 2026-11-24 14:00 in Karachi: 2026-11-23 (Monday)
| is closed.
*/

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-24 14:00:00', 'Asia/Karachi'));
    Settings::set('attendance', ['start_date' => '2026-01-01']);
});

/** A complete valid shift payload, merged with $overrides. */
function flexPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Remote',
        'start_time' => '09:00',
        'end_time' => '18:00',
        'grace_minutes' => 0,
        'half_day_hours' => 4,
        'weekly_offs' => ['saturday', 'sunday'],
        'is_flexible' => true,
    ], $overrides);
}

function flexRow(Employee $e, string $date): ?Attendance
{
    return Attendance::query()->where('employee_id', $e->id)->where('date', $date)->first();
}

it('saves a flexible shift, lists it and audits the flag', function () {
    $admin = userWithRole('admin');

    $this->actingAs($admin)->post('/attendance/shifts', flexPayload())->assertSessionHasNoErrors()->assertRedirect();

    $shift = Shift::query()->where('name', 'Remote')->firstOrFail();
    expect($shift->is_flexible)->toBeTrue();

    $this->actingAs($admin)->get('/attendance/shifts')
        ->assertInertia(fn ($p) => $p->where('shifts.1.name', 'Remote')->where('shifts.1.is_flexible', true));

    $this->actingAs($admin)->put("/attendance/shifts/{$shift->id}", flexPayload(['is_flexible' => false]))->assertSessionHasNoErrors();

    $entry = Activity::query()->where('subject_type', $shift->getMorphClass())->where('subject_id', $shift->id)->latest('id')->firstOrFail();
    expect($shift->fresh()->is_flexible)->toBeFalse()
        ->and($entry->properties['old']['is_flexible'])->toBeTrue()
        ->and($entry->properties['attributes']['is_flexible'])->toBeFalse();
});

it('keeps a shift normal when the flag is left out, and refuses a non-boolean', function () {
    $admin = userWithRole('admin');

    $this->actingAs($admin)->post('/attendance/shifts', array_diff_key(flexPayload(), ['is_flexible' => true]))->assertSessionHasNoErrors();
    expect(Shift::query()->where('name', 'Remote')->value('is_flexible'))->toBeFalsy();

    $this->actingAs($admin)->post('/attendance/shifts', flexPayload(['name' => 'Other', 'is_flexible' => 'maybe']))
        ->assertSessionHasErrors('is_flexible');
});

it('decides a flexible day without lateness and snapshots the flag', function () {
    $shift = Shift::factory()->create(['is_flexible' => true]);
    $e = Employee::factory()->create(['joining_date' => '2026-01-01', 'shift_id' => $shift->id]);
    punch($e, '2026-11-23 12:00:00');
    punch($e, '2026-11-23 20:30:00');

    app(AttendanceRebuilder::class)->rebuild($e, '2026-11-23');

    // 510 worked of 540: 30 short.
    expect(flexRow($e, '2026-11-23')->only(['status', 'late_minutes', 'early_minutes', 'worked_minutes', 'overtime_minutes']))
        ->toBe(['status' => 'present', 'late_minutes' => 0, 'early_minutes' => 30, 'worked_minutes' => 510, 'overtime_minutes' => 0])
        ->and(flexRow($e, '2026-11-23')->shift_rules)->toMatchArray(['is_flexible' => true]);
});

it('decides a closed day with an old snapshot (no is_flexible key) as a normal shift', function () {
    Settings::set('attendance', ['full_shift_not_late' => false]);
    $shift = Shift::factory()->create(['is_flexible' => true]);
    $e = Employee::factory()->create(['joining_date' => '2026-01-01', 'shift_id' => $shift->id]);
    punch($e, '2026-11-23 12:00:00');
    punch($e, '2026-11-23 21:00:00');
    $rebuilder = app(AttendanceRebuilder::class);
    $rebuilder->closeDay('2026-11-23');

    $row = flexRow($e, '2026-11-23');
    $old = array_diff_key($row->shift_rules, ['is_flexible' => true]);
    DB::table('attendances')->where('id', $row->id)->update(['shift_rules' => json_encode($old), 'needs_rebuild' => true]);
    $rebuilder->rebuildPending();

    expect(flexRow($e, '2026-11-23')->only(['status', 'late_minutes']))->toBe(['status' => 'late', 'late_minutes' => 180])
        ->and(flexRow($e, '2026-11-23')->shift_rules)->toMatchArray(['is_flexible' => false]);
});

it('applies the flexible rules to a manual correction', function () {
    $shift = Shift::factory()->create(['is_flexible' => true]);
    $e = Employee::factory()->create(['joining_date' => '2026-01-01', 'shift_id' => $shift->id]);

    $this->actingAs(userWithRole('hr'))->put("/attendance/daily/{$e->id}/2026-11-23", [
        'clock_in' => '13:00', 'clock_out' => '22:00', 'status' => null, 'reason' => 'Worked from home',
    ])->assertSessionHasNoErrors();

    expect(flexRow($e, '2026-11-23')->only(['status', 'late_minutes', 'early_minutes', 'is_manual']))
        ->toBe(['status' => 'present', 'late_minutes' => 0, 'early_minutes' => 0, 'is_manual' => true]);
});
