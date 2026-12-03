<?php

namespace App\Actions\Employees;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Shift;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\EmployeeRoles;
use App\Support\EmployeeRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Bulk edit on the employees list: the same few employment fields given to many people at once (a department's
 * designation, a new manager, another shift ...). Two steps:
 *
 *   preview(): per person, the fields that would change (old -> new, as labels) and why the change cannot be made for
 *              them, if it cannot. Nothing is written.
 *   apply():   the same check again inside ONE transaction, after locking every chosen row (id order); any person who
 *              cannot take the change refuses the whole run (nothing is saved). Then every person goes through
 *              UpdateEmployee, the single edit's writer, so its row lock, manager backstops, attendance rebuild marks
 *              (shift / attendance exempt) and leave refunds (shift) and its "Employee updated" audit entry with old and
 *              new values are exactly the single edit's. One more entry, "Employees bulk updated", records the run.
 *
 * Which fields: FIELDS only. Never the status (its own dialog and rules), the joining date (payroll lock and leave
 * recalculation per person) or anything personal. $changes holds only the fields the user chose to change; a field left
 * out stays as it is. The per-person rules are EmployeeRules' (the form's), run on the person's stored record with the
 * changes on top. Checking each person against the stored reporting lines finds every loop the group could make: they
 * all get the same new managers, so a loop through the group runs from a new manager up the stored lines to a member.
 *
 * The caller authorises (employees.manage) and resolves the selection (at most MAX people the viewer may see).
 */
class BulkUpdateEmployees
{
    public const MAX = 500;

    public const FIELDS = [
        'department_id', 'designation_id', 'manager_id', 'second_manager_id', 'shift_id', 'employment_type',
        'attendance_exempt', 'portal_punch',
    ];

    public const LABELS = [
        'department_id' => 'Department',
        'designation_id' => 'Designation',
        'manager_id' => 'Reports to',
        'second_manager_id' => 'Also reports to',
        'shift_id' => 'Shift',
        'employment_type' => 'Employment type',
        'attendance_exempt' => 'Attendance exempt',
        'portal_punch' => 'Clock in from the portal',
    ];

    /** @var list<string> */
    private array $warnings = [];

    /** @var array<string, array<int, string>> field => id => name, for the preview's labels */
    private array $names = [];

    public function __construct(private readonly UpdateEmployee $update, private readonly EmployeeWriter $writer) {}

    /**
     * Messages of the last apply() for the person who saved (leave refunded for weekly offs ...), as UpdateEmployee
     * gives them. The save happened.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $changes
     * @return array{rows: list<array{id: int, name: string, code: string, changes: list<array{field: string, label: string, old: string, new: string}>, errors: list<string>}>, total: int, changing: int, unchanged: int, blocked: int}
     */
    public function preview(array $ids, array $changes, User $by): array
    {
        $attributes = $this->attributes($changes);

        $people = Employee::query()
            ->whereKey($ids)
            ->with(['department:id,name', 'designation:id,name', 'manager:id,first_name,last_name,employee_code', 'secondManager:id,first_name,last_name,employee_code', 'shift:id,name', 'user'])
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id')
            ->get();

        $this->loadNames($attributes);

        $rows = [];
        $changing = 0;
        $blocked = 0;

        foreach ($people as $employee) {
            $errors = $this->errorsFor($employee, $attributes, $by);

            $after = (clone $employee)->fill($attributes);
            $lines = [];

            foreach (self::FIELDS as $field) {
                if ($after->isDirty($field)) {
                    $lines[] = [
                        'field' => $field,
                        'label' => self::LABELS[$field],
                        'old' => $this->label($field, $employee),
                        'new' => $this->label($field, $after),
                    ];
                }
            }

            $changing += $lines !== [] && $errors === [] ? 1 : 0;
            $blocked += $errors === [] ? 0 : 1;

            $rows[] = [
                'id' => (int) $employee->id,
                'name' => $employee->full_name,
                'code' => $employee->employee_code,
                'changes' => $lines,
                'errors' => $errors,
            ];
        }

        return [
            'rows' => $rows,
            'total' => count($rows),
            'changing' => $changing,
            'unchanged' => count($rows) - $changing - $blocked,
            'blocked' => $blocked,
        ];
    }

