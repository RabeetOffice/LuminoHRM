<?php

namespace App\Http\Requests;

use App\Actions\Employees\SheetUpdateEmployees;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Saving the employees sheet (SheetUpdateEmployees). Authorisation: employees.manage (the edit route's permission; the
 * route checks it too). Only the SHAPE is checked here: `edits` is employee id => {field => value}, at most MAX people,
 * only the sheet's fields, scalar values. The values themselves go through EmployeeRules, per person, in the action.
 */
class EmployeeSheetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('employees.manage') ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $max = SheetUpdateEmployees::MAX;

        return [
            'edits' => ['required', 'array', 'min:1', "max:{$max}"],
            'edits.*' => ['array:'.implode(',', SheetUpdateEmployees::FIELDS), 'min:1'],
            'edits.*.*' => ['nullable', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_array($value)) {
                    $fail('This value is not valid.');
                }
            }],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $max = SheetUpdateEmployees::MAX;

        return [
            'edits.required' => 'There is nothing to save.',
            'edits.min' => 'There is nothing to save.',
            'edits.max' => "Edit at most {$max} employees at a time.",
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $edits = $this->input('edits');

                if (is_array($edits) && array_filter(array_keys($edits), fn (mixed $id): bool => ! ctype_digit((string) $id)) !== []) {
                    $validator->errors()->add('edits', 'The sheet sent an unknown employee. Reload it.');
                }
            },
        ];
    }

    /**
     * The edits, keyed by employee id.
     *
     * @return array<int, array<string, mixed>>
     */
    public function edits(): array
    {
        $out = [];
        $edits = $this->validated('edits');

        foreach (is_array($edits) ? $edits : [] as $id => $fields) {
            $out[(int) $id] = is_array($fields) ? $fields : [];
        }

        return $out;
    }
}
