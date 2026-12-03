<?php

namespace App\Http\Requests\Assets;

use App\Actions\Assets\AssignAsset;
use App\Actions\Assets\SaveAsset;
use App\Support\Names;
use App\Support\Payroll\Money;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Add or edit an asset. The cost is typed in whole rupees (`cost_rupees`, a form field only); assetData() turns it into
 * the paisa the actions take. Access is enforced by the can:assets.assign route middleware; serial and date rules that
 * need the database or the clock are enforced by SaveAsset under its locks.
 *
 * Adding (assets.store only) may also give the new asset to someone: `employee_id`, `assigned_on` ("Y-m-d", required with
 * a person) and `note`, the assign dialog's own fields. handOver() returns them, or null when no one was chosen; the
 * person's status and the date bounds are decided by AssignAsset under the locks. An edit ignores these fields.
 */
class AssetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['name' => Names::normalise($this->input('name'))]);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:120'],
            'asset_category_id' => ['required', 'integer', Rule::exists('asset_categories', 'id')],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'purchase_date' => ['nullable', 'date_format:Y-m-d'],
            'cost_rupees' => ['nullable', 'integer', 'min:0', 'max:99999999'],
            'condition' => ['required', Rule::in(config('hrm.assets.conditions'))],
            'notes' => ['nullable', 'string', 'max:1000'],
            ...($this->adding() ? [
                'employee_id' => ['nullable', 'integer', 'exists:employees,id'],
                'assigned_on' => ['nullable', 'required_with:employee_id', 'date_format:Y-m-d'],
                'note' => ['nullable', 'string', 'max:'.AssignAsset::NOTE_MAX],
            ] : []),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'asset_category_id.required' => 'Choose a category.',
            'asset_category_id.exists' => 'Choose a category.',
            'asset_category_id.integer' => 'Choose a category.',
            'employee_id.exists' => SaveAsset::CHOOSE_PERSON,
            'employee_id.integer' => SaveAsset::CHOOSE_PERSON,
            'assigned_on.required_with' => AssignAsset::BAD_DATE,
            'assigned_on.date_format' => AssignAsset::BAD_DATE,
            'note.max' => AssignAsset::NOTE_TOO_LONG,
        ];
    }

    /**
     * What SaveAsset takes: the validated fields with the cost in paisa.
     *
     * @return array<string, mixed>
     */
    public function assetData(): array
    {
        $v = $this->validated();
        // A request without `cost_rupees` leaves the stored cost alone; one that sends it (even empty) sets or clears it.
        if ($this->has('cost_rupees')) {
            $rupees = $v['cost_rupees'] ?? null;
            $v['cost'] = $rupees === null ? null : Money::rupees((int) $rupees);
        }

        unset($v['cost_rupees'], $v['employee_id'], $v['assigned_on'], $v['note']);

        return $v;
    }

    /**
     * Who gets the new asset, or null when no one was chosen (and always on an edit).
     *
     * @return array{employee_id: int, assigned_on: string, note: ?string}|null
     */
    public function handOver(): ?array
    {
        $employeeId = $this->adding() ? $this->validated('employee_id') : null;

        if ($employeeId === null) {
            return null;
        }

        $note = $this->validated('note');

        return [
            'employee_id' => (int) $employeeId,
            'assigned_on' => (string) $this->validated('assigned_on'),
            'note' => is_string($note) ? $note : null,
        ];
    }

    private function adding(): bool
    {
        return $this->routeIs('assets.store');
    }
}
