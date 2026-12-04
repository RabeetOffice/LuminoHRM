<?php

use App\Actions\Growth\IncrementDecisions;
use App\Models\Employee;
use App\Models\SalaryIncrement;
use App\Models\SalaryProfile;
use App\Support\EmployeeAccess;
use App\Support\Growth\IncrementRoster;
use Carbon\CarbonImmutable;

/*
| Increments and people who have left: no list, card or decision for them, and an increment row (history, restrict
| foreign key) refuses the employee delete with a message instead of a database error.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-12-04 11:00:00', 'Asia/Karachi'));
});

function ilPerson(array $attrs = []): Employee
{
    return Employee::factory()->create(array_merge(['joining_date' => '2025-03-10', 'status' => 'active'], $attrs));
}

it('leaves people past their last working day off the roster and the dashboard card', function () {
    ilPerson(['first_name' => 'Working', 'next_increment_month' => '2026-12']);
    ilPerson(['first_name' => 'Gone', 'next_increment_month' => '2026-12', 'last_working_day' => '2026-11-20']);
    ilPerson(['first_name' => 'Lastday', 'next_increment_month' => '2026-12', 'last_working_day' => '2026-12-04']);

    $names = fn (array $rows) => array_map(fn ($r) => $r['employee']->first_name, $rows);

    expect($names(IncrementRoster::people('2026-12-04')))->toBe(['Lastday', 'Working'])
        ->and(array_map(fn ($p) => explode(' ', $p['name'])[0], IncrementRoster::dashboard('2026-12-04')['people']))->toBe(['Lastday', 'Working']);
});

it('refuses to propose, approve or skip an increment for someone who has left, but lets a proposal be rejected', function () {
    $e = ilPerson();
    salaryProfile($e, 60000, from: '2025-03-10');
    $p = app(IncrementDecisions::class)->propose(userWithRole('hr'), $e, [
        'rating' => 4, 'strengths' => null, 'improvements' => null, 'new_basic' => 6_600_000, 'effective_month' => '2027-03', 'sales_achieved' => null,
    ]);
    $e->forceFill(['status' => 'resigned', 'last_working_day' => '2026-11-30'])->save();
    $admin = userWithRole('admin');

    $this->actingAs($admin)->post("/growth/increments/proposals/{$p->id}/approve")->assertSessionHasErrors('increment');
    $this->actingAs($admin)->post("/growth/increments/{$e->id}/skip", ['reason' => 'Left'])->assertSessionHasErrors('reason');

    expect($p->refresh()->status)->toBe('pending')
        ->and(SalaryProfile::query()->where('employee_id', $e->id)->count())->toBe(1);

    $this->actingAs($admin)->post("/growth/increments/proposals/{$p->id}/reject", ['reason' => 'Left the company'])->assertRedirect();
    expect($p->refresh()->status)->toBe('rejected');

    $this->actingAs($admin)->post("/growth/increments/{$e->id}", ['new_basic' => 66000, 'effective_month' => '2027-03'])
        ->assertSessionHasErrors('increment');
    expect(SalaryIncrement::query()->where('employee_id', $e->id)->count())->toBe(1);
});

it('refuses to delete an employee with an increment decision, with the payroll message instead of a 500', function () {
    $admin = userWithRole('admin');
    $e = ilPerson(['next_increment_month' => '2026-12']);
    // A skipped cycle needs no salary profile, so it can be the only payroll row.
    app(IncrementDecisions::class)->skip($admin, $e, 'On long leave');

    expect((new EmployeeAccess($admin))->deleteBlockers($e))->toBe([EmployeeAccess::PAYROLL_MESSAGE]);

    $this->actingAs($admin)->delete("/employees/{$e->id}")->assertSessionHas('error', EmployeeAccess::PAYROLL_MESSAGE);
    expect(Employee::query()->find($e->id))->not->toBeNull();
});
