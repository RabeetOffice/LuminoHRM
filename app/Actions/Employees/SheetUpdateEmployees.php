<?php

namespace App\Actions\Employees;

use App\Models\Employee;
use App\Models\User;
use App\Support\EmployeeAccess;
use App\Support\EmployeeRoles;
use App\Support\EmployeeRules;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * "Edit as sheet" on the employees list: many people, many fields, saved in one request (the sheet sends only the cells
 * the user changed). ALL OR NOTHING: one transaction; any person who cannot take their changes refuses the whole run and
 * every refusal is reported per cell, so the sheet can mark them and keep the user's edits.
 *
 * Per person, two checks, both the single edit's:
 *   1. EmployeeRules (the form's rules) for the changed fields, read against the stored record with the changes on top
 *      (fields that depend on each other are checked together, see GROUPS), and the privileged-account rule.
 *   2. UpdateEmployee, the single edit's writer: its row lock, payroll lock on the joining date, manager-loop backstops,
 *      attendance rebuild marks, leave refunds and its "Employee updated" audit entry (old and new values). Its
 *      refusals are caught here per person so every cell that fails is reported, then the whole run is rolled back.
 *
 * No account field is touched (syncAccount: false). Never the status, name, email, date of birth or bank details.
 * The caller authorises (employees.manage) and the people must be ones the viewer may see.
 */
class SheetUpdateEmployees
{
    public const MAX = 500;

    /** The fields a cell may change, in the column order of the sheet. */
    public const FIELDS = [
        'department_id', 'designation_id', 'manager_id', 'second_manager_id', 'shift_id', 'employment_type',
        'joining_date', 'probation_end_date', 'phone', 'personal_email', 'father_name', 'marital_status', 'cnic',
        'next_increment_month', 'sales_target', 'sales_target_currency', 'sales_target_note', 'portal_punch',
        'attendance_exempt',
    ];

    /**
     * Fields whose rules read each other: when one changes they are validated together, and an error found on a field
     * the user did not change is shown on the one they did.
     */
    private const GROUPS = [
        ['department_id', 'designation_id'],
        ['manager_id', 'second_manager_id'],
        ['joining_date', 'probation_end_date'],
    ];

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(private readonly UpdateEmployee $update, private readonly EmployeeWriter $writer) {}

    /**
     * Messages of the last apply() for the person who saved (leave refunded for weekly offs ...). The save happened.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /**
     * @param  array<int, array<string, mixed>>  $edits  employee id => the fields changed (field => new value)
     * @return int how many people changed (a cell given its stored value changes nothing)
     *
     * @throws ValidationException keys "edits.{id}.{field}": nothing was saved
     */
    public function apply(array $edits, User $by): int
    {
        $ids = array_keys($edits);
        sort($ids);

        return DB::transaction(function () use ($edits, $ids, $by): int {
            $this->warnings = []; // a deadlock retry runs this again

            // Every chosen row first, in id order (the single edit then locks each one again, already held).
            $people = Employee::query()->whereKey($ids)->with('user')->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $visible = (new EmployeeAccess($by))->scope(Employee::query())->whereKey($ids)->count();

            if ($people->count() !== count($ids) || $visible !== count($ids)) {
                throw ValidationException::withMessages(['edits' => 'Some of these employees no longer exist. Reload the sheet.']);
            }

            /** @var array<string, string> $errors */
            $errors = [];
            /** @var array<int, array<string, mixed>> $changed employee id => cleaned attributes that really change */
            $changed = [];

            foreach ($ids as $id) {
                $employee = $people[$id];
                $attributes = $this->writer->employeeAttributes(array_intersect_key($edits[$id], array_flip(self::FIELDS)), false);
                $dirty = array_keys((clone $employee)->fill($attributes)->getDirty());
                $attributes = array_intersect_key($attributes, array_flip($dirty));

                if ($attributes === []) {
                    continue;
                }

                $changed[$id] = $attributes;

                foreach ($this->errorsFor($employee, $attributes, $by) as $field => $message) {
                    $errors["edits.{$id}.{$field}"] = $message;
                }
            }

            // The CNIC rule reads the stored records only: the same CNIC typed on two rows of this save would pass it and
            // then fail at the unique index (a 500). Both cells are refused instead.
            $cnics = [];

            foreach ($changed as $id => $attributes) {
                if (isset($attributes['cnic']) && is_string($attributes['cnic']) && $attributes['cnic'] !== '') {
                    $cnics[$attributes['cnic']][] = $id;
                }
            }

            foreach ($cnics as $sameIds) {
                if (count($sameIds) > 1) {
                    foreach ($sameIds as $id) {
                        $errors["edits.{$id}.cnic"] ??= 'Two rows have this CNIC. Each employee needs their own.';
                    }
                }
            }

            // Only people who passed the rules are written; the writer's own refusals (payroll lock, a loop made by
            // two changes of this same run) are collected per cell too.
            foreach ($changed as $id => $attributes) {
                if ($this->hasErrors($errors, $id)) {
                    continue;
                }

                try {
                    $this->update->handle($people[$id], $attributes, $by, syncAccount: false);
                    array_push($this->warnings, ...$this->update->warnings());
                } catch (ValidationException $e) {
                    foreach ($e->errors() as $field => $messages) {
                        $cell = array_key_exists($field, $attributes) ? $field : (string) array_key_first($attributes);
                        $errors["edits.{$id}.{$cell}"] = $messages[0];
                    }
                }
            }

            if ($errors !== []) {
                throw ValidationException::withMessages($errors); // rolls everything back
            }

            return count($changed);
        }, attempts: 3);
    }

    /**
     * Why $employee cannot take $attributes, per field: the form's rules (EmployeeRules) for the changed fields.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, string> field => first message
     */
    private function errorsFor(Employee $employee, array $attributes, User $by): array
    {
        $changed = array_keys($attributes);

        if (! EmployeeRoles::mayTouchAccount($by, $employee->user)) {
            return [$changed[0] => EmployeeRoles::PRIVILEGED_MESSAGE];
        }

        $keys = $changed;

        foreach (self::GROUPS as $group) {
            if (array_intersect($keys, $group) !== []) {
                $keys = array_values(array_unique([...$keys, ...$group]));
            }
        }

        // Dates are read as the form posts them (Y-m-d); the stored value is a Carbon date.
        $value = function (string $key) use ($attributes, $employee): mixed {
            $value = array_key_exists($key, $attributes) ? $attributes[$key] : $employee->getAttribute($key);

            return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : $value;
        };
        $data = [];

        foreach ($keys as $key) {
            $data[$key] = $value($key);
        }

        $rules = array_intersect_key((new EmployeeRules($employee, $by, $value))->rules(), array_flip($keys));

        $messages = Validator::make($data, $rules, EmployeeRules::messages(), EmployeeRules::attributes())->errors()->messages();
        $out = [];

        foreach ($messages as $field => $list) {
            $cell = in_array($field, $changed, true) ? $field : $this->changedPeer($field, $changed);
            $out[$cell] ??= $list[0];
        }

        return $out;
    }

    /**
     * The changed field of $field's group (an error on "designation" when only the department changed).
     *
     * @param  list<string>  $changed
     */
    private function changedPeer(string $field, array $changed): string
    {
        foreach (self::GROUPS as $group) {
            if (in_array($field, $group, true)) {
                return array_values(array_intersect($group, $changed))[0] ?? $changed[0];
            }
        }

        return $changed[0];
    }

    /** @param  array<string, string>  $errors */
    private function hasErrors(array $errors, int $id): bool
    {
        foreach (array_keys($errors) as $key) {
            if (str_starts_with($key, "edits.{$id}.")) {
                return true;
            }
        }

        return false;
    }
}
