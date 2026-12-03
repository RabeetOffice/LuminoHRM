<?php

use App\Actions\Employees\BulkUpdateEmployees;
use App\Models\Attendance;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Shift;
use App\Support\EmployeeRoles;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;

/*
| Bulk edit on the employees list (EmployeeBulkController, BulkUpdateEmployees): preview first (nothing saved), then
| all or nothing through the single edit's writer. "Now" is 2026-11-24 (a Tuesday) 14:00 in Karachi.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-11-24 14:00:00', 'Asia/Karachi'));
    Settings::set('attendance', ['start_date' => '2026-01-01']);
    Mail::fake();
    Notification::fake();
});

/** Three people in one department, each with their own designation. @return array{0: Department, 1: list<Employee>} */
function beTeam(int $count = 3): array
{
    $department = Department::factory()->create(['name' => 'Production']);
    $people = [];

    for ($i = 0; $i < $count; $i++) {
        $people[] = Employee::factory()->create(['department_id' => $department->id, 'joining_date' => '2026-01-01']);
    }

    return [$department, $people];
}

/** @param  list<Employee>  $people */
function beIds(array $people): array
{
    return array_map(fn (Employee $e) => $e->id, $people);
}

it('is refused to an employee and a manager', function (string $role) {
    [, $people] = beTeam(1);
    $user = userWithRole($role);

    $this->actingAs($user)->postJson(route('employees.bulk.preview'), ['ids' => beIds($people), 'changes' => ['portal_punch' => true]])->assertForbidden();
    $this->actingAs($user)->post(route('employees.bulk.update'), ['ids' => beIds($people), 'changes' => ['portal_punch' => true]])->assertForbidden();

    expect($people[0]->fresh()->portal_punch)->toBeFalse();
})->with(['employee', 'manager']);

it('previews old and new values per person without saving', function () {
    [$department, $people] = beTeam(2);
    $designation = Designation::factory()->create(['department_id' => $department->id, 'name' => 'Line Lead']);
    $old = $people[0]->designation->name;

    $response = $this->actingAs(userWithRole('hr'))->postJson(route('employees.bulk.preview'), [
        'ids' => beIds($people),
        'changes' => ['department_id' => $department->id, 'designation_id' => $designation->id, 'employment_type' => 'contract'],
    ])->assertOk();

    $row = collect($response->json('data.rows'))->firstWhere('id', $people[0]->id);

    expect($response->json('data.total'))->toBe(2)
        ->and($response->json('data.changing'))->toBe(2)
        ->and($response->json('data.blocked'))->toBe(0)
        ->and($row['errors'])->toBe([])
        ->and($row['changes'])->toContain(['field' => 'designation_id', 'label' => 'Designation', 'old' => $old, 'new' => 'Line Lead'])
        ->and($row['changes'])->toContain(['field' => 'employment_type', 'label' => 'Employment type', 'old' => 'Full time', 'new' => 'Contract'])
        // Same department: not a change.
        ->and(collect($row['changes'])->pluck('field')->all())->not->toContain('department_id');

    expect($people[0]->fresh()->designation_id)->not->toBe($designation->id)
        ->and($people[0]->fresh()->employment_type)->toBe('full_time');
});

it('saves only the chosen fields, audits each person and the run, and keeps the list', function () {
    [, $people] = beTeam(3);
    $manager = Employee::factory()->create();
    $before = $people[0]->only(['designation_id', 'employment_type', 'shift_id', 'attendance_exempt']);

    $this->actingAs($hr = userWithRole('hr'))
        ->from(route('employees.index', ['department_id' => $people[0]->department_id]))
        ->post(route('employees.bulk.update'), ['ids' => beIds($people), 'changes' => ['manager_id' => $manager->id, 'portal_punch' => true]])
        ->assertRedirect(route('employees.index', ['department_id' => $people[0]->department_id]))
        ->assertSessionHas('success', '3 employees updated.');

    foreach ($people as $person) {
        $fresh = $person->fresh();
        expect($fresh->manager_id)->toBe($manager->id)->and($fresh->portal_punch)->toBeTrue();
    }

    expect($people[0]->fresh()->only(['designation_id', 'employment_type', 'shift_id', 'attendance_exempt']))->toBe($before);

    $entry = Activity::query()->where('log_name', 'employees')->where('description', 'Employee updated')->where('subject_id', $people[1]->id)->sole();
    expect($entry->properties['old'])->toBe(['manager_id' => null, 'portal_punch' => false])
        ->and($entry->properties['attributes'])->toBe(['manager_id' => $manager->id, 'portal_punch' => true])
        ->and($entry->causer_id)->toBe($hr->id);

    $run = Activity::query()->where('log_name', 'employees')->where('description', 'Employees bulk updated')->sole();
    expect($run->properties['count'])->toBe(3)
        ->and($run->properties['fields'])->toBe(['manager_id', 'portal_punch']);
});

