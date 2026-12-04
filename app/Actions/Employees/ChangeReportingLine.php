<?php

namespace App\Actions\Employees;

use App\Models\Employee;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\EmployeeRoles;
use App\Support\EmployeeRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * One person's reporting line, changed from the organization chart (drag a line, remove a line). It is the employee
 * edit, narrowed to the two manager fields: the form's own rules (EmployeeRules: no self, no loop through either
 * manager, nobody who has left, a second manager only next to a first) judge it, UpdateEmployee saves it (row lock,
 * its "Employee updated" entry with the old and new ids), and one more entry, "Reporting line changed", names the
 * people so the audit log reads in words.
 *
 * Only the keys present in $changes move. Clearing the first manager clears the second too (a second manager cannot
 * stand alone), unless the caller sets a new second manager in the same request.
 *
 * The caller authorises (employees.manage) and checks the viewer may see the people involved.
 */
class ChangeReportingLine
{
    public function __construct(private readonly UpdateEmployee $update) {}

    /**
     * @param  array{manager_id?: int|null, second_manager_id?: int|null}  $changes
     * @return bool whether anything changed
     *
     * @throws ValidationException
     */
    public function handle(Employee $employee, array $changes, User $by): bool
    {
        return DB::transaction(function () use ($employee, $changes, $by): bool {
            $current = Employee::query()->whereKey($employee->getKey())
                ->with(['manager:id,first_name,last_name', 'secondManager:id,first_name,last_name', 'user'])
                ->lockForUpdate()->firstOrFail();

            if (! EmployeeRoles::mayTouchAccount($by, $current->user)) {
                throw ValidationException::withMessages(['manager_id' => EmployeeRoles::PRIVILEGED_MESSAGE]);
            }

            $attributes = array_intersect_key($changes, array_flip(['manager_id', 'second_manager_id']));

            if (array_key_exists('manager_id', $attributes) && $attributes['manager_id'] === null) {
                $attributes += ['second_manager_id' => null];
            }

            $value = fn (string $key): mixed => array_key_exists($key, $attributes) ? $attributes[$key] : $current->getAttribute($key);
            $data = ['manager_id' => $value('manager_id'), 'second_manager_id' => $value('second_manager_id')];
            $rules = array_intersect_key((new EmployeeRules($current, $by, $value))->rules(), $data);

            $errors = Validator::make($data, $rules, EmployeeRules::messages(), EmployeeRules::attributes())->errors();

            if ($errors->isNotEmpty()) {
                throw ValidationException::withMessages(['manager_id' => $errors->all()]);
            }

            $before = [
                'manager_id' => $current->manager_id,
                'second_manager_id' => $current->second_manager_id,
                'manager' => $current->manager?->full_name,
                'second_manager' => $current->secondManager?->full_name,
            ];

            $this->update->handle($current, $attributes, $by, syncAccount: false);

            $after = Employee::query()->whereKey($current->getKey())
                ->with(['manager:id,first_name,last_name', 'secondManager:id,first_name,last_name'])->firstOrFail();

            if ($after->manager_id === $before['manager_id'] && $after->second_manager_id === $before['second_manager_id']) {
                return false;
            }

            Audit::record('employees', 'Reporting line changed', $after, [
                'old' => [
                    'manager' => $before['manager'],
                    'second_manager' => $before['second_manager'],
                ],
                'attributes' => [
                    'manager' => $after->manager?->full_name,
                    'second_manager' => $after->secondManager?->full_name,
                ],
            ], $by);

            return true;
        }, attempts: 3);
    }
}
