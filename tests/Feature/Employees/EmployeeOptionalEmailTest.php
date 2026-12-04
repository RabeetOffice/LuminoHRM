<?php

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\SetPasswordNotification;
use Illuminate\Support\Facades\Notification;
use Spatie\Activitylog\Models\Activity;

/** A valid payload for POST /employees without a company email, merged with $overrides. */
function oePayload(array $overrides = []): array
{
    $dept = Department::factory()->create();
    $desig = Designation::factory()->create(['department_id' => $dept->id]);

    return array_merge([
        'first_name' => 'Noor', 'last_name' => 'Ali', 'email' => '',
        'department_id' => $dept->id, 'designation_id' => $desig->id,
        'joining_date' => '2024-03-01', 'employment_type' => 'full_time', 'status' => 'active', 'role' => 'employee',
    ], $overrides);
}

/** The payload an edit form posts for $employee, merged with $overrides. */
function oeEditPayload(Employee $employee, array $overrides = []): array
{
    return array_merge([
        'employee_code' => $employee->employee_code, 'first_name' => $employee->first_name, 'last_name' => $employee->last_name, 'email' => $employee->email,
        'department_id' => $employee->department_id, 'designation_id' => $employee->designation_id,
        'joining_date' => $employee->joining_date->format('Y-m-d'), 'employment_type' => $employee->employment_type, 'role' => 'employee',
    ], $overrides);
}

beforeEach(function () {
    Notification::fake();
});

it('creates an employee without a company email: no login, no mail, no error', function () {
    $this->actingAs(userWithRole('hr'))->post('/employees', oePayload())->assertSessionHasNoErrors()->assertRedirect();

    $employee = Employee::sole();
    expect($employee->email)->toBeNull()
        ->and(User::where('employee_id', $employee->id)->count())->toBe(0);
    Notification::assertNothingSent();
});

it('still makes the login and sends the link when the email is given', function () {
    $this->actingAs(userWithRole('hr'))->post('/employees', oePayload(['email' => 'Noor@Corp.test']))->assertSessionHasNoErrors();

    $employee = Employee::sole();
    $user = User::where('employee_id', $employee->id)->sole();
    expect($employee->email)->toBe('noor@corp.test')->and($user->email)->toBe('noor@corp.test');
    Notification::assertSentTo($user, SetPasswordNotification::class);
});

it('allows several employees without an email but not a duplicate email', function () {
    $hr = userWithRole('hr');
    $this->actingAs($hr)->post('/employees', oePayload(['cnic' => '4220112345671']))->assertSessionHasNoErrors();
    $this->actingAs($hr)->post('/employees', oePayload(['cnic' => '4220112345672']))->assertSessionHasNoErrors();

    expect(Employee::whereNull('email')->count())->toBe(2);

    $this->actingAs($hr)->post('/employees', oePayload(['email' => 'dup@corp.test']))->assertSessionHasNoErrors();
    $this->actingAs($hr)->post('/employees', oePayload(['email' => 'DUP@corp.test']))->assertSessionHasErrors('email');
});

it('creates the login when an email is added later', function () {
    $hr = userWithRole('hr');
    $employee = Employee::factory()->create(['email' => null]);

    $this->actingAs($hr)->put("/employees/{$employee->id}", oeEditPayload($employee, ['email' => 'later@corp.test', 'role' => 'manager']))
        ->assertSessionHasNoErrors();

    $user = User::where('employee_id', $employee->id)->sole();
    expect($employee->fresh()->email)->toBe('later@corp.test')
        ->and($user->email)->toBe('later@corp.test')
        ->and($user->hasRole('manager'))->toBeTrue()
        ->and($user->is_active)->toBeTrue();
    Notification::assertSentTo($user, SetPasswordNotification::class);
});

it('disables and unlinks the login when the email is cleared, and audits it', function () {
    $hr = userWithRole('hr');
    $user = userWithRole('employee');
    $employee = employeeFor($user);

    $this->actingAs($hr)->put("/employees/{$employee->id}", oeEditPayload($employee, ['email' => '']))->assertSessionHasNoErrors();

    $user->refresh();
    expect($employee->fresh()->email)->toBeNull()
        ->and($user->employee_id)->toBeNull()
        ->and($user->is_active)->toBeFalse();
    expect(Activity::where('log_name', 'users')->where('description', 'like', 'Login unlinked%')->count())->toBe(1)
        ->and(Activity::where('log_name', 'users')->where('description', 'Account disabled')->count())->toBe(1)
        ->and(Activity::where('log_name', 'employees')->where('description', 'Employee updated')->count())->toBe(1);
});