it('requires a designation of the new department', function () {
    [, $people] = beTeam(2);
    $other = Department::factory()->create();
    $foreign = Designation::factory()->create();

    $this->actingAs(userWithRole('hr'))->postJson(route('employees.bulk.preview'), ['ids' => beIds($people), 'changes' => ['department_id' => $other->id]])
        ->assertJsonValidationErrors(['changes.designation_id' => 'Choose a designation in the new department.']);

    $this->actingAs(userWithRole('hr'))->postJson(route('employees.bulk.preview'), ['ids' => beIds($people), 'changes' => ['department_id' => $other->id, 'designation_id' => $foreign->id]])
        ->assertJsonValidationErrors(['changes.designation_id' => 'This designation does not belong to the chosen department.']);
});

it('checks a designation alone against each person\'s own department', function () {
    [$department, $people] = beTeam(1);
    $elsewhere = Employee::factory()->create();
    $designation = Designation::factory()->create(['department_id' => $department->id]);

    $response = $this->actingAs(userWithRole('hr'))->postJson(route('employees.bulk.preview'), [
        'ids' => [$people[0]->id, $elsewhere->id],
        'changes' => ['designation_id' => $designation->id],
    ])->assertOk();

    $rows = collect($response->json('data.rows'))->keyBy('id');

    expect($rows[$people[0]->id]['errors'])->toBe([])
        ->and($rows[$elsewhere->id]['errors'])->toBe(['This designation does not belong to the chosen department.'])
        ->and($response->json('data.blocked'))->toBe(1);
});

it('refuses a manager loop for the whole run and saves nobody', function () {
    [, $people] = beTeam(2);
    // people[1] reports to people[0]'s report: making people[0] report to their own report loops.
    $report = Employee::factory()->create(['manager_id' => $people[0]->id]);

    $hr = userWithRole('hr');
    $response = $this->actingAs($hr)->postJson(route('employees.bulk.preview'), ['ids' => beIds($people), 'changes' => ['manager_id' => $report->id, 'shift_id' => null, 'portal_punch' => true]])->assertOk();
    $rows = collect($response->json('data.rows'))->keyBy('id');

    expect($rows[$people[0]->id]['errors'])->toContain('This would make the reporting line loop back on itself.')
        ->and($rows[$people[1]->id]['errors'])->toBe([]);

    $this->actingAs($hr)->post(route('employees.bulk.update'), ['ids' => beIds($people), 'changes' => ['manager_id' => $report->id, 'portal_punch' => true]])
        ->assertSessionHasErrors('bulk');

    expect($people[1]->fresh()->manager_id)->toBeNull()
        ->and($people[1]->fresh()->portal_punch)->toBeFalse()
        ->and(Activity::query()->where('description', 'Employees bulk updated')->exists())->toBeFalse();
});

it('refuses the person as their own manager, the same person twice and a second manager without a first', function () {
    [, $people] = beTeam(2);
    $first = Employee::factory()->create();
    $second = Employee::factory()->create();
    $people[1]->update(['manager_id' => $first->id, 'second_manager_id' => $second->id]);
    $hr = userWithRole('hr');

    $self = $this->actingAs($hr)->postJson(route('employees.bulk.preview'), ['ids' => beIds($people), 'changes' => ['manager_id' => $people[0]->id]])->json('data.rows');
    expect(collect($self)->firstWhere('id', $people[0]->id)['errors'])->toBe(['An employee cannot report to themselves.']);

    $twice = $this->actingAs($hr)->postJson(route('employees.bulk.preview'), ['ids' => beIds($people), 'changes' => ['second_manager_id' => $first->id]])->json('data.rows');
    expect(collect($twice)->firstWhere('id', $people[1]->id)['errors'])->toBe(['The second manager must be someone other than the first.'])
        ->and(collect($twice)->firstWhere('id', $people[0]->id)['errors'])->toBe(['Choose who this person reports to first, then a second manager.']);

    // Clearing the first manager leaves people[1]'s second manager without a first.
    $cleared = $this->actingAs($hr)->postJson(route('employees.bulk.preview'), ['ids' => [$people[1]->id], 'changes' => ['manager_id' => null]])->json('data.rows');
    expect($cleared[0]['errors'])->toBe(['Choose who this person reports to first, then a second manager.']);

    // Clearing both is fine.
    $this->actingAs($hr)->post(route('employees.bulk.update'), ['ids' => [$people[1]->id], 'changes' => ['manager_id' => null, 'second_manager_id' => null]])
        ->assertSessionHas('success', '1 employee updated.');
    expect($people[1]->fresh()->only(['manager_id', 'second_manager_id']))->toBe(['manager_id' => null, 'second_manager_id' => null]);
});

it('applies the list\'s filters when every matching row is chosen', function () {
    [$department, $people] = beTeam(2);
    $people[1]->update(['first_name' => 'Zubair']);
    $outside = Employee::factory()->create();

    $response = $this->actingAs(userWithRole('hr'))->postJson(route('employees.bulk.preview'), [
        'all' => true,
        'filters' => ['department_id' => $department->id, 'search' => 'Zubair', 'status' => ''],
        'changes' => ['portal_punch' => true],
    ])->assertOk();

    expect(collect($response->json('data.rows'))->pluck('id')->all())->toBe([$people[1]->id]);

    $this->actingAs(userWithRole('hr'))->post(route('employees.bulk.update'), [
        'all' => true,
        'filters' => ['department_id' => $department->id],
        'changes' => ['portal_punch' => true],
    ])->assertSessionHas('success', '2 employees updated.');

    expect($people[0]->fresh()->portal_punch)->toBeTrue()
        ->and($outside->fresh()->portal_punch)->toBeFalse();
});

