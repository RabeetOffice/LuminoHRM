<?php

namespace App\Http\Requests\Growth;

use App\Http\Requests\SalaryProfileRequest;
use App\Support\Growth\IncrementSchedule;
use App\Support\Payroll\Money;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A proposed increment (POST /growth/increments/{employee}). The new basic is typed in WHOLE rupees (the page works it
 * out from a percentage or an amount) and turned into paisa here; the sales achieved is whole units of the target's
 * currency. Whether the month is open and who may propose: IncrementDecisions.
 *
 *   rating            optional, 1 to the number of steps on the scale (Settings > Increments)
 *   strengths         at most 2000
 *   improvements      at most 2000
 *   new_basic         integer rupees 1 to 99,999,999
 *   effective_month   required Y-m
 *   sales_achieved    optional integer 0 to 999,999,999
 */
class IncrementRequest extends FormRequest
{
    /** Access: can:increments.manage on the route; not one's own record (IncrementDecisions). */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        foreach (['strengths', 'improvements', 'effective_month'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $merge[$field] = trim($value) === '' ? null : trim($value);
            }
        }

        $this->merge($merge);
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'rating' => ['nullable', 'integer', 'min:1', 'max:'.max(1, count(IncrementSchedule::scale()))],
            'strengths' => ['nullable', 'string', 'max:2000'],
            'improvements' => ['nullable', 'string', 'max:2000'],
            'new_basic' => ['bail', 'required', 'integer', 'min:1', 'max:'.SalaryProfileRequest::MAX_RUPEES],
            'effective_month' => ['bail', 'required', 'string', 'date_format:Y-m'],
            'sales_achieved' => ['nullable', 'integer', 'min:0', 'max:999999999'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'new_basic.required' => 'Enter the new basic salary.',
            'effective_month.date_format' => 'The effective month must look like 2027-01.',
        ];
    }

    /**
     * What IncrementDecisions::propose takes: money in paisa.
     *
     * @return array{rating: int|null, strengths: string|null, improvements: string|null, new_basic: int, effective_month: string, sales_achieved: int|null}
     */
    public function incrementData(): array
    {
        $data = $this->validated();

        return [
            'rating' => isset($data['rating']) ? (int) $data['rating'] : null,
            'strengths' => $data['strengths'] ?? null,
            'improvements' => $data['improvements'] ?? null,
            'new_basic' => Money::rupees((int) $data['new_basic']),
            'effective_month' => (string) $data['effective_month'],
            'sales_achieved' => isset($data['sales_achieved']) ? (int) $data['sales_achieved'] : null,
        ];
    }
}
