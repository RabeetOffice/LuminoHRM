<?php

namespace App\Actions\Assets;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\Employee;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Move an asset from the person who holds it to someone else: a return and a new hand-over on the same day, in ONE
 * transaction (DB::transaction(fn, 3)), so the asset is never left half-moved:
 *   1. a plain read of the asset's open assignment (to know who holds it, and which rows to lock);
 *   2. both employee rows FOR UPDATE in ascending id (the import's order for several people), 3. the asset row FOR UPDATE
 *      (plan lock order: employees first, then the asset);
 *   4. the open assignment re-read FOR UPDATE: refused when it is no longer open or no longer the same holder.
 * Then ReturnAsset::within() (the asset comes back `available` in the condition given) and AssignAsset::within() (to the
 * new person, condition_out = that condition): every rule of a return and of an assign applies unchanged, and any refusal
 * rolls both back.
 *
 *   app(TransferAsset::class)->handle($hr, $asset, $ali, '2026-11-26', 'good', 'Screen scratched', 'Charger included');
 *
 * $expectedAssignmentId (the hand-over the dialog was opened for) refuses the move when the asset changed hands since.
 *
 * Refusals (ValidationException): [asset] not assigned to anyone / changed hands since; [employee_id] the same person who
 * holds it, not active or on probation, final settlement approved; [transferred_on] not a date, in the future, before the
 * current hand-over or before the new person joined; [return_condition] not a condition; [return_note] / [note] longer
 * than 500 characters. The return's and the assign's own keys (returned_on, assigned_on, assignment) are reported on these.
 *
 * Audit: the return's `Asset returned` (subject the old holder) and the assign's `Asset assigned` (subject the new one),
 * plus `Asset transferred` (area assets, subject the asset): asset_id, code, asset_name, from_employee_id, from, to_employee_id,
 * to, transferred_on, return_condition.
 */
class TransferAsset
{
    public const NOT_ASSIGNED = 'This asset is not with anyone, so there is nothing to transfer. Assign it instead.';

    public const CHANGED_HANDS = 'This asset changed hands since you opened this. Reload the page and try again.';

    public static function samePersonMessage(string $name): string
    {
        return "{$name} already has this asset. Choose someone else.";
    }

    public function handle(
        User $by,
        Asset $asset,
        Employee $to,
        string $transferredOn,
        string $returnCondition,
        ?string $returnNote,
        ?string $note,
        ?int $expectedAssignmentId = null,
    ): AssetAssignment {
        $assetId = $asset->getKey();
        $toId = $to->getKey();

        try {
            return DB::transaction(function () use ($by, $assetId, $toId, $transferredOn, $returnCondition, $returnNote, $note, $expectedAssignmentId): AssetAssignment {
                $ref = AssetAssignment::query()->where('asset_id', $assetId)->open()->first(['id', 'employee_id', 'asset_id']);

                if ($ref === null) {
                    throw ValidationException::withMessages(['asset' => self::NOT_ASSIGNED]);
                }

                if ($expectedAssignmentId !== null && $ref->id !== $expectedAssignmentId) {
                    throw ValidationException::withMessages(['asset' => self::CHANGED_HANDS]);
                }

                if ($ref->employee_id === $toId) {
                    $name = (string) Employee::query()->whereKey($toId)->first()?->full_name;

                    throw ValidationException::withMessages(['employee_id' => self::samePersonMessage($name)]);
                }

                $employees = Employee::query()->whereKey([$ref->employee_id, $toId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $lockedAsset = Asset::query()->whereKey($assetId)->lockForUpdate()->firstOrFail();
                $current = AssetAssignment::query()->whereKey($ref->id)->lockForUpdate()->firstOrFail();

                $from = $employees->get($ref->employee_id);
                $toLocked = $employees->get($toId);

                if ($from === null || $toLocked === null || ! $current->isOpen() || $current->employee_id !== $ref->employee_id) {
                    throw ValidationException::withMessages(['asset' => self::CHANGED_HANDS]);
                }

                app(ReturnAsset::class)->within($by, $current, $lockedAsset, $from, $transferredOn, $returnCondition, 'available', $returnNote);
                $assignment = app(AssignAsset::class)->within($by, $lockedAsset, $toLocked, $transferredOn, $note);

                Audit::record('assets', 'Asset transferred', $lockedAsset, [
                    'asset_id' => $lockedAsset->id,
                    'code' => $lockedAsset->asset_code,
                    'asset_name' => $lockedAsset->name,
                    'from_employee_id' => $from->id,
                    'from' => $from->full_name,
                    'to_employee_id' => $toLocked->id,
                    'to' => $toLocked->full_name,
                    'transferred_on' => trim($transferredOn),
                    'return_condition' => $returnCondition,
                ], $by);

                return $assignment;
            }, 3);
        } catch (ValidationException $e) {
            throw self::onTransferFields($e);
        }
    }

    /** The return's and the assign's own error keys, moved onto the transfer form's fields. */
    private static function onTransferFields(ValidationException $e): ValidationException
    {
        $keys = ['returned_on' => 'transferred_on', 'assigned_on' => 'transferred_on', 'assignment' => 'asset', 'next_status' => 'asset'];
        $errors = [];

        foreach ($e->errors() as $key => $messages) {
            $errors[$keys[$key] ?? $key] = $messages;
        }

        return ValidationException::withMessages($errors);
    }
}
