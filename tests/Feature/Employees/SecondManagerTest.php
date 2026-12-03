<?php

use App\Mail\CorrectionRequestSubmitted;
use App\Mail\LeaveRequestSubmitted;
use App\Models\AttendanceCorrection;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Review;
use App\Models\ReviewCycle;
use App\Models\User;
use App\Support\Attendance\CorrectionRouting;
use App\Support\EmployeeAccess;
use App\Support\Exits\ExitRouting;
use App\Support\Leave\LeaveRouting;
use App\Support\Leave\WaitingForMe;
use App\Support\Performance\ReviewAccess;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;

/*
| The second reporting manager ("Also reports to", employees.second_manager_id): the form's rules, and the reporting
| authority it gives. Either manager may decide the manager step of leave and attendance corrections (the first
| decision completes it), both are mailed, both see the person as their team. The review stays with the first manager.
| "Now" is 2026-11-24 (a Tuesday) 14:00 in Karachi.
*/

beforeEach(function () {
    $this->withoutVite();
    $this->travelTo(CarbonImmutable::parse('2026-11-24 14:00:00', 'Asia/Karachi'));
    Settings::set('attendance', ['start_date' => '2026-01-01']);
    Mail::fake();
    Notification::fake();
});

/** @return array{0: User, 1: Employee} */
function smPerson(string $role = 'employee', array $attrs = []): array
{
    $user = userWithRole($role);

    return [$user, employeeFor($user, ['joining_date' => '2026-01-01', ...$attrs])];
}

/**
 * An employee (role employee) with a first and a second manager (both role manager).
 *
 * @return array{employee: Employee, user: User, first: Employee, firstUser: User, second: Employee, secondUser: User}
 */
function smTeam(): array
{
    [$firstUser, $first] = smPerson('manager');
    [$secondUser, $second] = smPerson('manager');
    [$user, $employee] = smPerson('employee', ['manager_id' => $first->id, 'second_manager_id' => $second->id]);

    return compact('employee', 'user', 'first', 'firstUser', 'second', 'secondUser');
}

/** The edit form's payload for $employee with $overrides. */
function smEditPayload(Employee $employee, array $overrides = []): array
{
    $date = fn ($d) => $d?->format('Y-m-d');

    return array_merge([
        'first_name' => $employee->first_name, 'last_name' => $employee->last_name, 'email' => $employee->email,
        'department_id' => $employee->department_id, 'designation_id' => $employee->designation_id,
        'manager_id' => $employee->manager_id, 'second_manager_id' => $employee->second_manager_id,
        'joining_date' => $date($employee->joining_date), 'employment_type' => $employee->employment_type, 'role' => 'employee',
    ], $overrides);
}

// ---------------------------------------------------------------- the form's rules

it('saves a second manager on the form and audits it', function () {
    $hr = userWithRole('hr');
    $first = Employee::factory()->create();
    $second = Employee::factory()->create();
    $employee = Employee::factory()->create(['manager_id' => $first->id]);

    $this->actingAs($hr)->put("/employees/{$employee->id}", smEditPayload($employee, ['second_manager_id' => $second->id]))
        ->assertSessionHasNoErrors();

    expect($employee->fresh()->second_manager_id)->toBe($second->id);

    $entry = Activity::query()->where('log_name', 'employees')->where('subject_id', $employee->id)->latest('id')->firstOrFail();
    expect($entry->properties['attributes']['second_manager_id'])->toBe($second->id)
        ->and($entry->properties['old']['second_manager_id'])->toBeNull();
});

