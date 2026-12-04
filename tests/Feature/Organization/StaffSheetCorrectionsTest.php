<?php

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/*
| The 2026_12_07_100200 data migration: the owner's corrections to the HR staff sheet (new people without a company
| email, Ireland Publishing House, Ujala inactive, Javeria's login email removed, Rida's IBAN cleared, Mahad's joining
| date, Noor Ullah's car, Sami deleted). Personal details come in as an array, as in StaffSheetTest.
*/

function correctionsMigration(): object
{
    return require database_path('migrations/2026_12_07_100200_apply_staff_sheet_corrections.php');
}

function correctionsPerson(string $code, array $extra = []): Employee
{
    $dept = Department::query()->firstOrCreate(['name' => 'Production']);
    $des = Designation::query()->firstOrCreate(['department_id' => $dept->id, 'name' => 'Head of Production']);

    return Employee::factory()->create(['employee_code' => $code, 'department_id' => $dept->id, 'designation_id' => $des->id] + $extra);
}

beforeEach(function () {
    userWithRole('admin');
    correctionsPerson('LUM-039');
    correctionsPerson('LUM-041');
    correctionsPerson('LUM-003', ['joining_date' => '2026-12-01']);
    correctionsPerson('LUM-088');
});

it('adds the missing people, with a login only for those with a company email', function () {
    $report = correctionsMigration()->apply([
        'LUM-031' => ['name' => 'Abdul Moeed Khan', 'joining_date' => '2026-01-10'],
        'LUM-099' => ['name' => 'Haroon Shahzad', 'joining_date' => '2026-10-01'],
        'LUM-105' => ['name' => 'Hira Hussain', 'joining_date' => '2026-11-02'],
    ]);

    $line = fn (string $code) => Employee::query()->with(['department', 'designation', 'manager', 'user'])->where('employee_code', $code)->sole();

    expect($line('LUM-031')->department->name)->toBe('Ireland Publishing House')
        ->and($line('LUM-031')->email)->toBe('arlo.morris@irelandpublishinghouse.ie')
        ->and($line('LUM-031')->user)->not->toBeNull()
        ->and($line('LUM-031')->device_user_id)->toBe('31')
        ->and($line('LUM-099')->manager->employee_code)->toBe('LUM-031')
        ->and($line('LUM-099')->email)->toBeNull()
        ->and($line('LUM-099')->user)->toBeNull()
        ->and($line('LUM-105')->designation->name)->toBe('Content Writer')
        ->and($line('LUM-105')->manager->employee_code)->toBe('LUM-041')
        ->and($line('LUM-105')->joining_date->format('Y-m-d'))->toBe('2026-11-02')
        ->and(Department::query()->where('name', 'Ireland Publishing House')->value('head_employee_id'))->toBe($line('LUM-031')->id)
        ->and($report['added'])->toContain('LUM-031', 'LUM-099 (no company email yet)')
        ->and($report['not_added_no_details'])->toContain('LUM-005');
});

it('applies the corrections to the people already here', function () {
    $ujala = correctionsPerson('LUM-071', ['status' => 'probation']);
    $ujalaLogin = User::factory()->create(['employee_id' => $ujala->id, 'is_active' => true]);
    $javeria = correctionsPerson('LUM-081', ['email' => 'old@example.com']);
    $javeriaLogin = User::factory()->create(['email' => 'old@example.com', 'employee_id' => $javeria->id, 'is_active' => true]);
    $rida = correctionsPerson('LUM-085');
    DB::table('employee_bank_accounts')->insert(['employee_id' => $rida->id, 'iban' => 'PK00TEST0000000000000001', 'created_at' => now(), 'updated_at' => now()]);
    $noor = correctionsPerson('LUM-096');
    $sami = correctionsPerson('LUM-100', ['status' => 'terminated']);

    $report = correctionsMigration()->apply([]);

    expect($ujala->refresh()->status)->toBe('inactive')
        ->and($ujalaLogin->refresh()->is_active)->toBeFalse()
        ->and($javeria->refresh()->email)->toBeNull()
        ->and($javeriaLogin->refresh()->employee_id)->toBeNull()
        ->and($javeriaLogin->is_active)->toBeFalse()
        ->and(DB::table('employee_bank_accounts')->where('employee_id', $rida->id)->value('iban'))->toBeNull()
        ->and(Employee::query()->where('employee_code', 'LUM-003')->sole()->joining_date->format('Y-m-d'))->toBe('2025-07-17')
        ->and(DB::table('asset_assignments')->where('employee_id', $noor->id)->whereNull('returned_on')->exists())->toBeTrue()
        ->and(Employee::query()->whereKey($sami->id)->exists())->toBeFalse()
        ->and($report['deleted'])->toBe(['LUM-100'])
        ->and(User::query()->where('email', 'charagh@luminodigital.co')->sole()->hasRole('admin'))->toBeTrue()
        ->and(User::query()->where('email', 'charagh@luminodigital.co')->value('employee_id'))->toBeNull();
});

it('changes nothing new on a second run', function () {
    correctionsPerson('LUM-096');
    $m = correctionsMigration();
    $m->apply(['LUM-105' => ['name' => 'Hira Hussain', 'joining_date' => '2026-11-02']]);
    $before = [Employee::query()->count(), DB::table('assets')->count(), Employee::query()->pluck('updated_at', 'id')->all()];

    $this->travel(1)->minutes();
    $m->apply(['LUM-105' => ['name' => 'Hira Hussain', 'joining_date' => '2026-11-02']]);

    expect([Employee::query()->count(), DB::table('assets')->count(), Employee::query()->pluck('updated_at', 'id')->all()])->toEqual($before);
});
