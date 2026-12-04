<?php

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Support\PayrollLock;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;

/*
| "Edit as sheet" (EmployeeSheetController, SheetUpdateEmployees): the changed cells of many people saved in one
| request, all or nothing, with the single edit's rules and refusals reported per cell.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-12-04 14:00:00', 'Asia/Karachi'));
    Settings::set('attendance', ['start_date' => '2026-01-01']);
    Mail::fake();
});

/** @return list<Employee> */
function sheetPeople(int $count = 3): array
{
    $department = Department::factory()->create();
    $designation = Designation::factory()->create(['department_id' => $department->id]);

    return array_map(
        fn () => Employee::factory()->create(['department_id' => $department->id, 'designation_id' => $designation->id, 'joining_date' => '2026-01-01', 'phone' => '0300-0000000']),
        range(1, $count),
    );
}

it('is refused to an employee and a manager', function (string $role) {
    [$a] = sheetPeople(1);
    $user = userWithRole($role);

    $this->actingAs($user)->postJson(route('employees.sheet.update'), ['edits' => [$a->id => ['phone' => '111']]])->assertForbidden();
    $this->actingAs($user)->get(route('employees.sheet'))->assertForbidden();

    expect($a->fresh()->phone)->toBe('0300-0000000');
})->with(['employee', 'manager']);

it('opens for the ticked people, or for the list filters', function () {
    [$a, $b, $c] = sheetPeople();
    $other = Employee::factory()->create();
    $hr = userWithRole('hr');

    $ticked = $this->actingAs($hr)->get(route('employees.sheet', ['ids' => "{$a->id},{$c->id}"]))->assertOk();
    $props = $ticked->viewData('page')['props'];

    expect(collect($props['rows'])->pluck('id')->sort()->values()->all())->toBe([$a->id, $c->id])
        ->and($props['fields'])->toContain('designation_id', 'cnic', 'sales_target');

    $filtered = $this->actingAs($hr)->get(route('employees.sheet', ['department_id' => $a->department_id]))->assertOk();
    $ids = collect($filtered->viewData('page')['props']['rows'])->pluck('id')->all();

    expect($ids)->toContain($a->id, $b->id, $c->id)->not->toContain($other->id);
});

it('saves the changed cells of several people in one request and audits each person', function () {
    [$a, $b, $c] = sheetPeople();
    $manager = Employee::factory()->create();

    $this->actingAs($hr = userWithRole('hr'))->postJson(route('employees.sheet.update'), ['edits' => [
        $a->id => ['phone' => '0311-1111111', 'manager_id' => $manager->id, 'sales_target' => 5000, 'sales_target_currency' => 'usd'],
        $b->id => ['cnic' => '35202-1234567-1', 'portal_punch' => true, 'next_increment_month' => '2027-03'],
        $c->id => ['phone' => '0300-0000000'], // the stored value: no change
    ]])->assertOk()->assertJsonPath('data.changed', 2);

    expect($a->fresh()->only(['phone', 'manager_id', 'sales_target', 'sales_target_currency']))
        ->toBe(['phone' => '0311-1111111', 'manager_id' => $manager->id, 'sales_target' => 5000, 'sales_target_currency' => 'USD'])
        ->and($b->fresh()->cnic)->toBe('3520212345671')
        ->and($b->fresh()->portal_punch)->toBeTrue()
        ->and($b->fresh()->next_increment_month)->toBe('2027-03');

    $entries = Activity::query()->where('description', 'Employee updated')->whereIn('subject_id', [$a->id, $b->id, $c->id])->get();

    expect($entries)->toHaveCount(2)
        ->and($entries->pluck('subject_id')->sort()->values()->all())->toBe([$a->id, $b->id]);
});

it('changes the department and designation together, and the designation must belong to the department', function () {
    [$a] = sheetPeople(1);
    $production = Department::factory()->create();
    $lead = Designation::factory()->create(['department_id' => $production->id]);

    $this->actingAs(userWithRole('hr'))->postJson(route('employees.sheet.update'), ['edits' => [
        $a->id => ['department_id' => $production->id],
    ]])->assertUnprocessable()->assertJsonValidationErrors(["edits.{$a->id}.department_id"]);

    $this->actingAs(userWithRole('hr'))->postJson(route('employees.sheet.update'), ['edits' => [
        $a->id => ['department_id' => $production->id, 'designation_id' => $lead->id],
    ]])->assertOk();

    expect($a->fresh()->designation_id)->toBe($lead->id);
});

it('refuses the whole run when one person is invalid, naming the cell, and saves nobody', function () {
    [$a, $b, $c] = sheetPeople();
    $taken = Employee::factory()->create(['cnic' => '3520299999999']);

    $response = $this->actingAs(userWithRole('hr'))->postJson(route('employees.sheet.update'), ['edits' => [
        $a->id => ['phone' => '0399-9999999'],
        $b->id => ['cnic' => '3520299999999', 'father_name' => 'Ahmed Khan'],
        $c->id => ['probation_end_date' => '2025-01-01', 'sales_target' => -5],
    ]])->assertUnprocessable();

    $response->assertJsonValidationErrors(["edits.{$b->id}.cnic", "edits.{$c->id}.probation_end_date", "edits.{$c->id}.sales_target"]);

    expect($response->json('errors'))->not->toHaveKey("edits.{$a->id}.phone")
        ->and($a->fresh()->phone)->toBe('0300-0000000')
        ->and($b->fresh()->father_name)->not->toBe('Ahmed Khan')
        ->and(Activity::query()->where('description', 'Employee updated')->count())->toBe(0)
        ->and($taken->fresh()->cnic)->toBe('3520299999999');
});

