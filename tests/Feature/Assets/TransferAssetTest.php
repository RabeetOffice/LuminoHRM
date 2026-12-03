<?php

use App\Actions\Assets\AssignAsset;
use App\Actions\Assets\TransferAsset;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\Employee;
use Carbon\CarbonImmutable;
use Spatie\Activitylog\Models\Activity;

// Transfer: a return and a new hand-over in one transaction. "Today" is 2026-11-26 (Asia/Karachi).

require_once __DIR__.'/Support/assignment-helpers.php';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-26 14:00:00', 'Asia/Karachi'));
});

/** @return array{0: Employee, 1: Employee, 2: Asset} Ali holds Dell Latitude AST-0004 since 2026-11-10; Sara is free. */
function taSetup(): array
{
    $ali = aaPerson(['first_name' => 'Ali', 'last_name' => 'Raza']);
    $sara = aaPerson();
    $asset = assignedAsset($ali, ['asset_code' => 'AST-0004', 'name' => 'Dell Latitude', 'condition' => 'good', 'assigned_on' => '2026-11-10']);

    return [$ali, $sara, $asset];
}

it('moves the asset: the old hand-over closed, a new one open, both in the history, three audit entries', function () {
    $hr = userWithRole('hr');
    [$ali, $sara, $asset] = taSetup();
    $old = AssetAssignment::query()->sole();

    $new = app(TransferAsset::class)->handle($hr, $asset, $sara, '2026-11-25', 'fair', ' Scratched lid ', 'Charger included', $old->id);

    $old->refresh();
    $new->refresh();
    expect($old->returned_on->format('Y-m-d'))->toBe('2026-11-25')
        ->and($old->return_condition)->toBe('fair')
        ->and($old->return_note)->toBe('Scratched lid')
        ->and($old->returned_by)->toBe($hr->id)
        ->and($new->employee_id)->toBe($sara->id)
        ->and($new->assigned_on->format('Y-m-d'))->toBe('2026-11-25')
        ->and($new->condition_out)->toBe('fair')
        ->and($new->note)->toBe('Charger included')
        ->and($new->returned_on)->toBeNull()
        ->and($asset->refresh()->status)->toBe('assigned')
        ->and($asset->condition)->toBe('fair')
        ->and(AssetAssignment::query()->where('asset_id', $asset->id)->count())->toBe(2);

    $returned = Activity::query()->where('description', 'Asset returned')->sole();
    $assigned = Activity::query()->where('description', 'Asset assigned')->sole();
    $moved = Activity::query()->where('description', 'Asset transferred')->sole();
    expect($returned->subject_id)->toBe($ali->id)
        ->and($assigned->subject_id)->toBe($sara->id)
        ->and($moved->log_name)->toBe('assets')
        ->and($moved->subject_type)->toBe(Asset::class)
        ->and($moved->subject_id)->toBe($asset->id)
        ->and($moved->causer_id)->toBe($hr->id)
        ->and($moved->properties->all())->toMatchArray([
            'code' => 'AST-0004', 'asset_name' => 'Dell Latitude',
            'from_employee_id' => $ali->id, 'from' => 'Ali Raza',
            'to_employee_id' => $sara->id, 'to' => 'Sara Ahmed',
            'transferred_on' => '2026-11-25', 'return_condition' => 'fair',
        ]);

    assertAssetInvariant();
});

it('refuses a transfer to the person who already holds it', function () {
    [$ali, , $asset] = taSetup();

    expect(aaRefusal(fn () => app(TransferAsset::class)->handle(userWithRole('hr'), $asset, $ali, '2026-11-26', 'good', null, null)))
        ->toBe(['employee_id' => 'Ali Raza already has this asset. Choose someone else.'])
        ->and(AssetAssignment::query()->sole()->returned_on)->toBeNull()
        ->and(Activity::query()->where('log_name', 'assets')->count())->toBe(0);
});

it('refuses to transfer an asset nobody holds', function () {
    $asset = assetRow();

    expect(aaRefusal(fn () => app(TransferAsset::class)->handle(userWithRole('hr'), $asset, aaPerson(), '2026-11-26', 'good', null, null)))
        ->toBe(['asset' => TransferAsset::NOT_ASSIGNED])
        ->and(AssetAssignment::query()->count())->toBe(0)
        ->and($asset->refresh()->status)->toBe('available');
});

it('refuses when the asset changed hands since the dialog opened', function () {
    [, $sara, $asset] = taSetup();

    expect(aaRefusal(fn () => app(TransferAsset::class)->handle(userWithRole('hr'), $asset, $sara, '2026-11-26', 'good', null, null, 999999)))
        ->toBe(['asset' => TransferAsset::CHANGED_HANDS])
        ->and(AssetAssignment::query()->sole()->returned_on)->toBeNull();
});