it('refuses an Admin or HR login to HR, per person', function () {
    [, $people] = beTeam(1);
    $adminUser = userWithRole('admin');
    $admin = employeeFor($adminUser);

    $rows = $this->actingAs(userWithRole('hr'))->postJson(route('employees.bulk.preview'), ['ids' => [$people[0]->id, $admin->id], 'changes' => ['portal_punch' => true]])->json('data.rows');

    expect(collect($rows)->firstWhere('id', $admin->id)['errors'])->toBe([EmployeeRoles::PRIVILEGED_MESSAGE])
        ->and(collect($rows)->firstWhere('id', $people[0]->id)['errors'])->toBe([]);
});

it('marks attendance for a rebuild when the shift or exempt flag changes', function () {
    [, $people] = beTeam(2);
    $shift = Shift::factory()->create();
    $today = Attendance::factory()->create(['employee_id' => $people[0]->id, 'date' => '2026-11-24', 'closed' => false, 'is_manual' => false, 'needs_rebuild' => false]);
    $past = Attendance::factory()->create(['employee_id' => $people[0]->id, 'date' => '2026-11-20', 'closed' => true, 'is_manual' => false, 'needs_rebuild' => false]);

    $this->actingAs(userWithRole('hr'))->post(route('employees.bulk.update'), ['ids' => beIds($people), 'changes' => ['shift_id' => $shift->id]])
        ->assertSessionHas('success', '2 employees updated.');

    expect($today->fresh()->needs_rebuild)->toBeTrue()
        ->and($past->fresh()->needs_rebuild)->toBeFalse()
        ->and($people[1]->fresh()->shift_id)->toBe($shift->id);

    // Back to the company default.
    $this->actingAs(userWithRole('hr'))->post(route('employees.bulk.update'), ['ids' => beIds($people), 'changes' => ['shift_id' => null]]);
    expect($people[1]->fresh()->shift_id)->toBeNull();
});

it('says so when nobody changes', function () {
    [, $people] = beTeam(2);

    $this->actingAs(userWithRole('hr'))->post(route('employees.bulk.update'), ['ids' => beIds($people), 'changes' => ['employment_type' => 'full_time']])
        ->assertSessionHas('info');

    expect(Activity::query()->where('description', 'Employees bulk updated')->exists())->toBeFalse();
});

it('takes at most 500 people and only the fields it knows', function () {
    $hr = userWithRole('hr');

    $this->actingAs($hr)->postJson(route('employees.bulk.preview'), ['ids' => range(1, BulkUpdateEmployees::MAX + 1), 'changes' => ['portal_punch' => true]])
        ->assertJsonValidationErrors(['ids' => 'Choose at most 500 employees at a time.']);

    [$department, $people] = beTeam(1);

    $this->actingAs($hr)->postJson(route('employees.bulk.preview'), ['ids' => beIds($people), 'changes' => ['status' => 'resigned']])
        ->assertJsonValidationErrors('changes');
    $this->actingAs($hr)->postJson(route('employees.bulk.preview'), ['ids' => beIds($people), 'changes' => ['first_name' => 'X']])
        ->assertJsonValidationErrors('changes');
    $this->actingAs($hr)->postJson(route('employees.bulk.preview'), ['ids' => beIds($people), 'changes' => []])
        ->assertJsonValidationErrors('changes');
    $this->actingAs($hr)->postJson(route('employees.bulk.preview'), ['ids' => [999999], 'changes' => ['portal_punch' => true]])
        ->assertJsonValidationErrors('ids');
});

it('refuses select-all over more than 500 matching people', function () {
    $department = Department::factory()->create();
    $designation = Designation::factory()->create(['department_id' => $department->id]);
    Employee::factory()->count(BulkUpdateEmployees::MAX + 1)->create(['department_id' => $department->id, 'designation_id' => $designation->id]);

    $this->actingAs(userWithRole('hr'))->postJson(route('employees.bulk.preview'), ['all' => true, 'filters' => ['department_id' => $department->id], 'changes' => ['portal_punch' => true]])
        ->assertJsonValidationErrors(['ids' => 'Choose at most 500 employees at a time. Narrow the filters first.']);
});

it('offers the bulk edit choices only to people who may edit employees', function () {
    [, $people] = beTeam(1);

    $this->actingAs(userWithRole('hr'))->get(route('employees.index'))
        ->assertInertia(fn ($page) => $page->has('bulkOptions.designations')->has('bulkOptions.shifts')->where('can.manage', true));

    $managerUser = userWithRole('manager');
    employeeFor($managerUser);
    $this->actingAs($managerUser)->get(route('employees.index'))
        ->assertInertia(fn ($page) => $page->where('bulkOptions', null));
});
