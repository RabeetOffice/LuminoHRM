<?php

namespace App\Http\Requests;

use App\Actions\Employees\BulkUpdateEmployees;
use App\Models\Designation;
use App\Models\Employee;
use App\Support\EmployeeAccess;
use App\Support\EmployeeListQuery;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The employees list's bulk edit (preview and save; BulkUpdateEmployees). Authorisation: employees.manage (the edit
 * route's permission; the route checks it too).
 *
 * The people: `ids` (the rows ticked on the page), or `all: true` with the list's `filters` (search, department_id,
 * designation_id, status), which the server applies again through EmployeeListQuery, the list's own query, so "Select
 * all 47 in Production" means the 47 rows the list shows. Never more than BulkUpdateEmployees::MAX, never anyone the
 * viewer cannot see (EmployeeAccess::scope).
 *
 * `changes`: only the fields the user chose to change (BulkUpdateEmployees::FIELDS), at least one. A new department
 * needs a designation of that department. Whether each person may take the change is the preview's per-person check.
 */
class EmployeeBulkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('employees.manage') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $max = BulkUpdateEmployees::MAX;

        return [
            'all' => ['sometimes', 'boolean'],
            'ids' => ['exclude_if:all,true', 'required', 'array', 'min:1', "max:{$max}"],
            'ids.*' => ['integer', 'distinct'],
            'filters' => ['exclude_unless:all,true', 'sometimes', 'array:search,department_id,designation_id,status'],
            // The list's own parameters; EmployeeListQuery ignores a value it does not know, as the list does.
            'filters.search' => ['nullable', 'string', 'max:255'],
            'filters.department_id' => ['nullable', 'integer'],
            'filters.designation_id' => ['nullable', 'integer'],
            'filters.status' => ['nullable', 'string'],
            'changes' => ['required', 'array:'.implode(',', BulkUpdateEmployees::FIELDS), 'min:1'],
            'changes.department_id' => ['sometimes', 'required', 'integer', 'exists:departments,id'],
            'changes.designation_id' => ['bail', 'required_with:changes.department_id', 'integer', 'exists:designations,id', $this->designationInDepartment()],
            'changes.manager_id' => ['sometimes', 'nullable', 'integer', 'exists:employees,id'],
            'changes.second_manager_id' => ['sometimes', 'nullable', 'integer', 'exists:employees,id'],
            'changes.shift_id' => ['sometimes', 'nullable', 'integer', 'exists:shifts,id'],
            'changes.employment_type' => ['sometimes', 'required', 'string', Rule::in(config('hrm.employees.employment_types'))],
            'changes.attendance_exempt' => ['sometimes', 'required', 'boolean'],
            'changes.portal_punch' => ['sometimes', 'required', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $max = BulkUpdateEmployees::MAX;

        return [
            'ids.required' => 'Choose at least one employee.',
            'ids.min' => 'Choose at least one employee.',
            'ids.max' => "Choose at most {$max} employees at a time.",
            'changes.required' => 'Choose at least one field to change.',
            'changes.min' => 'Choose at least one field to change.',
            'changes.array' => 'Only the department, designation, managers, shift, employment type and attendance settings can be changed in bulk.',
            'changes.designation_id.required_with' => 'Choose a designation in the new department.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return collect(BulkUpdateEmployees::LABELS)
            ->mapWithKeys(fn (string $label, string $field): array => ["changes.{$field}" => mb_strtolower($label)])
            ->all();
    }

    /**
     * The chosen people's ids, checked: they exist, the viewer may see them, at most MAX.
     *
     * @return list<int>
     *
     * @throws ValidationException
     */
    public function employeeIds(): array
    {
        $by = $this->user();
        $max = BulkUpdateEmployees::MAX;

        if ($this->boolean('all')) {
            $filters = $this->validated('filters') ?? [];
            // The list's own query, from its own query parameters.
            $list = EmployeeListQuery::fromRequest(Request::create('/', 'GET', is_array($filters) ? $filters : []), $by);
            $ids = array_values($list->rows()->limit($max + 1)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

            if ($ids === []) {
                throw ValidationException::withMessages(['ids' => 'No employees match these filters.']);
            }

            if (count($ids) > $max) {
                throw ValidationException::withMessages(['ids' => "Choose at most {$max} employees at a time. Narrow the filters first."]);
            }

            return $ids;
        }

        $ids = array_values(array_map('intval', $this->validated('ids')));
        $found = (new EmployeeAccess($by))->scope(Employee::query())->whereKey($ids)->count();

        if ($found !== count($ids)) {
            throw ValidationException::withMessages(['ids' => 'Some of the chosen employees no longer exist. Reload the list and choose again.']);
        }

        return $ids;
    }

    /**
     * The chosen changes, only the fields that were sent.
     *
     * @return array<string, mixed>
     */
    public function changes(): array
    {
        $changes = $this->validated('changes');

        return is_array($changes) ? $changes : [];
    }

    private function designationInDepartment(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $department = $this->input('changes.department_id');

            if (! is_scalar($department) || (string) $department === '') {
                return; // each person's own department is checked in the preview
            }

            if (! Designation::query()->whereKey($value)->where('department_id', $department)->exists()) {
                $fail('This designation does not belong to the chosen department.');
            }
        };
    }
}
