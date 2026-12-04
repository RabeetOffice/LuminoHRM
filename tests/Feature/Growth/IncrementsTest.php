<?php

use App\Actions\Growth\IncrementDecisions;
use App\Mail\IncrementsDue;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\SalaryIncrement;
use App\Models\SalaryProfile;
use App\Support\Growth\IncrementRoster;
use App\Support\Growth\IncrementSchedule;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

/*
| Growth > Increments: the due month (joining + N, the stored month, after an approved increment), proposals and their
| decisions through SaveSalaryProfile (payroll lock), skipping, permissions, the dashboard card, the reminder mail, and
| the removed KPI / review screens.
*/

beforeEach(function () {
    $this->withoutVite();
    // 4 December 2026 in the company's zone.
    $this->travelTo(CarbonImmutable::parse('2026-12-04 11:00:00', 'Asia/Karachi'));
});

function incPerson(array $attrs = []): Employee
{
    return Employee::factory()->create(array_merge(['joining_date' => '2025-03-10', 'status' => 'active'], $attrs));
}

/** A proposal made through the action, by a fresh HR user. */
function incProposal(Employee $e, array $data = []): SalaryIncrement
{
    return app(IncrementDecisions::class)->propose(userWithRole('hr'), $e, array_merge([
        'rating' => 4, 'strengths' => 'Reliable', 'improvements' => null,
        'new_basic' => 6_600_000, 'effective_month' => '2027-03', 'sales_achieved' => null,
    ], $data));
}

// ---------------------------------------------------------------- due month

it('works out the due month from the joining month, a stored month and the last increment', function () {
    // Joined March 2025, every 6 months: Sep 2025, Mar 2026, Sep 2026 are past; Mar 2027 is the first not in the past.
    expect(IncrementSchedule::dueMonth(null, '2025-03-10', null, '2026-12-04', 6))->toBe('2027-03')
        // Joined June 2026: due December 2026, this month.
        ->and(IncrementSchedule::dueMonth(null, '2026-06-01', null, '2026-12-04', 6))->toBe('2026-12')
        // The stored next_increment_month wins, even when it is past (then it is overdue).
        ->and(IncrementSchedule::dueMonth('2026-10', '2025-03-10', null, '2026-12-04', 6))->toBe('2026-10')
        // Counted from the last increment when there is one.
        ->and(IncrementSchedule::dueMonth(null, '2025-03-10', '2026-08', '2026-12-04', 6))->toBe('2027-02')
        // A cycle after a recorded increment that nobody acted on stays due (overdue).
        ->and(IncrementSchedule::dueMonth(null, '2025-03-10', '2026-04', '2026-12-04', 6))->toBe('2026-10')
        ->and(IncrementSchedule::dueMonth(null, '2025-03-10', null, '2026-12-04', 3))->toBe('2026-12');

    expect(IncrementSchedule::status('2026-10', '2026-12-04'))->toBe('overdue')
        ->and(IncrementSchedule::status('2026-12', '2026-12-04'))->toBe('due_this_month')
        ->and(IncrementSchedule::status('2027-01', '2026-12-04'))->toBe('due_next_month')
        ->and(IncrementSchedule::status('2027-03', '2026-12-04'))->toBe('upcoming')
        ->and(IncrementSchedule::daysUntil('2027-01', '2026-12-04'))->toBe(28)
        ->and(IncrementSchedule::inWindow('2027-01', '2026-12-04', 30))->toBeTrue()
        ->and(IncrementSchedule::inWindow('2027-02', '2026-12-04', 30))->toBeFalse();
});

it('follows the cycle length in the settings', function () {
    Settings::set('increments', ['cycle_months' => 12]);

    expect(IncrementSchedule::dueFor(incPerson()))->toBe('2027-03');

    Settings::set('increments', ['cycle_months' => 4]);
    // Mar 2025 + 4n: ... Nov 2026 is past, Mar 2027 next.
    expect(IncrementSchedule::dueFor(incPerson()))->toBe('2027-03')
        ->and(IncrementSchedule::dueFor(incPerson(['joining_date' => '2026-04-15'])))->toBe('2026-12');
});

// ---------------------------------------------------------------- propose and approve

