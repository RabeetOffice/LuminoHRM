<?php

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;

/*
| The 2026_12_05_100100 data migration: Production's team heads report to the Head of Production (LUM-039); their team
| members report to the head and ALSO to LUM-039 (second manager); everyone else in Production reports to LUM-039.
*/

function pthApply(): void
{
    (require database_path('migrations/2026_12_05_100100_production_team_heads_and_second_managers.php'))->apply();
}

/** A Production employee with this code and designation (created in Production when missing). */
function pthPerson(string $code, string $designation = 'Production Staff', array $extra = []): Employee
{
    $dept = Department::query()->firstOrCreate(['name' => 'Production']);
    $des = Designation::query()->firstOrCreate(['department_id' => $dept->id, 'name' => $designation]);

    return Employee::factory()->create(['employee_code' => $code, 'department_id' => $dept->id, 'designation_id' => $des->id] + $extra);
}

/** @return array{0: string, 1: string|null, 2: string|null} designation, manager code, second manager code */
function pthLines(string $code): array
{
    $e = Employee::query()->with(['designation', 'manager', 'secondManager'])->where('employee_code', $code)->firstOrFail();

    return [$e->designation->name, $e->manager?->employee_code, $e->secondManager?->employee_code];
}

beforeEach(function () {
    $boss = pthPerson('LUM-039', 'Head of Production'); // Usman
    pthPerson('LUM-045', 'Head of Development', ['manager_id' => $boss->id]); // Rabeet
    pthPerson('LUM-041', 'Head of Content Writing', ['manager_id' => $boss->id]); // Soonhan
    pthPerson('LUM-027', 'Video Editor', ['manager_id' => $boss->id]); // Suhaib
    pthPerson('LUM-074', 'Sr. Designer', ['manager_id' => $boss->id]); // Dua
    pthPerson('LUM-038', 'Sr. Developer');
    pthPerson('LUM-029', 'Video Editor', ['manager_id' => $boss->id]);
    pthPerson('LUM-062', 'Video Editor');
    pthPerson('LUM-068', 'Junior Video Editor');
    pthPerson('LUM-058', 'Designer');
    pthPerson('LUM-077', 'Designer');
    pthPerson('LUM-008', 'Content Writer');
    pthPerson('LUM-018', 'Content Writer');
    pthPerson('LUM-085', 'Content Writer');
    pthPerson('LUM-026', 'Social Media Marketing', ['second_manager_id' => $boss->id]); // not in a team
    pthPerson('LUM-059', 'SEO');
    // Someone in another department is left alone.
    $uk = Department::query()->create(['name' => 'UK']);
    Employee::factory()->create(['employee_code' => 'LUM-003', 'department_id' => $uk->id, 'designation_id' => Designation::query()->create(['department_id' => $uk->id, 'name' => 'Head of Sales'])->id]);
});

it('makes the team heads report to the Head of Production', function () {
    pthApply();

    expect(pthLines('LUM-039'))->toBe(['Head of Production', null, null])
        ->and(pthLines('LUM-045'))->toBe(['Head of Development', 'LUM-039', null])
        ->and(pthLines('LUM-027'))->toBe(['Head of Video Editing', 'LUM-039', null])
        ->and(pthLines('LUM-074'))->toBe(['Head of Design', 'LUM-039', null])
        ->and(pthLines('LUM-041'))->toBe(['Head of Content Writing', 'LUM-039', null])
        ->and(Designation::query()->where('name', 'Head of Video Editing')->count())->toBe(1)
        ->and(Designation::query()->where('name', 'Head of Design')->sole()->department->name)->toBe('Production');
});

it('puts team members under their head, with the Head of Production as second manager', function () {
    pthApply();

    expect(pthLines('LUM-038'))->toBe(['Sr. Developer', 'LUM-045', 'LUM-039']);

    foreach (['LUM-029', 'LUM-062', 'LUM-068'] as $code) {
        expect(array_slice(pthLines($code), 1))->toBe(['LUM-027', 'LUM-039']);
    }
    foreach (['LUM-058', 'LUM-077'] as $code) {
        expect(array_slice(pthLines($code), 1))->toBe(['LUM-074', 'LUM-039']);
    }
    foreach (['LUM-008', 'LUM-018', 'LUM-085'] as $code) {
        expect(array_slice(pthLines($code), 1))->toBe(['LUM-041', 'LUM-039']);
    }
});

it('puts everyone else in Production under the Head of Production alone, and leaves other departments', function () {
    pthApply();

    expect(pthLines('LUM-026'))->toBe(['Social Media Marketing', 'LUM-039', null])
        ->and(pthLines('LUM-059'))->toBe(['SEO', 'LUM-039', null])
        ->and(pthLines('LUM-003'))->toBe(['Head of Sales', null, null]);
});

it('changes nothing when run again, and skips codes that do not exist', function () {
    Employee::query()->where('employee_code', 'LUM-062')->delete();

    pthApply();
    $after = Employee::query()->orderBy('id')->get(['id', 'designation_id', 'manager_id', 'second_manager_id', 'updated_at'])->toArray();
    $designations = Designation::query()->count();

    $this->travel(1)->hours();
    pthApply();

    expect(Employee::query()->orderBy('id')->get(['id', 'designation_id', 'manager_id', 'second_manager_id', 'updated_at'])->toArray())->toBe($after)
        ->and(Designation::query()->count())->toBe($designations);
});

it('does nothing without the Head of Production', function () {
    Employee::query()->where('manager_id', '!=', null)->update(['manager_id' => null]);
    Employee::query()->update(['second_manager_id' => null]);
    Employee::query()->where('employee_code', 'LUM-039')->delete();

    pthApply();

    expect(Employee::query()->whereNotNull('manager_id')->orWhereNotNull('second_manager_id')->count())->toBe(0);
});

it('does nothing in the test runner\'s migrations (the tests call apply())', function () {
    (require database_path('migrations/2026_12_05_100100_production_team_heads_and_second_managers.php'))->up();

    expect(pthLines('LUM-038'))->toBe(['Sr. Developer', null, null]);
});