    /**
     * Saves the changes for every chosen person, or for nobody.
     *
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $changes
     * @return int how many people changed
     *
     * @throws ValidationException ['bulk' => ...] when any person cannot take the change (nothing is saved)
     */
    public function apply(array $ids, array $changes, User $by): int
    {
        $this->warnings = [];

        return DB::transaction(function () use ($ids, $changes, $by): int {
            $this->warnings = []; // a deadlock retry runs this again
            $attributes = $this->attributes($changes);

            // Every chosen row first, in id order (the single edit then locks each one again, already held).
            Employee::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get(['id']);

            $preview = $this->preview($ids, $changes, $by);

            if ($preview['blocked'] > 0) {
                $first = collect($preview['rows'])->first(fn (array $row): bool => $row['errors'] !== []);
                $who = $preview['blocked'] === 1 ? '1 person' : "{$preview['blocked']} people";

                throw ValidationException::withMessages(['bulk' => "Nothing was saved: {$who} cannot take these changes ({$first['name']}: {$first['errors'][0]}). Preview again to see everyone."]);
            }

            $changed = array_values(array_filter($preview['rows'], fn (array $row): bool => $row['changes'] !== []));
            $people = Employee::query()->whereKey(array_column($changed, 'id'))->orderBy('id')->get();

            foreach ($people as $employee) {
                // The writer's own data shape; no account field is touched, so no login is created or renamed.
                $this->update->handle($employee, $attributes, $by, syncAccount: false);
                array_push($this->warnings, ...$this->update->warnings());
            }

            if ($people->isNotEmpty()) {
                Audit::record('employees', 'Employees bulk updated', null, [
                    'count' => $people->count(),
                    'selected' => count($ids),
                    'fields' => array_keys($attributes),
                    'employee_ids' => $people->modelKeys(),
                ], $by);
            }

            return $people->count();
        }, attempts: 3);
    }

    /**
     * The chosen fields only, cleaned the way the single edit cleans them (booleans, trimmed strings).
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function attributes(array $changes): array
    {
        return $this->writer->employeeAttributes(array_intersect_key($changes, array_flip(self::FIELDS)), false);
    }

    /**
     * Why $employee cannot take $attributes: the form's rules (EmployeeRules) for the changed fields, read against the
     * stored record with the changes on top. Both manager fields are checked together when either changes (a cleared
     * first manager leaves a second one without a first).
     *
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    private function errorsFor(Employee $employee, array $attributes, User $by): array
    {
        if (! EmployeeRoles::mayTouchAccount($by, $employee->user)) {
            return [EmployeeRoles::PRIVILEGED_MESSAGE];
        }

        $keys = array_keys($attributes);

        if (array_intersect($keys, ['manager_id', 'second_manager_id']) !== []) {
            $keys = array_values(array_unique([...$keys, 'manager_id', 'second_manager_id']));
        }

        $value = fn (string $key): mixed => array_key_exists($key, $attributes) ? $attributes[$key] : $employee->getAttribute($key);
        $data = [];

        foreach ($keys as $key) {
            $data[$key] = $value($key);
        }

        $rules = array_intersect_key((new EmployeeRules($employee, $by, $value))->rules(), array_flip($keys));

        $validator = Validator::make($data, $rules, EmployeeRules::messages(), EmployeeRules::attributes());

        return array_values(array_unique($validator->errors()->all()));
    }

    /**
     * The names the preview shows, looked up once per run for the kinds of value that change (stored and new alike).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function loadNames(array $attributes): void
    {
        $this->names = [
            'department_id' => array_key_exists('department_id', $attributes) ? Department::query()->pluck('name', 'id')->all() : [],
            'designation_id' => array_key_exists('designation_id', $attributes) ? Designation::query()->pluck('name', 'id')->all() : [],
            'shift_id' => array_key_exists('shift_id', $attributes) ? Shift::query()->pluck('name', 'id')->all() : [],
            'manager_id' => Employee::query()
                ->whereKey(array_values(array_filter([$attributes['manager_id'] ?? null, $attributes['second_manager_id'] ?? null])))
                ->get(['id', 'first_name', 'last_name', 'employee_code'])
                ->mapWithKeys(fn (Employee $e): array => [$e->id => "{$e->full_name} ({$e->employee_code})"])
                ->all(),
        ];
    }

    private function label(string $field, Employee $employee): string
    {
        $value = $employee->getAttribute($field);

        return match ($field) {
            'department_id', 'designation_id' => $this->names[$field][(int) $value] ?? '—',
            'manager_id', 'second_manager_id' => $this->managerLabel($employee, $field, $value),
            'shift_id' => $value === null ? 'Company default' : ($this->names['shift_id'][(int) $value] ?? '—'),
            'employment_type' => is_string($value) ? Str::ucfirst(str_replace('_', ' ', $value)) : '—',
            default => $value ? 'Yes' : 'No',
        };
    }

    private function managerLabel(Employee $employee, string $field, mixed $value): string
    {
        if ($value === null) {
            return 'No one';
        }

        if (isset($this->names['manager_id'][(int) $value])) {
            return $this->names['manager_id'][(int) $value];
        }

        // A stored manager the change does not name.
        $stored = $field === 'manager_id' ? $employee->manager : $employee->secondManager;

        return $stored !== null && (int) $stored->id === (int) $value ? "{$stored->full_name} ({$stored->employee_code})" : '—';
    }
}
