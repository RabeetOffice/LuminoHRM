<?php

use App\Models\Employee;
use App\Models\User;
use Spatie\Activitylog\Models\Activity;

/** An active employee (the factory's department and designation) with the given manager. */
function rlPerson(string $first, ?Employee $manager = null, array $attrs = []): Employee
{
    return Employee::factory()->create(array_merge([
        'first_name' => $first,
        'last_name' => 'Line',
        'manager_id' => $manager?->id,
        'status' => 'active',
    ], $attrs));
}

function rlPatch(User $by, Employee $employee, array $body)
{
    return test()->actingAs($by)->patchJson("/organization-chart/{$employee->id}/manager", $body);
}

it('has the route organization-chart.manager', function () {
    expect(route('organization-chart.manager', 5, absolute: false))->toBe('/organization-chart/5/manager');
});

it('sets the manager and writes both audit entries', function () {
    $boss = rlPerson('Boss');
    $person = rlPerson('Person');

    rlPatch(userWithRole('hr'), $person, ['manager_id' => $boss->id])
        ->assertOk()
        ->assertJson(['changed' => true, 'manager_id' => $boss->id, 'second_manager_id' => null]);

    expect($person->fresh()->manager_id)->toBe($boss->id);

    $entry = Activity::query()->where('description', 'Reporting line changed')->latest('id')->first();
    expect($entry)->not->toBeNull()
        ->and($entry->subject_id)->toBe($person->id)
        ->and($entry->properties['old']['manager'])->toBeNull()
        ->and($entry->properties['attributes']['manager'])->toBe('Boss Line');
    // The ordinary employee edit entry is there too, with the ids.
    expect(Activity::query()->where('description', 'Employee updated')->where('subject_id', $person->id)->exists())->toBeTrue();
});

it('sets a second manager next to the first', function () {
    $boss = rlPerson('Boss');
    $other = rlPerson('Other');
    $person = rlPerson('Person', $boss);

    rlPatch(userWithRole('admin'), $person, ['second_manager_id' => $other->id])
        ->assertOk()->assertJson(['manager_id' => $boss->id, 'second_manager_id' => $other->id]);

    expect($person->fresh()->second_manager_id)->toBe($other->id);
});

it('clearing the manager clears the second manager too', function () {
    $boss = rlPerson('Boss');
    $other = rlPerson('Other');
    $person = rlPerson('Person', $boss, ['second_manager_id' => $other->id]);

    rlPatch(userWithRole('admin'), $person, ['manager_id' => null])
        ->assertOk()->assertJson(['manager_id' => null, 'second_manager_id' => null]);

    expect($person->fresh()->only(['manager_id', 'second_manager_id']))->toBe(['manager_id' => null, 'second_manager_id' => null]);
});

it('refuses a loop and saves nothing', function () {
    $top = rlPerson('Top');
    $mid = rlPerson('Mid', $top);
    $low = rlPerson('Low', $mid);

    rlPatch(userWithRole('admin'), $top, ['manager_id' => $low->id])
        ->assertUnprocessable()->assertJsonValidationErrors('manager_id');

    expect($top->fresh()->manager_id)->toBeNull();
    expect(Activity::query()->where('description', 'Reporting line changed')->exists())->toBeFalse();
});

it('refuses a loop through the second manager', function () {
    $top = rlPerson('Top');
    $low = rlPerson('Low', $top);
    $other = rlPerson('Other', $top, ['second_manager_id' => $low->id]);

    rlPatch(userWithRole('admin'), $top, ['manager_id' => $other->id])->assertUnprocessable();
});

it('refuses a person who reports to themselves', function () {
    $person = rlPerson('Person');

    rlPatch(userWithRole('admin'), $person, ['manager_id' => $person->id])
        ->assertUnprocessable()->assertJsonValidationErrors('manager_id');
});

it('refuses a second manager without a first and a manager who has left', function () {
    $boss = rlPerson('Boss');
    $gone = rlPerson('Gone', null, ['status' => 'resigned']);
    $person = rlPerson('Person');

    rlPatch(userWithRole('admin'), $person, ['second_manager_id' => $boss->id])->assertUnprocessable();
    rlPatch(userWithRole('admin'), $person, ['manager_id' => $gone->id])->assertUnprocessable();

    expect($person->fresh()->manager_id)->toBeNull();
});

it('does not write anything when nothing changes', function () {
    $boss = rlPerson('Boss');
    $person = rlPerson('Person', $boss);

    rlPatch(userWithRole('admin'), $person, ['manager_id' => $boss->id])
        ->assertOk()->assertJson(['changed' => false]);

    expect(Activity::query()->where('description', 'Reporting line changed')->exists())->toBeFalse();
});

it('needs a manager_id or second_manager_id', function () {
    rlPatch(userWithRole('admin'), rlPerson('Person'), [])->assertUnprocessable();
});

it('is refused for a manager and an employee', function () {
    $boss = rlPerson('Boss');
    $person = rlPerson('Person');

    foreach (['manager', 'employee'] as $role) {
        rlPatch(userWithRole($role), $person, ['manager_id' => $boss->id])->assertForbidden();
    }

    expect($person->fresh()->manager_id)->toBeNull();
});

it('is refused for a guest', function () {
    $person = rlPerson('Person');

    $this->patchJson("/organization-chart/{$person->id}/manager", ['manager_id' => rlPerson('Boss')->id])->assertUnauthorized();
});

it('only offers editing to people who may change reporting lines', function () {
    rlPerson('Someone');

    foreach (['admin' => true, 'hr' => true, 'manager' => false] as $role => $can) {
        $user = userWithRole($role);
        $user->employee_id ??= rlPerson("Self{$role}")->id;
        $user->save();

        $this->actingAs($user)->get('/organization-chart')->assertOk()
            ->assertInertia(fn ($page) => $page->where('canEdit', $can));
    }
});
