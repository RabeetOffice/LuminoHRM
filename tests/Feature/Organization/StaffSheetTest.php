<?php

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Kpi;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
| The 2026_12_06_100100 data migration: HR's staff sheet of 2026-12-04 (departments, designations with job
| descriptions, reporting lines, personal details, salary profiles, leavers). The personal details come in as an array
| here; on the server they come from a private storage file.
*/

function sheetMigration(): object
{
    return require database_path('migrations/2026_12_06_100100_apply_staff_sheet.php');
}

function sheetPerson(string $code, string $department, string $designation, array $extra = []): Employee
{
    $dept = Department::query()->firstOrCreate(['name' => $department]);
    $des = Designation::query()->firstOrCreate(['department_id' => $dept->id, 'name' => $designation]);

    return Employee::factory()->create(['employee_code' => $code, 'department_id' => $dept->id, 'designation_id' => $des->id] + $extra);
}

beforeEach(function () {
    $usman = sheetPerson('LUM-039', 'Production', 'Head of Production');
    sheetPerson('LUM-041', 'Production', 'Head of Content Writing', ['manager_id' => $usman->id]);
    sheetPerson('LUM-008', 'Production', 'Content Writer');
    sheetPerson('LUM-003', 'UK', 'Head of Sales');
    sheetPerson('LUM-035', 'UK', 'Upseller', ['last_name' => 'Hassan']);
    sheetPerson('LUM-079', 'Ireland', 'Upseller');
    sheetPerson('LUM-055', 'UK', 'Front Sales', ['status' => 'active']);
    sheetPerson('LUM-101', 'Australia', 'Junior Front Sales', ['first_name' => 'Fabiha', 'last_name' => '-', 'status' => 'active']);
});

it('builds the departments and designations with job descriptions, and removes the unused ones', function () {
    $kpiHeld = Designation::query()->create(['department_id' => Department::query()->where('name', 'UK')->value('id'), 'name' => 'Old Title']);
    Kpi::query()->create(['name' => 'Calls', 'weight' => 50, 'designation_id' => $kpiHeld->id]);

    sheetMigration()->apply([]);

    $production = Department::query()->where('name', 'Production')->sole();
    $sales = Department::query()->where('name', 'Sales')->sole();

    expect(Department::query()->where('name', 'Content')->value('parent_id'))->toBe($production->id)
        ->and(Department::query()->where('name', 'UK Publishing House')->value('parent_id'))->toBe($sales->id)
        ->and(Department::query()->where('name', 'Northern Star Press')->value('parent_id'))->toBe($sales->id)
        ->and(Department::query()->whereIn('name', ['UK', 'Ireland'])->exists())->toBeFalse()
        ->and(Designation::query()->where('name', 'Head of Sales')->exists())->toBeFalse()
        ->and(Designation::query()->where('name', 'Old Title')->exists())->toBeTrue() // a KPI still uses it
        ->and(Designation::query()->where('name', 'SEO Lead')->value('job_description'))->toContain('SEO')
        ->and(Designation::query()->whereNull('job_description')->pluck('name')->all())->toBe(['Old Title']);
});

it('places people with their reporting lines and keeps the login email', function () {
    $email = Employee::query()->where('employee_code', 'LUM-008')->value('email');

    $report = sheetMigration()->apply([]);

    $line = fn (string $code) => Employee::query()->with(['department', 'designation', 'manager', 'secondManager'])->where('employee_code', $code)->sole();

    expect($line('LUM-008')->designation->name)->toBe('Head of Writing')
        ->and($line('LUM-008')->department->name)->toBe('Content')
        ->and($line('LUM-008')->manager->employee_code)->toBe('LUM-041')
        ->and($line('LUM-008')->secondManager->employee_code)->toBe('LUM-039')
        ->and($line('LUM-008')->email)->toBe($email)
        ->and($line('LUM-035')->department->name)->toBe('UK Publishing House')
        ->and($line('LUM-035')->manager->employee_code)->toBe('LUM-003')
        ->and($line('LUM-079')->designation->name)->toBe('AVP - Upsell')
        ->and($report['not_in_hrm'])->toContain('LUM-005');
});

it('saves personal details and the salary profile, never clearing with blanks', function () {
    Employee::query()->where('employee_code', 'LUM-035')->update(['phone' => '0300-0000000']);

    sheetMigration()->apply([
        'LUM-035' => [
            'name' => 'Test Person', 'personal_email' => 'rafay@example.com', 'phone' => null, 'cnic' => '1234512345671',
            'iban' => 'PK00TEST0000000000000001', 'joining_date' => '2026-01-19', 'next_increment_month' => '2026-09',
            'sales_target' => 10000, 'sales_target_currency' => 'GBP', 'sales_target_note' => null,
            'salary' => ['basic' => 200000, 'allowances' => [['Allowance', 70000]], 'type' => 'net', 'note' => null],
        ],
    ]);

    $e = Employee::query()->where('employee_code', 'LUM-035')->sole();
    $profile = DB::table('salary_profiles')->where('employee_id', $e->id)->sole();

    expect($e->personal_email)->toBe('rafay@example.com')
        ->and($e->phone)->toBe('0300-0000000')
        ->and($e->cnic)->toBe('1234512345671')
        ->and($e->sales_target)->toBe(10000)
        ->and($e->bankAccount->iban)->toBe('PK00TEST0000000000000001')
        ->and($e->joining_date->format('Y-m-d'))->toBe('2026-01-19')
        ->and($profile->effective_from)->toStartWith('2026-12-01')
        ->and((int) $profile->basic)->toBe(20000000)
        ->and((int) DB::table('salary_components')->where('salary_profile_id', $profile->id)->value('amount'))->toBe(7000000);
});

it('terminates the leavers, disables their login and fills a one-word name', function () {
    $fabiha = Employee::query()->where('employee_code', 'LUM-101')->sole();
    $account = User::factory()->create(['employee_id' => $fabiha->id, 'is_active' => true]);

    $report = sheetMigration()->apply(['LUM-101' => ['name' => 'Fabiha Ayela']]);

    $fabiha->refresh();
    expect($fabiha->status)->toBe('terminated')
        ->and($fabiha->last_name)->toBe('Ayela')
        ->and($fabiha->designation->name)->toBe('Sales Development Representative (SDR)')
        ->and($account->refresh()->is_active)->toBeFalse()
        ->and($report['terminated'])->toContain('LUM-101', 'LUM-055');
});

it('changes nothing on a second run', function () {
    $m = sheetMigration();
    $m->apply([]);
    $before = [Department::query()->count(), Designation::query()->count(), Employee::query()->pluck('updated_at', 'id')->all()];

    $this->travel(1)->minutes();
    $m->apply([]);

    expect([Department::query()->count(), Designation::query()->count(), Employee::query()->pluck('updated_at', 'id')->all()])->toEqual($before);
});