it('approves a proposal into a new salary from the 1st of the month, carrying the components over', function () {
    $e = incPerson();
    $old = salaryProfile($e, 60000, from: '2025-03-10');
    $admin = userWithRole('admin');

    $proposal = incProposal($e);

    expect($proposal->status)->toBe('pending')
        ->and($proposal->cycle_month)->toBe('2027-03')
        ->and($proposal->old_basic)->toBe(6_000_000)
        ->and($proposal->rating_label)->toBe('Very good')
        ->and($proposal->percentBp())->toBe(1000);

    $this->actingAs($admin)->post("/growth/increments/proposals/{$proposal->id}/approve")
        ->assertRedirect("/growth/increments/{$e->id}")->assertSessionHas('success');

    $new = SalaryProfile::query()->where('employee_id', $e->id)->whereKeyNot($old->id)->with('components')->sole();

    expect($new->effective_from->toDateString())->toBe('2027-03-01')
        ->and($new->basic)->toBe(6_600_000)
        ->and($new->tax_mode)->toBe('percentage')
        ->and($new->tax_value)->toBe(500)
        ->and($new->components->map(fn ($c) => [$c->name, $c->amount])->all())->toBe([['House rent', 2_400_000], ['Medical', 600_000], ['Provident fund', 300_000]])
        ->and($proposal->refresh()->status)->toBe('approved')
        ->and($proposal->salary_profile_id)->toBe($new->id)
        ->and($e->refresh()->next_increment_month)->toBe('2027-09')
        ->and(IncrementSchedule::dueFor($e))->toBe('2027-09')
        ->and(Activity::query()->where('description', 'Increment approved')->where('subject_id', $e->id)->count())->toBe(1)
        ->and(Activity::query()->where('description', 'Salary profile created')->where('subject_id', $e->id)->count())->toBe(1);
});

it('counts from the last approved increment when no month is stored', function () {
    $e = incPerson();
    salaryProfile($e, 60000, from: '2025-03-10');
    $p = incProposal($e, ['effective_month' => '2026-08']);
    app(IncrementDecisions::class)->approve(userWithRole('admin'), $p);
    $e->forceFill(['next_increment_month' => null])->save();

    expect(IncrementSchedule::dueFor($e->refresh()))->toBe('2027-02');
});

it('refuses to approve into a month whose payroll is approved or paid', function (string $status) {
    $e = incPerson();
    salaryProfile($e, 60000, from: '2025-03-10');
    $p = incProposal($e, ['effective_month' => '2027-01']);
    payrollRun('2027-01', $status);

    $this->actingAs(userWithRole('admin'))->post("/growth/increments/proposals/{$p->id}/approve")
        ->assertSessionHasErrors('effective_month');

    expect($p->refresh()->status)->toBe('pending')
        ->and(SalaryProfile::query()->where('employee_id', $e->id)->count())->toBe(1)
        ->and($e->refresh()->next_increment_month)->toBeNull();
})->with(['approved', 'paid']);

it('refuses a proposal for a locked month, a second pending one, and a person without a salary', function () {
    $e = incPerson();
    $hr = userWithRole('hr');

    $this->actingAs($hr)->post("/growth/increments/{$e->id}", ['new_basic' => 66000, 'effective_month' => '2027-03'])
        ->assertSessionHasErrors('increment');

    salaryProfile($e, 60000, from: '2025-03-10');
    payrollRun('2026-12', 'approved');

    $this->actingAs($hr)->post("/growth/increments/{$e->id}", ['new_basic' => 66000, 'effective_month' => '2026-12'])
        ->assertSessionHasErrors('effective_month');

    $this->actingAs($hr)->post("/growth/increments/{$e->id}", ['rating' => 5, 'new_basic' => 69000, 'effective_month' => '2027-03', 'strengths' => 'Great'])
        ->assertRedirect("/growth/increments/{$e->id}");
    $this->actingAs($hr)->post("/growth/increments/{$e->id}", ['new_basic' => 66000, 'effective_month' => '2027-03'])
        ->assertSessionHasErrors('increment');

    expect(SalaryIncrement::query()->where('employee_id', $e->id)->sole()->new_basic)->toBe(6_900_000);
});

it('rejects a proposal with a reason and leaves the due month alone', function () {
    $e = incPerson();
    salaryProfile($e, 60000, from: '2025-03-10');
    $p = incProposal($e);

    $this->actingAs(userWithRole('hr'))->post("/growth/increments/proposals/{$p->id}/reject", ['reason' => ''])->assertSessionHasErrors('reason');
    $this->actingAs(userWithRole('hr'))->post("/growth/increments/proposals/{$p->id}/reject", ['reason' => 'Budget'])->assertRedirect();

    expect($p->refresh()->status)->toBe('rejected')
        ->and($p->reason)->toBe('Budget')
        ->and($e->refresh()->next_increment_month)->toBeNull()
        ->and(SalaryProfile::query()->where('employee_id', $e->id)->count())->toBe(1);

    $this->actingAs(userWithRole('admin'))->post("/growth/increments/proposals/{$p->id}/approve")->assertSessionHasErrors('increment');
});

// ---------------------------------------------------------------- skip