it('refuses a second manager that breaks the reporting rules', function (string $case, string $message) {
    $hr = userWithRole('hr');
    $first = Employee::factory()->create();
    $employee = Employee::factory()->create(['manager_id' => $first->id]);
    $below = Employee::factory()->create(['manager_id' => $employee->id]);
    $belowSecond = Employee::factory()->create(['manager_id' => $first->id, 'second_manager_id' => $employee->id]);
    $left = Employee::factory()->create(['status' => 'resigned']);
    $inactive = Employee::factory()->create(['status' => 'inactive']);

    $overrides = match ($case) {
        'themself' => ['second_manager_id' => $employee->id],
        'the first manager' => ['second_manager_id' => $first->id],
        'no first manager' => ['manager_id' => null, 'second_manager_id' => Employee::factory()->create()->id],
        'someone below them' => ['second_manager_id' => $below->id],
        'someone below them through a second manager' => ['second_manager_id' => $belowSecond->id],
        'someone who left' => ['second_manager_id' => $left->id],
        'someone inactive' => ['second_manager_id' => $inactive->id],
    };

    $this->actingAs($hr)->from("/employees/{$employee->id}/edit")
        ->put("/employees/{$employee->id}", smEditPayload($employee, $overrides))
        ->assertSessionHasErrors(['second_manager_id' => $message]);

    expect($employee->fresh()->second_manager_id)->toBeNull();
})->with([
    'themself' => ['themself', 'An employee cannot report to themselves.'],
    'the first manager' => ['the first manager', 'The second manager must be someone other than the first.'],
    'no first manager' => ['no first manager', 'Choose who this person reports to first, then a second manager.'],
    'someone below them' => ['someone below them', 'This would make the reporting line loop back on itself.'],
    'someone below them through a second manager' => ['someone below them through a second manager', 'This would make the reporting line loop back on itself.'],
    'someone who left' => ['someone who left', 'This person has left the company and cannot be a manager.'],
    'someone inactive' => ['someone inactive', 'The second manager must be Active or on Probation.'],
]);

it('refuses a first manager who is below the person through a second-manager line', function () {
    $hr = userWithRole('hr');
    $employee = Employee::factory()->create();
    $other = Employee::factory()->create();
    $report = Employee::factory()->create(['manager_id' => $other->id, 'second_manager_id' => $employee->id]);

    $this->actingAs($hr)->put("/employees/{$employee->id}", smEditPayload($employee, ['manager_id' => $report->id]))
        ->assertSessionHasErrors(['manager_id' => 'This would make the reporting line loop back on itself.']);
});

it('leaves people below the person through a second-manager line out of the manager search', function () {
    $hr = userWithRole('hr');
    $employee = Employee::factory()->create(['first_name' => 'Zed']);
    $report = Employee::factory()->create(['first_name' => 'Zara', 'second_manager_id' => $employee->id, 'manager_id' => Employee::factory()->create()->id]);
    $free = Employee::factory()->create(['first_name' => 'Zoe']);

    $ids = collect($this->actingAs($hr)->getJson("/employees/manager-options?search=z&exclude={$employee->id}")->assertOk()->json('data'))->pluck('id');

    expect($ids)->toContain($free->id)->not->toContain($report->id)->not->toContain($employee->id);
});

it('shows both managers on the edit form and the profile', function () {
    $hr = userWithRole('hr');
    $team = smTeam();

    $this->actingAs($hr)->get("/employees/{$team['employee']->id}/edit")->assertOk()
        ->assertInertia(fn ($p) => $p->where('employee.second_manager_id', $team['second']->id)
            ->where('secondManager.id', $team['second']->id)
            ->where('manager.id', $team['first']->id)
            ->where('can.createDesignation', true));

    $this->actingAs($hr)->get("/employees/{$team['employee']->id}")->assertOk()
        ->assertInertia(fn ($p) => $p->where('employee.employment.manager.name', $team['first']->full_name)
            ->where('employee.employment.second_manager.id', $team['second']->id)
            ->where('employee.employment.second_manager.name', $team['second']->full_name));
});

// ---------------------------------------------------------------- team visibility

it('lets either manager see the person as their team, and nobody else', function () {
    $team = smTeam();
    [$otherUser] = smPerson('manager');

    foreach (['firstUser', 'secondUser'] as $who) {
        $access = new EmployeeAccess($team[$who]);
        expect($access->canView($team['employee']))->toBeTrue()
            ->and($access->fieldGroups($team['employee']))->toBe(['basic', 'employment'])
            ->and($access->scope(Employee::query())->pluck('id')->all())->toContain($team['employee']->id);
    }

    expect((new EmployeeAccess($otherUser))->canView($team['employee']))->toBeFalse();

    // The second manager's profile lists the person under their reports.
    $this->actingAs(userWithRole('hr'))->get("/employees/{$team['second']->id}")->assertOk()
        ->assertInertia(fn ($p) => $p->where('employee.employment.reports.0.id', $team['employee']->id));
});

it('gives the second manager no right their role does not hold', function () {
    [$firstUser, $first] = smPerson('manager');
    [$plainUser, $plain] = smPerson('employee');
    [, $employee] = smPerson('employee', ['manager_id' => $first->id, 'second_manager_id' => $plain->id]);

    expect((new EmployeeAccess($plainUser))->canView($employee))->toBeFalse()
        ->and((new LeaveRouting)->managerApprovers($employee))->toHaveCount(1)
        ->and((new LeaveRouting)->managerApprover($employee)?->is($firstUser))->toBeTrue();
});

