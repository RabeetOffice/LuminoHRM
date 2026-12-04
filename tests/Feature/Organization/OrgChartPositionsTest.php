<?php

use App\Models\Employee;
use App\Models\OrgChartPosition;
use App\Models\User;
use Spatie\Activitylog\Models\Activity;

/** An active employee (the factory's department and designation) with the given manager. */
function ocpPerson(string $first, ?Employee $manager = null): Employee
{
    return Employee::factory()->create([
        'first_name' => $first,
        'last_name' => 'Place',
        'manager_id' => $manager?->id,
        'status' => 'active',
    ]);
}

function ocpPut(User $by, array $positions)
{
    return test()->actingAs($by)->putJson('/organization-chart/positions', ['positions' => $positions]);
}

it('has the routes for saving and resetting the layout', function () {
    expect(route('organization-chart.positions', absolute: false))->toBe('/organization-chart/positions')
        ->and(route('organization-chart.positions.reset', absolute: false))->toBe('/organization-chart/positions');
});

it('saves card positions, updates them, and removes one sent as null', function () {
    $admin = userWithRole('admin');
    $boss = ocpPerson('Boss');
    $dua = ocpPerson('Dua', $boss);

    ocpPut($admin, [
        ['id' => $boss->id, 'x' => 320, 'y' => -48],
        ['id' => $dua->id, 'x' => 0, 'y' => 160],
    ])->assertOk()->assertJson(['saved' => 2, 'cleared' => 0]);

    expect(OrgChartPosition::query()->where('employee_id', $boss->id)->first()?->only(['x', 'y', 'updated_by']))
        ->toBe(['x' => 320, 'y' => -48, 'updated_by' => $admin->id]);

    $hr = userWithRole('hr');
    $entries = Activity::query()->count();

    ocpPut($hr, [
        ['id' => $boss->id, 'x' => 640, 'y' => 0],
        ['id' => $dua->id, 'x' => null, 'y' => null],
    ])->assertOk()->assertJson(['saved' => 1, 'cleared' => 1]);

    expect(OrgChartPosition::query()->count())->toBe(1)
        ->and(OrgChartPosition::query()->first()->only(['employee_id', 'x', 'y']))
        ->toBe(['employee_id' => $boss->id, 'x' => 640, 'y' => 0]);

    // Moving cards is not audited and changes nobody's reporting line.
    expect(Activity::query()->count())->toBe($entries)
        ->and($dua->fresh()->manager_id)->toBe($boss->id);
});

it('sends the saved layout with the chart, for the people on it', function () {
    $admin = userWithRole('admin');
    $boss = ocpPerson('Boss');
    $left = ocpPerson('Left', $boss);
    ocpPut($admin, [['id' => $boss->id, 'x' => 96, 'y' => 32], ['id' => $left->id, 'x' => 0, 'y' => 0]])->assertOk();
    $left->update(['status' => 'resigned']);

    $this->actingAs($admin)->get('/organization-chart')->assertOk()
        ->assertInertia(fn ($page) => $page->where('positions', [['id' => $boss->id, 'x' => 96, 'y' => 32]]));
});

it('refuses people who may not change reporting lines', function (string $role) {
    $user = userWithRole($role);
    employeeFor($user);
    $person = ocpPerson('Person');

    ocpPut($user, [['id' => $person->id, 'x' => 0, 'y' => 0]])->assertForbidden();
    $this->actingAs($user)->deleteJson('/organization-chart/positions')->assertForbidden();

    expect(OrgChartPosition::query()->count())->toBe(0);
})->with(['manager', 'employee']);

it('refuses guests', function () {
    $this->putJson('/organization-chart/positions', ['positions' => []])->assertUnauthorized();
    $this->deleteJson('/organization-chart/positions')->assertUnauthorized();
});

it('validates the positions', function (array $body) {
    $person = ocpPerson('Person');
    $body = array_map(fn ($row) => is_array($row) ? $row + ['id' => $person->id] : $row, $body);

    ocpPut(userWithRole('admin'), $body)->assertUnprocessable();

    expect(OrgChartPosition::query()->count())->toBe(0);
})->with([
    'nothing' => [[]],
    'x without y' => [[['x' => 10, 'y' => null]]],
    'not a number' => [[['x' => 'left', 'y' => 0]]],
    'far away' => [[['x' => 5_000_000, 'y' => 0]]],
]);

it('refuses someone who is not an employee', function () {
    $person = ocpPerson('Person');

    ocpPut(userWithRole('admin'), [
        ['id' => $person->id, 'x' => 0, 'y' => 0],
        ['id' => 999_999, 'x' => 0, 'y' => 0],
    ])->assertUnprocessable();

    expect(OrgChartPosition::query()->count())->toBe(0);
});

it('resets the layout with one audit entry', function () {
    $admin = userWithRole('admin');
    $a = ocpPerson('A');
    $b = ocpPerson('B', $a);
    ocpPut($admin, [['id' => $a->id, 'x' => 0, 'y' => 0], ['id' => $b->id, 'x' => 16, 'y' => 160]])->assertOk();

    $this->actingAs($admin)->deleteJson('/organization-chart/positions')
        ->assertOk()->assertJson(['cleared' => 2]);

    expect(OrgChartPosition::query()->count())->toBe(0);

    $entry = Activity::query()->where('description', 'Organization chart layout reset')->sole();
    expect($entry->log_name)->toBe('organization')
        ->and($entry->causer_id)->toBe($admin->id)
        ->and($entry->properties['old']['saved card positions'])->toBe(2);
});

it('drops a deleted employee\'s position with them', function () {
    $admin = userWithRole('admin');
    $keep = ocpPerson('Keep');
    $gone = ocpPerson('Gone');
    ocpPut($admin, [['id' => $keep->id, 'x' => 0, 'y' => 0], ['id' => $gone->id, 'x' => 320, 'y' => 0]])->assertOk();

    $gone->delete();

    expect(OrgChartPosition::query()->pluck('employee_id')->all())->toBe([$keep->id]);
});