it('skips a cycle: records it and moves the due month on one cycle', function () {
    $e = incPerson(['next_increment_month' => '2026-11']);

    $this->actingAs(userWithRole('hr'))->post("/growth/increments/{$e->id}/skip", ['reason' => 'On long leave'])
        ->assertRedirect("/growth/increments/{$e->id}");

    $row = SalaryIncrement::query()->where('employee_id', $e->id)->sole();

    expect($row->status)->toBe('skipped')
        ->and($row->cycle_month)->toBe('2026-11')
        ->and($row->reason)->toBe('On long leave')
        ->and($e->refresh()->next_increment_month)->toBe('2027-05')
        ->and(Activity::query()->where('description', 'Increment skipped')->count())->toBe(1);
});

// ---------------------------------------------------------------- permissions

it('keeps Increments to Admin and HR, deciding to increments.approve, and nobody decides their own', function () {
    $e = incPerson();
    salaryProfile($e, 60000, from: '2025-03-10');
    $p = incProposal($e);

    foreach (['manager', 'employee'] as $role) {
        $user = userWithRole($role);
        employeeFor($user);
        $this->actingAs($user)->get('/growth/increments')->assertForbidden();
        $this->actingAs($user)->get("/growth/increments/{$e->id}")->assertForbidden();
        $this->actingAs($user)->post("/growth/increments/proposals/{$p->id}/approve")->assertForbidden();
        $this->actingAs($user)->post("/growth/increments/{$e->id}/skip", ['reason' => 'x'])->assertForbidden();
    }

    expect(Permission::query()->whereIn('name', ['increments.manage', 'increments.approve'])->count())->toBe(2)
        ->and(userWithRole('hr')->can('increments.approve'))->toBeTrue()
        ->and(userWithRole('manager')->can('increments.manage'))->toBeFalse();

    // HR cannot propose, skip or approve their own increment.
    $hr = userWithRole('hr');
    $mine = employeeFor($hr, ['joining_date' => '2025-03-10']);
    salaryProfile($mine, 50000, from: '2025-03-10');

    $this->actingAs($hr)->post("/growth/increments/{$mine->id}", ['new_basic' => 55000, 'effective_month' => '2027-03'])->assertForbidden();
    $this->actingAs($hr)->post("/growth/increments/{$mine->id}/skip", ['reason' => 'x'])->assertForbidden();

    $own = incProposal($mine);
    $this->actingAs($hr)->post("/growth/increments/proposals/{$own->id}/approve")->assertForbidden();
    expect($own->refresh()->status)->toBe('pending');
});

it('lists people with salary, due month and status, and filters by status', function () {
    $due = incPerson(['first_name' => 'Due', 'next_increment_month' => '2026-12']);
    salaryProfile($due, 60000, from: '2025-03-10');
    incPerson(['first_name' => 'Late', 'next_increment_month' => '2026-09']);
    incPerson(['first_name' => 'Gone', 'status' => 'resigned', 'next_increment_month' => '2026-12']);

    $this->actingAs(userWithRole('hr'))->get('/growth/increments')->assertOk()
        ->assertInertia(fn ($p) => $p->component('growth/increments/index')
            ->has('rows', 2)
            ->where('rows.0.name', fn ($n) => str_starts_with($n, 'Late'))
            ->where('rows.0.status', 'overdue')
            ->where('rows.1.salary.basic', 6_000_000)
            ->where('rows.1.status', 'due_this_month')
            ->where('counts.overdue', 1));

    $this->actingAs(userWithRole('hr'))->get('/growth/increments?status=overdue')->assertOk()
        ->assertInertia(fn ($p) => $p->has('rows', 1)->where('rows.0.status', 'overdue'));

    $this->actingAs(userWithRole('admin'))->get("/growth/increments/{$due->id}")->assertOk()
        ->assertInertia(fn ($p) => $p->component('growth/increments/show')
            ->where('due.month', '2026-12')
            ->where('salary.basic', 6_000_000)
            ->where('can.propose', true)
            ->has('scale', 5));
});

it('summarises attendance over the cycle on a proposal', function () {
    $e = incPerson(['next_increment_month' => '2027-01']);
    salaryProfile($e, 60000, from: '2025-03-10');
    foreach (['2026-08-03' => 'late', '2026-09-01' => 'late', '2026-10-05' => 'absent', '2026-06-01' => 'absent', '2026-12-01' => 'late'] as $date => $status) {
        Attendance::factory()->create(['employee_id' => $e->id, 'date' => $date, 'status' => $status]);
    }

    $p = incProposal($e, ['effective_month' => '2027-01']);

    // Six months before January 2027 is July 2026; up to today (the month before is not over yet).
    expect($p->attendance)->toBe(['from' => '2026-07-01', 'to' => '2026-12-04', 'late' => 3, 'absent' => 1, 'half_day' => 0, 'on_leave' => 0]);
});

// ---------------------------------------------------------------- settings