it('blocks deleting a person who is someone\'s second manager', function () {
    $team = smTeam();
    $team['secondUser']->forceFill(['employee_id' => null])->save();

    expect((new EmployeeAccess(userWithRole('admin')))->deleteBlockers($team['second']))
        ->toContain('This employee has direct reports. Reassign them first.');
});

// ---------------------------------------------------------------- leave

it('mails both managers a new leave request', function () {
    $team = smTeam();

    $this->actingAs($team['user'])->from('/my/leaves')->post('/leave/requests', [
        'leave_type_id' => leaveType('Annual')->id, 'from_date' => '2026-12-07', 'to_date' => '2026-12-08', 'half' => null,
        'reason' => 'Family wedding out of town.',
    ])->assertSessionHasNoErrors();

    Mail::assertQueued(LeaveRequestSubmitted::class, fn ($m) => $m->hasTo($team['firstUser']->email));
    Mail::assertQueued(LeaveRequestSubmitted::class, fn ($m) => $m->hasTo($team['secondUser']->email));
    Mail::assertQueuedCount(2);
});

it('lets either manager decide the leave manager step; the other cannot act once it is decided', function (string $decider, string $other) {
    $team = smTeam();
    $request = leaveRequest($team['employee'], ['from_date' => '2026-12-07', 'to_date' => '2026-12-07', 'status' => 'pending']);
    $routing = new LeaveRouting;

    foreach (['firstUser', 'secondUser'] as $who) {
        expect($routing->decidableStage($team[$who], $request))->toBe(LeaveRouting::STAGE_MANAGER)
            ->and(WaitingForMe::ids($team[$who]))->toBe([$request->id]);
    }

    $this->actingAs($team[$decider])->from('/leave/requests')
        ->put("/leave/requests/{$request->id}/manager-decide", ['decision' => 'approve'])
        ->assertSessionHas('success');

    $request->refresh();
    expect($request->status)->toBe('manager_approved')->and($request->manager_decided_by)->toBe($team[$decider]->id);

    $this->actingAs($team[$other])->from('/leave/requests')
        ->put("/leave/requests/{$request->id}/manager-decide", ['decision' => 'reject', 'note' => 'Not this week.'])
        ->assertSessionHas('error', 'This request was already approved by the manager.');

    expect($request->fresh()->status)->toBe('manager_approved')
        ->and(WaitingForMe::ids($team[$other]))->toBe([]);
})->with([
    'the first manager decides' => ['firstUser', 'secondUser'],
    'the second manager decides' => ['secondUser', 'firstUser'],
]);

it('names both managers while a leave request waits for them', function () {
    $team = smTeam();
    leaveRequest($team['employee'], ['from_date' => '2026-12-07', 'to_date' => '2026-12-07', 'status' => 'pending']);

    $this->actingAs($team['secondUser'])->get('/leave/requests')->assertOk()
        ->assertInertia(fn ($p) => $p->where('requests.data.0.manager_name', "{$team['firstUser']->name} or {$team['secondUser']->name}"));

    $this->actingAs($team['user'])->get('/my/leaves')->assertOk()
        ->assertInertia(fn ($p) => $p->where('requests.data.0.waiting_for', "{$team['first']->first_name} or {$team['second']->first_name}"));
});

// ---------------------------------------------------------------- attendance corrections

