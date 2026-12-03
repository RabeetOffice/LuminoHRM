<?php

namespace App\Http\Requests\Assets;

use App\Actions\Assets\AssignAsset;
use App\Actions\Assets\ReturnAsset;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Move an asset to someone else: who gets it, the day ("Y-m-d", both the return and the new hand-over), the condition it
 * comes back in, a note on the return and a note on the new hand-over (both optional), and the hand-over the dialog was
 * opened for (`assignment_id`, optional: a move is refused when the asset changed hands since). The holder, the people's
 * status and the date bounds are decided by TransferAsset under the locks.
 */
class TransferAssetRequest extends FormRequest
{
    /** Access is enforced by the can:assets.assign route middleware; both people's scope by the controller. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'transferred_on' => ['required', 'date_format:Y-m-d'],
            'return_condition' => ['required', 'string', Rule::in(config('hrm.assets.conditions'))],
            'return_note' => ['nullable', 'string', 'max:'.AssignAsset::NOTE_MAX],
            'note' => ['nullable', 'string', 'max:'.AssignAsset::NOTE_MAX],
            'assignment_id' => ['nullable', 'integer'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'employee_id.required' => 'Choose who gets the asset.',
            'employee_id.exists' => 'Choose who gets the asset.',
            'transferred_on.required' => 'Enter the day the asset changed hands.',
            'transferred_on.date_format' => 'Enter the day the asset changed hands.',
            'return_condition.required' => ReturnAsset::BAD_CONDITION,
            'return_condition.in' => ReturnAsset::BAD_CONDITION,
            'return_note.max' => AssignAsset::NOTE_TOO_LONG,
            'note.max' => AssignAsset::NOTE_TOO_LONG,
        ];
    }
}