it('refuses the same new CNIC typed on two rows per cell, not with a server error', function () {
    [$a, $b, $c] = sheetPeople();

    $response = $this->actingAs(userWithRole('hr'))->postJson(route('employees.sheet.update'), ['edits' => [
        $a->id => ['cnic' => '35202-7777777-1'],
        $b->id => ['cnic' => '3520277777771'],
        $c->id => ['phone' => '0399-9999999'],
    ]])->assertUnprocessable();

    $response->assertJsonValidationErrors(["edits.{$a->id}.cnic", "edits.{$b->id}.cnic"]);

    expect($response->json('errors'))->not->toHaveKey("edits.{$c->id}.phone")
        ->and($a->fresh()->cnic)->not->toBe('3520277777771')
        ->and($b->fresh()->cnic)->not->toBe('3520277777771')
        ->and($c->fresh()->phone)->toBe('0300-0000000');
});

it('rolls back people already written when a later person is refused by the writer', function () {
    // Two people made to report to each other in one run: each is fine against the stored lines, the second closes the loop.
    [$a, $b] = sheetPeople(2);

    $response = $this->actingAs(userWithRole('hr'))->postJson(route('employees.sheet.update'), ['edits' => [
        $a->id => ['manager_id' => $b->id, 'phone' => '0322-2222222'],
        $b->id => ['manager_id' => $a->id],
    ]])->assertUnprocessable();

    expect(array_keys($response->json('errors')))->toBe(["edits.{$b->id}.manager_id"])
        ->and($a->fresh()->manager_id)->toBeNull()
        ->and($a->fresh()->phone)->toBe('0300-0000000');
});

it('refuses a manager loop and a person reporting to themselves, per cell', function () {
    [$a, $b] = sheetPeople(2);
    $b->update(['manager_id' => $a->id]);

    $response = $this->actingAs(userWithRole('hr'))->postJson(route('employees.sheet.update'), ['edits' => [
        $a->id => ['manager_id' => $b->id],
    ]])->assertUnprocessable()->assertJsonValidationErrors(["edits.{$a->id}.manager_id"]);

    expect($response->json('errors')["edits.{$a->id}.manager_id"][0])->toContain('loop');

    $this->actingAs(userWithRole('hr'))->postJson(route('employees.sheet.update'), ['edits' => [
        $a->id => ['manager_id' => $a->id],
    ]])->assertUnprocessable()->assertJsonValidationErrors(["edits.{$a->id}.manager_id"]);
});

it('respects the payroll lock on the joining date and saves nobody then', function () {
    payrollRun('2026-11', 'approved');
    [$a, $b] = sheetPeople(2);
    $a->update(['joining_date' => '2026-11-10']);
    $b->update(['joining_date' => '2026-12-10']);

    $response = $this->actingAs(userWithRole('admin'))->postJson(route('employees.sheet.update'), ['edits' => [
        $b->id => ['joining_date' => '2026-12-05', 'phone' => '0344-4444444'], // allowed on its own
        $a->id => ['joining_date' => '2026-12-05'],                           // crosses the locked November
    ]])->assertUnprocessable();

    expect($response->json('errors')["edits.{$a->id}.joining_date"][0])->toBe(PayrollLock::messageForEmployee($a->id, '2026-11'))
        ->and($a->fresh()->joining_date->format('Y-m-d'))->toBe('2026-11-10')
        ->and($b->fresh()->joining_date->format('Y-m-d'))->toBe('2026-12-10')
        ->and($b->fresh()->phone)->toBe('0300-0000000');
});

it('refuses a row whose login only an Admin may touch when HR saves', function () {
    [$a] = sheetPeople(1);
    $adminUser = userWithRole('admin');
    employeeFor($adminUser, ['department_id' => $a->department_id, 'designation_id' => $a->designation_id, 'phone' => '0300-1']);
    $own = $adminUser->employee;

    $this->actingAs(userWithRole('hr'))->postJson(route('employees.sheet.update'), ['edits' => [
        $own->id => ['phone' => '0300-2'],
    ]])->assertUnprocessable()->assertJsonValidationErrors(["edits.{$own->id}.phone"]);

    $this->actingAs($adminUser)->postJson(route('employees.sheet.update'), ['edits' => [
        $own->id => ['phone' => '0300-2'],
    ]])->assertOk();

    expect($own->fresh()->phone)->toBe('0300-2');
});

it('rejects fields outside the sheet and malformed requests', function () {
    [$a] = sheetPeople(1);
    $hr = userWithRole('hr');

    $this->actingAs($hr)->postJson(route('employees.sheet.update'), ['edits' => [$a->id => ['status' => 'resigned']]])->assertUnprocessable();
    $this->actingAs($hr)->postJson(route('employees.sheet.update'), ['edits' => [$a->id => ['phone' => ['x']]]])->assertUnprocessable();
    $this->actingAs($hr)->postJson(route('employees.sheet.update'), ['edits' => []])->assertUnprocessable();
    $this->actingAs($hr)->postJson(route('employees.sheet.update'), ['edits' => [999999 => ['phone' => '1']]])->assertUnprocessable();

    expect($a->fresh()->status)->toBe('active');
});
