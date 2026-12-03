<?php

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Shift;

/*
| The 2026_12_04_110000 data migration: the company's departments, designations, shifts and managers from the team
| sheet, starting from the layout the 1.3.0 seed and the staff import left (sales departments with old names,
| Production with sub-departments, "Production Staff").
*/

function restructure(): void
{
    (require database_path('migrations/2026_12_04_110000_restructure_company_teams.php'))->apply();
}

function seedCompany(): void
{
    (require database_path('migrations/2026_12_03_100100_seed_company_departments.php'))->apply();
}

function staff(string $code, string $department, string $designation, array $extra = []): Employee
{
    $dept = Department::query()->where('name', $department)->firstOrFail();
    $des = Designation::query()->where('department_id', $dept->id)->where('name', $designation)->firstOrFail();

    return Employee::factory()->create(['employee_code' => $code, 'department_id' => $dept->id, 'designation_id' => $des->id] + $extra);
}

function placed(string $code): array
{
    $e = Employee::query()->with(['department', 'designation', 'shift', 'manager'])->where('employee_code', $code)->firstOrFail();

    return [$e->department->name, $e->designation->name, $e->shift?->name, $e->manager?->employee_code, (bool) $e->portal_punch];
}

beforeEach(function () {
    seedCompany();

    staff('LUM-039', 'Production', 'Production Staff'); // Usman
    staff('LUM-045', 'Development', 'Sr. Developer'); // Rabeet
    staff('LUM-038', 'Production', 'Production Staff'); // Umair
    staff('LUM-041', 'Production', 'Production Staff'); // Soonhan
    staff('LUM-008', 'Production', 'Production Staff'); // Nabeeha
    staff('LUM-026', 'Production', 'Production Staff'); // Moiz Imran
    staff('LUM-067', 'Production', 'Production Staff'); // Gulshi
    staff('LUM-029', 'Video Editing', 'Video Editor');
    staff('LUM-003', 'UK Sales', 'Unit Head UK Sales'); // Mahad
    staff('LUM-094', 'UK Sales', 'Sales Executive');
    staff('LUM-079', 'UK & Ireland Sales', 'Upseller');
    staff('LUM-076', 'Australia Sales', 'Sr. President Sales'); // Aamir
    staff('LUM-100', 'Australia Sales', 'Sales Executive');
    staff('LUM-010', 'HR', 'HR');
    staff('LUM-999', 'Design', 'Designer'); // not in the sheet: moves with its sub-department
});

it('renames the sales departments and folds the sub-departments into Production', function () {
    restructure();

    expect(Department::query()->whereNull('parent_id')->pluck('name')->sort()->values()->all())
        ->toBe(['Australia', 'HR', 'IT', 'Ireland', 'Production', 'UK'])
        ->and(Department::query()->whereNotNull('parent_id')->count())->toBe(0)
        ->and(placed('LUM-999'))->toBe(['Production', 'Designer', null, null, false]);
});

it('places everyone with their designation, shift and manager', function () {
    restructure();

    expect(placed('LUM-039'))->toBe(['Production', 'Head of Production', 'Production', null, false])
        ->and(placed('LUM-045'))->toBe(['Production', 'Head of Development', 'Production', 'LUM-039', false])
        ->and(placed('LUM-038'))->toBe(['Production', 'Sr. Developer', 'Production', 'LUM-045', false])
        ->and(placed('LUM-041'))->toBe(['Production', 'Head of Content Writing', 'Production', 'LUM-039', false])
        ->and(placed('LUM-008'))->toBe(['Production', 'Content Writer', 'Production', 'LUM-041', false])
        ->and(placed('LUM-026'))->toBe(['Production', 'Social Media Marketing', 'Moiz Imran (9 AM - 5:30 PM)', 'LUM-039', false])
        ->and(placed('LUM-067'))->toBe(['Production', 'Social Media Marketing', 'Work from home (flexible 9 hours)', 'LUM-039', true])
        ->and(placed('LUM-029'))->toBe(['Production', 'Video Editor', 'Production', 'LUM-039', false])
        ->and(placed('LUM-003'))->toBe(['UK', 'Head of Sales', 'UK & Ireland', null, false])
        ->and(placed('LUM-094'))->toBe(['UK', 'Junior Front Sales', 'UK & Ireland', 'LUM-003', false])
        ->and(placed('LUM-079'))->toBe(['Ireland', 'Upseller', 'UK & Ireland', null, false])
        ->and(placed('LUM-076'))->toBe(['Australia', 'Head of Sales', 'Australia', null, false])
        ->and(placed('LUM-100'))->toBe(['Australia', 'Junior Front Sales', 'Australia', 'LUM-076', false])
        ->and(placed('LUM-010'))->toBe(['HR', 'HR', 'Production', null, false]);
});

it('creates the shifts, with the work-from-home one flexible', function () {
    restructure();

    $shifts = Shift::query()->where('is_default', false)->orderBy('name')->get()
        ->map(fn (Shift $s) => [$s->name, substr($s->start_time, 0, 5), substr($s->end_time, 0, 5), (bool) $s->is_flexible])->all();

    expect($shifts)->toBe([
        ['Australia', '04:00', '15:00', false],
        ['Moiz Imran (9 AM - 5:30 PM)', '09:00', '17:30', false],
        ['Production', '10:00', '19:00', false],
        ['UK & Ireland', '13:00', '22:00', false],
        ['Work from home (flexible 9 hours)', '09:00', '18:00', true],
    ]);
});

it('offers the full designation set and drops the old unused ones', function () {
    restructure();

    $production = Department::query()->where('name', 'Production')->value('id');
    $uk = Department::query()->where('name', 'UK')->value('id');
    $names = fn (int $id) => Designation::query()->where('department_id', $id)->pluck('name')->all();

    expect($names($production))->toContain('Junior Developer', 'Sr. Designer', 'Head of SEO', 'Publisher', 'Head of Publishing')
        ->not->toContain('Production Staff')
        ->and($names($uk))->toContain('Front Sales', 'Sr. Upseller', 'Junior Project Manager', 'Vice President', 'Head of Sales')
        ->not->toContain('Front Seller', 'Unit Head UK Sales');
});

it('changes nothing when run again and never switches the portal flag off', function () {
    restructure();
    Employee::query()->where('employee_code', 'LUM-094')->update(['portal_punch' => true]);
    $before = [Department::query()->count(), Designation::query()->count(), Shift::query()->count()];

    restructure();

    expect([Department::query()->count(), Designation::query()->count(), Shift::query()->count()])->toBe($before)
        ->and(placed('LUM-094')[4])->toBeTrue();
});
