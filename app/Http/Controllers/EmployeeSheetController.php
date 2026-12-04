<?php

namespace App\Http\Controllers;

use App\Actions\Employees\SheetUpdateEmployees;
use App\Http\Requests\EmployeeSheetRequest;
use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Support\EmployeeAccess;
use App\Support\EmployeeListQuery;
use App\Support\EmployeeRoles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Edit as sheet" (employees.manage, the edit route's permission): the employees list's people as a spreadsheet.
 *
 *   GET  /employees/sheet  the sheet for `ids` (comma separated: the rows ticked on the list) or, without them, for every
 *                          row matching the list's filters (EmployeeListQuery, the list's own query); at most MAX people
 *   POST /employees/sheet  save the changed cells: all or nothing (SheetUpdateEmployees); 422 with "edits.{id}.{field}"
 *                          errors when any cell is refused, {data: {changed, warnings}} otherwise
 *
 * Which columns exist is decided here (`fields`), not in the page. Today every column is employees.manage's, as on the
 * edit form; a row whose account only an Admin may touch is sent `locked`.
 */
class EmployeeSheetController extends Controller
{
    public function show(Request $request): Response
    {
        $user = $request->user();
        $max = SheetUpdateEmployees::MAX;

        $ids = $this->ids($request);

        if ($ids !== null) {
            $query = (new EmployeeAccess($user))->scope(Employee::query())->whereKey($ids)
                ->orderBy('last_name')->orderBy('first_name')->orderBy('id');
            $filters = [];
        } else {
            $list = EmployeeListQuery::fromRequest($request, $user);
            $query = $list->rows();
            $filters = array_filter($list->filters(), fn (mixed $v): bool => $v !== '' && $v !== null);
        }

        $total = (clone $query)->count();
        $people = $query->with('user.roles')->limit($max)->get();

        // The people a "reports to" cell may name: who the picker offers (active, on probation), plus whoever is stored.
        $stored = $people->pluck('manager_id')->merge($people->pluck('second_manager_id'))->filter()->unique()->values()->all();
        $managers = Employee::query()
            ->where(fn (Builder $q) => $q->whereIn('status', ['active', 'probation'])->orWhereIn('id', $stored))
            ->orderBy('first_name')->orderBy('last_name')->orderBy('id')
            ->get(['id', 'employee_code', 'first_name', 'last_name'])
            ->map(fn (Employee $e): array => ['id' => $e->id, 'name' => $e->full_name, 'code' => $e->employee_code])
            ->all();

        return Inertia::render('employees/sheet', [
            'fields' => SheetUpdateEmployees::FIELDS,
            'rows' => $people->map(fn (Employee $e): array => $this->row($e, $user))->values()->all(),
            'total' => $total,
            'max' => $max,
            'options' => [
                'departments' => Department::options(),
                'designations' => Designation::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'department_id'])->all(),
                'people' => $managers,
                'shifts' => Shift::query()->orderByDesc('is_default')->orderBy('name')->orderBy('id')->get(['id', 'name', 'is_default'])->all(),
                'employmentTypes' => config('hrm.employees.employment_types'),
                'maritalStatuses' => config('hrm.employees.marital_statuses'),
                'currencies' => config('hrm.employees.sales_currencies'),
            ],
            // The list the sheet came from, filters kept, for the "Back to employees" link.
            'back' => $filters,
        ]);
    }

    public function update(EmployeeSheetRequest $request, SheetUpdateEmployees $sheet): JsonResponse
    {
        $changed = $sheet->apply($request->edits(), $request->user());

        return response()->json(['data' => ['changed' => $changed, 'warnings' => $sheet->warnings()]]);
    }

    /**
     * The ticked rows, when the list sent any: digits only, at most MAX. Null when `ids` is absent (use the filters).
     *
     * @return list<int>|null
     */
    private function ids(Request $request): ?array
    {
        $raw = $request->query('ids');

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        $ids = array_values(array_unique(array_map('intval', array_filter(explode(',', $raw), fn (string $id): bool => ctype_digit(trim($id)) && strlen(trim($id)) <= 9))));

        return array_slice($ids, 0, SheetUpdateEmployees::MAX);
    }

    /** @return array<string, mixed> */
    private function row(Employee $employee, User $user): array
    {
        return [
            'id' => $employee->id,
            'code' => $employee->employee_code,
            'name' => $employee->full_name,
            'locked' => ! EmployeeRoles::mayTouchAccount($user, $employee->user),
            'values' => [
                'department_id' => $employee->department_id,
                'designation_id' => $employee->designation_id,
                'manager_id' => $employee->manager_id,
                'second_manager_id' => $employee->second_manager_id,
                'shift_id' => $employee->shift_id,
                'employment_type' => $employee->employment_type,
                'joining_date' => $employee->joining_date->format('Y-m-d'),
                'probation_end_date' => $employee->probation_end_date?->format('Y-m-d'),
                'phone' => $employee->phone,
                'personal_email' => $employee->personal_email,
                'father_name' => $employee->father_name,
                'marital_status' => $employee->marital_status,
                'cnic' => $employee->cnic,
                'next_increment_month' => $employee->next_increment_month,
                'sales_target' => $employee->sales_target,
                'sales_target_currency' => $employee->sales_target_currency,
                'sales_target_note' => $employee->sales_target_note,
                'portal_punch' => (bool) $employee->portal_punch,
                'attendance_exempt' => (bool) $employee->attendance_exempt,
            ],
        ];
    }
}
