<?php

use App\Actions\Assets\AssignAsset;
use App\Models\Asset;
use App\Models\AssetAssignment;
use Carbon\CarbonImmutable;
use Spatie\Activitylog\Models\Activity;

// Add asset with "Give to": the asset and its hand-over in one save, or neither. And the profile's "Give an asset"
// picker (assets.available-options). "Today" is 2026-11-26 (Asia/Karachi).

require_once __DIR__.'/Support/assignment-helpers.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-26 14:00:00', 'Asia/Karachi'));
});

function agForm(array $over = []): array
{
    return array_merge([
        'name' => 'Dell Latitude',
        'asset_category_id' => assetCategory('Laptop')->id,
        'serial_number' => 'SN-1',
        'purchase_date' => '',
        'cost_rupees' => '',
        'condition' => 'new',
        'notes' => '',
    ], $over);
}

it('adds the asset and gives it to the chosen person in one save', function () {
    $hr = userWithRole('hr');
    $sara = aaPerson();

    $this->actingAs($hr)->from('/assets')->post('/assets', agForm([
        'employee_id' => $sara->id, 'assigned_on' => '2026-11-25', 'note' => 'Bag included',
    ]))->assertRedirect('/assets')->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Dell Latitude AST-0001 added and given to Sara Ahmed.');

    $asset = Asset::query()->sole();
    $assignment = AssetAssignment::query()->sole();
    expect($asset->status)->toBe('assigned')
        ->and($assignment->asset_id)->toBe($asset->id)
        ->and($assignment->employee_id)->toBe($sara->id)
        ->and($assignment->assigned_on->format('Y-m-d'))->toBe('2026-11-25')
        ->and($assignment->condition_out)->toBe('new')
        ->and($assignment->note)->toBe('Bag included')
        ->and(Activity::query()->where('description', 'Asset created')->count())->toBe(1)
        ->and(Activity::query()->where('description', 'Asset assigned')->count())->toBe(1);

    assertAssetInvariant();
});

it('adds an available asset when no one is chosen', function () {
    $this->actingAs(userWithRole('hr'))->post('/assets', agForm(['employee_id' => '', 'assigned_on' => '', 'note' => '']))
        ->assertSessionHasNoErrors()->assertSessionHas('success', 'Dell Latitude AST-0001 added.');

    expect(Asset::query()->sole()->status)->toBe('available')
        ->and(AssetAssignment::query()->count())->toBe(0);
});

it('saves neither the asset nor the hand-over when the hand-over is refused', function (array $handOver, string $key, ?string $message) {
    $hr = userWithRole('hr');
    $person = aaPerson(['first_name' => 'Omar', 'last_name' => 'Khan', 'joining_date' => '2026-03-02']);
    $handOver['employee_id'] = match ($handOver['employee_id']) {
        'person' => $person->id,
        'inactive' => aaPerson(['first_name' => 'Omar', 'last_name' => 'Khan', 'status' => 'inactive'])->id,
        default => $handOver['employee_id'],
    };

    $response = $this->actingAs($hr)->post('/assets', agForm($handOver));

    $message === null ? $response->assertSessionHasErrors($key) : $response->assertSessionHasErrors([$key => $message]);
    expect(Asset::query()->count())->toBe(0)
        ->and(AssetAssignment::query()->count())->toBe(0)
        ->and(Activity::query()->where('log_name', 'assets')->count())->toBe(0);
})->with([
    'not active' => [['employee_id' => 'inactive', 'assigned_on' => '2026-11-26'], 'employee_id', 'Omar Khan is not an active employee, so assets cannot be given to them.'],
    'unknown person' => [['employee_id' => 999999, 'assigned_on' => '2026-11-26'], 'employee_id', null],
    'in the future' => [['employee_id' => 'person', 'assigned_on' => '2026-11-27'], 'assigned_on', AssignAsset::FUTURE],
    'before joining' => [['employee_id' => 'person', 'assigned_on' => '2026-03-01'], 'assigned_on', 'The assigned date cannot be before Omar Khan joined (2 Mar 2026).'],
    'no date' => [['employee_id' => 'person', 'assigned_on' => ''], 'assigned_on', AssignAsset::BAD_DATE],
    'note too long' => [['employee_id' => 'person', 'assigned_on' => '2026-11-26', 'note' => str_repeat('x', 501)], 'note', AssignAsset::NOTE_TOO_LONG],
]);

it('ignores the hand-over fields on an edit', function () {
    $asset = assetRow(['name' => 'Old name']);

    $this->actingAs(userWithRole('hr'))->put("/assets/{$asset->id}", agForm([
        'name' => 'New name', 'serial_number' => '', 'employee_id' => aaPerson()->id, 'assigned_on' => '2026-11-26',
    ]))->assertSessionHasNoErrors();

    expect($asset->refresh()->name)->toBe('New name')
        ->and($asset->status)->toBe('available')
        ->and(AssetAssignment::query()->count())->toBe(0);
});

it('answers 403 to Managers and Employees and adds nothing', function (string $role) {
    $user = userWithRole($role);
    $me = employeeFor($user);

    $this->actingAs($user)->post('/assets', agForm(['employee_id' => $me->id, 'assigned_on' => '2026-11-26']))->assertForbidden();

    expect(Asset::query()->count())->toBe(0);
})->with(['manager', 'employee']);

// ---------------------------------------------------------------- the profile's "Give an asset" picker

it('lists only available assets, with the category and no cost, and searches', function () {
    $dell = assetRow(['asset_code' => 'AST-0001', 'name' => 'Dell Latitude', 'cost' => 15_000_000]);
    assetRow(['asset_code' => 'AST-0002', 'name' => 'Office chair', 'category' => 'Furniture']);
    assetRow(['asset_code' => 'AST-0003', 'name' => 'Broken Dell', 'status' => 'in_repair']);
    assignedAsset(aaPerson(), ['asset_code' => 'AST-0004', 'name' => 'Dell held']);

    $all = $this->actingAs(userWithRole('hr'))->getJson('/assets/available-options')->assertOk()->json();

    expect(array_column($all['assets'], 'code'))->toBe(['AST-0001', 'AST-0002'])
        ->and($all['truncated'])->toBeFalse()
        ->and($all['assets'][0])->toBe([
            'id' => $dell->id, 'code' => 'AST-0001', 'name' => 'Dell Latitude', 'category' => 'Laptop',
            'serial_number' => $dell->serial_number, 'condition' => $dell->condition,
        ]);

    $found = $this->actingAs(userWithRole('admin'))->getJson('/assets/available-options?q=dell')->assertOk()->json();
    expect(array_column($found['assets'], 'code'))->toBe(['AST-0001']);
});

it('gives an asset from the profile through the assign route', function () {
    $hr = userWithRole('hr');
    $sara = aaPerson();
    $asset = assetRow(['asset_code' => 'AST-0001', 'name' => 'Dell Latitude']);

    $this->actingAs($hr)->from("/employees/{$sara->id}")->post("/assets/{$asset->id}/assign", [
        'employee_id' => $sara->id, 'assigned_on' => '2026-11-26', 'note' => '',
    ])->assertRedirect("/employees/{$sara->id}")->assertSessionHas('success', 'Dell Latitude AST-0001 assigned to Sara Ahmed.');

    expect($asset->refresh()->status)->toBe('assigned');
});

it('keeps the picker from Managers and Employees', function (string $role) {
    $user = userWithRole($role);
    employeeFor($user);
    assetRow();

    $this->actingAs($user)->getJson('/assets/available-options')->assertForbidden();
})->with(['manager', 'employee']);