it('mails both managers a correction request, and lets either decide it once', function (string $decider, string $other) {
    $team = smTeam();

    $this->actingAs($team['user'])->from('/my/attendance')->post('/attendance/corrections', [
        'date' => '2026-11-20', 'clock_in' => '09:00', 'clock_out' => '18:00', 'reason' => 'The machine missed my punch.',
    ])->assertSessionHas('success');

    Mail::assertQueued(CorrectionRequestSubmitted::class, fn ($m) => $m->hasTo($team['firstUser']->email));
    Mail::assertQueued(CorrectionRequestSubmitted::class, fn ($m) => $m->hasTo($team['secondUser']->email));
    Mail::assertQueuedCount(2);

    $correction = AttendanceCorrection::query()->latest('id')->firstOrFail();
    $routing = new CorrectionRouting;
    expect($routing->decidableStage($team['firstUser'], $correction))->toBe(CorrectionRouting::STAGE_MANAGER)
        ->and($routing->decidableStage($team['secondUser'], $correction))->toBe(CorrectionRouting::STAGE_MANAGER);

    $this->actingAs($team[$other])->get('/attendance/corrections')->assertOk()
        ->assertInertia(fn ($p) => $p->where('requests.data.0.id', $correction->id)
            ->where('requests.data.0.manager_name', "{$team['firstUser']->name} or {$team['secondUser']->name}"));

    $this->actingAs($team[$decider])->from('/attendance/corrections')
        ->put("/attendance/corrections/{$correction->id}/manager-decide", ['decision' => 'approve'])
        ->assertSessionHas('success');

    expect($correction->fresh()->status)->toBe('manager_approved')
        ->and($correction->fresh()->manager_id)->toBe($team[$decider]->id);

    $this->actingAs($team[$other])->from('/attendance/corrections')
        ->put("/attendance/corrections/{$correction->id}/manager-decide", ['decision' => 'approve'])
        ->assertSessionHas('error', 'This request was already approved by the manager.');
})->with([
    'the first manager decides' => ['firstUser', 'secondUser'],
    'the second manager decides' => ['secondUser', 'firstUser'],
]);

// ---------------------------------------------------------------- exits

it('routes an exit\'s manager step to either manager', function () {
    $team = smTeam();
    $exit = resignationRow($team['employee']);
    $routing = new ExitRouting;

    expect($routing->stage($exit))->toBe(ExitRouting::STAGE_MANAGER)
        ->and($routing->decidableStage($team['firstUser'], $exit))->toBe(ExitRouting::STAGE_MANAGER)
        ->and($routing->decidableStage($team['secondUser'], $exit))->toBe(ExitRouting::STAGE_MANAGER)
        ->and($routing->waitingFor($team['secondUser'])->pluck('id')->all())->toBe([$exit->id]);
});

// ---------------------------------------------------------------- performance

it('keeps the review with the first manager, and shows the second the closed history only', function () {
    $team = smTeam();
    $cycle = ReviewCycle::factory()->create(['status' => 'open']);
    $open = Review::factory()->create(['review_cycle_id' => $cycle->id, 'employee_id' => $team['employee']->id, 'reviewer_id' => $team['first']->id]);
    $closedCycle = ReviewCycle::factory()->create(['status' => 'closed']);
    $closed = Review::factory()->create(['review_cycle_id' => $closedCycle->id, 'employee_id' => $team['employee']->id, 'reviewer_id' => $team['first']->id, 'status' => 'closed']);

    expect(ReviewAccess::mayRate($team['firstUser'], $open))->toBeTrue()
        ->and(ReviewAccess::mayRate($team['secondUser'], $open))->toBeFalse()
        ->and(ReviewAccess::role($team['secondUser'], $open))->toBeNull()
        ->and(ReviewAccess::role($team['secondUser'], $closed))->toBe('reviewer')
        ->and(ReviewAccess::mayRate($team['secondUser'], $closed))->toBeFalse()
        ->and(ReviewAccess::scope(Review::query(), $team['secondUser'])->pluck('id')->all())->toBe([$closed->id]);
});

// ---------------------------------------------------------------- designations from the picker

it('creates a designation from the employee form\'s picker with the Organization rules', function () {
    $hr = userWithRole('hr');
    $dept = Department::factory()->create(['name' => 'Production']);
    Designation::factory()->create(['department_id' => $dept->id, 'name' => 'Developer']);

    $this->actingAs($hr)->postJson('/organization/designations/quick', ['department_id' => $dept->id, 'name' => '  head of   design '])
        ->assertCreated()
        ->assertJsonPath('data.name', 'head of design')
        ->assertJsonPath('data.department_id', $dept->id);

    $created = Designation::query()->where('department_id', $dept->id)->whereRaw('LOWER(name) = ?', ['head of design'])->sole();
    expect(Activity::query()->where('log_name', 'organization')->where('description', 'Designation created')->where('subject_id', $created->id)->exists())->toBeTrue();

    // Unique per department (any case), and only for org.manage.
    $this->actingAs($hr)->postJson('/organization/designations/quick', ['department_id' => $dept->id, 'name' => 'developer'])
        ->assertUnprocessable()->assertJsonValidationErrors(['name' => 'This department already has a designation with this name.']);
    $this->actingAs(userWithRole('manager'))->postJson('/organization/designations/quick', ['department_id' => $dept->id, 'name' => 'Tester'])
        ->assertForbidden();
});