it('gives the sign-in back when the cleared email is added again, but not to someone who has left', function (string $status, bool $active) {
    $hr = userWithRole('hr');
    $user = userWithRole('employee');
    $employee = employeeFor($user);
    $email = $employee->email;

    $this->actingAs($hr)->put("/employees/{$employee->id}", oeEditPayload($employee, ['email' => '']))->assertSessionHasNoErrors();
    expect($user->fresh()->is_active)->toBeFalse();

    $employee->forceFill(['status' => $status])->save();
    $this->actingAs($hr)->put("/employees/{$employee->id}", oeEditPayload($employee->fresh(), ['email' => $email]))->assertSessionHasNoErrors();

    $user->refresh();
    expect($user->employee_id)->toBe($employee->id)
        ->and($user->is_active)->toBe($active);
})->with([['active', true], ['probation', true], ['resigned', false]]);

it('keeps a released login off when its email is given to a different person', function () {
    $hr = userWithRole('hr');
    $user = userWithRole('employee');
    $first = employeeFor($user);
    $email = $first->email;
    $this->actingAs($hr)->put("/employees/{$first->id}", oeEditPayload($first, ['email' => '']))->assertSessionHasNoErrors();

    // The previous holder may still know the password: the new person gets the login linked, but not switched on.
    $other = Employee::factory()->create(['email' => null]);
    $this->actingAs($hr)->put("/employees/{$other->id}", oeEditPayload($other, ['email' => $email]))->assertSessionHasNoErrors();

    $user->refresh();
    expect($user->employee_id)->toBe($other->id)->and($user->is_active)->toBeFalse();
});

it('lets only an Admin clear the email of an Admin or HR login', function () {
    $target = userWithRole('hr');
    $employee = employeeFor($target);

    $this->actingAs(userWithRole('hr'))->put("/employees/{$employee->id}", oeEditPayload($employee, ['email' => '', 'role' => 'hr']))->assertSessionHasErrors('email');
    expect($employee->fresh()->email)->not->toBeNull()->and($target->fresh()->is_active)->toBeTrue();

    $this->actingAs(userWithRole('admin'))->put("/employees/{$employee->id}", oeEditPayload($employee, ['email' => '', 'role' => 'hr']))->assertSessionHasNoErrors();
    expect($employee->fresh()->email)->toBeNull()->and($target->fresh()->is_active)->toBeFalse();
});

it('refuses an Admin clearing the email of their own login and saves nothing', function () {
    $admin = userWithRole('admin');
    $employee = employeeFor($admin);

    $this->actingAs($admin)->put("/employees/{$employee->id}", oeEditPayload($employee, ['email' => '']))->assertSessionHas('error');

    expect($employee->fresh()->email)->toBe($admin->email)->and($admin->fresh()->is_active)->toBeTrue()->and($admin->fresh()->employee_id)->toBe($employee->id);
});

it('keeps the email change behaviour for an existing login', function () {
    $hr = userWithRole('hr');
    $user = userWithRole('employee');
    $employee = employeeFor($user);

    $this->actingAs($hr)->put("/employees/{$employee->id}", oeEditPayload($employee, ['email' => 'renamed@corp.test']))->assertSessionHasNoErrors();

    expect($user->fresh()->email)->toBe('renamed@corp.test')->and($user->fresh()->employee_id)->toBe($employee->id)->and($user->fresh()->is_active)->toBeTrue();
});

it('lists, searches and shows an employee without an email', function () {
    $admin = userWithRole('admin');
    $employee = Employee::factory()->create(['email' => null, 'first_name' => 'Zainab']);

    $this->actingAs($admin)->get('/employees?search=Zainab')->assertOk();
    $this->actingAs($admin)->get("/employees/{$employee->id}")->assertOk();
    $this->actingAs($admin)->get("/employees/{$employee->id}/edit")->assertOk();
});