it('saves the increment settings for HR and refuses a bad scale', function () {
    $scale = [
        ['label' => 'Poor', 'bp' => 0], ['label' => 'Fair', 'bp' => 400], ['label' => 'Good', 'bp' => 700],
        ['label' => 'Great', 'bp' => 1000], ['label' => 'Star', 'bp' => 1500],
    ];

    $this->actingAs(userWithRole('hr'))->put('/hrm-settings/increments', ['cycle_months' => 12, 'scale' => $scale])->assertSessionHasNoErrors();

    expect(IncrementSchedule::cycleMonths())->toBe(12)
        ->and(IncrementSchedule::scale()[4])->toBe(['rating' => 5, 'label' => 'Star', 'bp' => 1500]);

    $this->actingAs(userWithRole('hr'))->put('/hrm-settings/increments', ['scale' => array_slice($scale, 0, 4)])->assertSessionHasErrors('scale');
    $this->actingAs(userWithRole('hr'))->put('/hrm-settings/increments', ['default_bp' => '8.5'])->assertSessionHasErrors('default_bp');

    $manager = userWithRole('manager');
    $this->actingAs($manager)->put('/hrm-settings/increments', ['cycle_months' => 3])->assertForbidden();
});

// ---------------------------------------------------------------- dashboard and reminders

it('shows HR and Admin who is due this month and within the window on the dashboard, nobody else', function () {
    incPerson(['first_name' => 'Now', 'next_increment_month' => '2026-12']);
    incPerson(['first_name' => 'Soon', 'next_increment_month' => '2027-01']);
    incPerson(['first_name' => 'Later', 'next_increment_month' => '2027-04']);

    $card = IncrementRoster::dashboard('2026-12-04');

    expect($card['window_days'])->toBe(30)
        ->and($card['due_count'])->toBe(1)
        ->and($card['upcoming_count'])->toBe(1)
        ->and(array_column($card['people'], 'due_month'))->toBe(['2026-12', '2027-01'])
        ->and($card['people'][1]['days'])->toBe(28)
        ->and($card['people'][0])->not->toHaveKey('basic');

    $this->actingAs(userWithRole('hr'))->get('/dashboard')->assertOk()
        ->assertInertia(fn ($p) => $p->has('increments.people', 2)->where('increments.due_count', 1)->missing('waitingReviews'));

    foreach (['manager', 'employee'] as $role) {
        $user = userWithRole($role);
        employeeFor($user);
        $this->actingAs($user)->get('/dashboard')->assertOk()->assertInertia(fn ($p) => $p->missing('increments'));
    }
});

it('mails HR and Admin once per person and due month', function () {
    Mail::fake();
    $hr = userWithRole('hr');
    $admin = userWithRole('admin');
    incPerson(['first_name' => 'Now', 'next_increment_month' => '2026-12']);
    incPerson(['first_name' => 'Later', 'next_increment_month' => '2027-06']);

    $this->artisan('hrm:increments-remind')->assertSuccessful();

    Mail::assertQueued(IncrementsDue::class, 2);
    Mail::assertQueued(IncrementsDue::class, fn (IncrementsDue $m) => $m->hasTo($hr->email) && count($m->people) === 1 && $m->people[0]['due_month'] === '2026-12');
    Mail::assertQueued(IncrementsDue::class, fn (IncrementsDue $m) => $m->hasTo($admin->email));

    $this->artisan('hrm:increments-remind')->assertSuccessful();
    Mail::assertQueued(IncrementsDue::class, 2);
});

// ---------------------------------------------------------------- removed screens

it('no longer has the KPI and review screens', function () {
    $admin = userWithRole('admin');
    employeeFor($admin);

    foreach (['/performance/kpis', '/performance/reviews', '/performance/reviews/1', '/performance/cycles/1', '/my/reviews'] as $url) {
        $this->actingAs($admin)->get($url)->assertNotFound();
    }

    $this->actingAs($admin)->post('/performance/kpis', [])->assertNotFound();

    expect(Permission::query()->whereIn('name', ['performance.manage', 'performance.review-team'])->exists())->toBeFalse();
});

it('shows the person their own increment history without amounts', function () {
    $user = userWithRole('employee');
    $e = employeeFor($user, ['joining_date' => '2025-03-10']);
    salaryProfile($e, 60000, from: '2025-03-10');
    app(IncrementDecisions::class)->approve(userWithRole('admin'), incProposal($e));

    $this->actingAs($user)->get('/my/profile')->assertOk()
        ->assertInertia(fn ($p) => $p->where('employee.increments.items.0.status', 'approved')
            ->where('employee.increments.items.0.bp', 1000)
            ->missing('employee.increments.items.0.new_basic')
            ->missing('employee.increments.url'));
});