it('refuses a person who cannot receive assets and leaves the old hand-over open', function (string $status) {
    [, , $asset] = taSetup();
    $gone = aaPerson(['first_name' => 'Omar', 'last_name' => 'Khan', 'status' => $status]);

    expect(aaRefusal(fn () => app(TransferAsset::class)->handle(userWithRole('hr'), $asset, $gone, '2026-11-26', 'good', null, null)))
        ->toBe(['employee_id' => AssignAsset::notActiveMessage('Omar Khan')])
        ->and(AssetAssignment::query()->sole()->returned_on)->toBeNull()
        ->and($asset->refresh()->status)->toBe('assigned')
        ->and($asset->condition)->toBe('good')
        ->and(Activity::query()->where('log_name', 'assets')->count())->toBe(0);

    assertAssetInvariant();
})->with(['inactive', 'resigned', 'terminated']);

it('reports the date rules of both halves on transferred_on', function (string $date, string $message) {
    [, , $asset] = taSetup();
    $late = aaPerson(['first_name' => 'Hina', 'last_name' => 'Shah', 'joining_date' => '2026-11-20']);

    expect(aaRefusal(fn () => app(TransferAsset::class)->handle(userWithRole('hr'), $asset, $late, $date, 'good', null, null)))
        ->toBe(['transferred_on' => $message])
        ->and(AssetAssignment::query()->sole()->returned_on)->toBeNull();
})->with([
    'before the current hand-over' => ['2026-11-09', 'The return date cannot be before it was handed over (10 Nov 2026).'],
    'before the new person joined' => ['2026-11-15', 'The assigned date cannot be before Hina Shah joined (20 Nov 2026).'],
    'in the future' => ['2026-11-27', 'The return date cannot be in the future.'],
]);

// ---------------------------------------------------------------- routes

it('transfers through the route with a flash naming the asset and the new holder', function (string $role) {
    [, $sara, $asset] = taSetup();
    $old = AssetAssignment::query()->sole();

    $this->actingAs(userWithRole($role))->from('/assets')->post("/assets/{$asset->id}/transfer", [
        'employee_id' => $sara->id, 'transferred_on' => '2026-11-26', 'return_condition' => 'good',
        'return_note' => '', 'note' => '', 'assignment_id' => $old->id,
    ])->assertRedirect('/assets')->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Dell Latitude AST-0004 transferred to Sara Ahmed.');

    expect(AssetAssignment::query()->where('asset_id', $asset->id)->open()->sole()->employee_id)->toBe($sara->id);
})->with(['hr', 'admin']);

it('shows the refusals as form errors on the route', function () {
    $hr = userWithRole('hr');
    [$ali, , $asset] = taSetup();

    $this->actingAs($hr)->post("/assets/{$asset->id}/transfer", ['employee_id' => $ali->id, 'transferred_on' => '2026-11-26', 'return_condition' => 'good'])
        ->assertSessionHasErrors(['employee_id' => 'Ali Raza already has this asset. Choose someone else.']);
    $this->actingAs($hr)->post("/assets/{$asset->id}/transfer", ['employee_id' => aaPerson()->id, 'transferred_on' => '26/11/2026', 'return_condition' => 'good'])
        ->assertSessionHasErrors('transferred_on');
    $this->actingAs($hr)->post("/assets/{$asset->id}/transfer", ['employee_id' => aaPerson()->id, 'transferred_on' => '2026-11-26', 'return_condition' => 'shiny'])
        ->assertSessionHasErrors('return_condition');
    $this->actingAs($hr)->post('/assets/'.assetRow()->id.'/transfer', ['employee_id' => aaPerson()->id, 'transferred_on' => '2026-11-26', 'return_condition' => 'good'])
        ->assertSessionHasErrors(['asset' => TransferAsset::NOT_ASSIGNED]);

    expect(AssetAssignment::query()->sole()->returned_on)->toBeNull();
});

it('answers 403 to Managers and Employees and moves nothing', function (string $role) {
    $user = userWithRole($role);
    $me = employeeFor($user);
    [, , $asset] = taSetup();

    $this->actingAs($user)->post("/assets/{$asset->id}/transfer", [
        'employee_id' => $me->id, 'transferred_on' => '2026-11-26', 'return_condition' => 'good',
    ])->assertForbidden();

    expect(AssetAssignment::query()->sole()->returned_on)->toBeNull()
        ->and(Activity::query()->where('log_name', 'assets')->count())->toBe(0);
})->with(['manager', 'employee']);
