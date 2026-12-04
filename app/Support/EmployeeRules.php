<?php

namespace App\Support;

use App\Models\Department;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * The validation rules of one employee record, shared by the add/edit form (EmployeeRequest) and the Excel import
 * (one row at a time, EmployeeImportValidator), so the two can never drift apart.
 *
 * The input is read through a closure because the rules compare fields with each other (designation within the
 * department, date of birth against the joining date): the form passes its request input, the import its row.
 *
 * The one difference for an import: any configured status is allowed (a resigned person can be loaded as resigned),
 * where the form accepts only Active or Probation for a new person.
 */
final class EmployeeRules
{
    /**
     * @param  Employee|null  $editing  the employee being edited, null when creating
     * @param  User|null  $by  the signed-in user (an Admin may set the employee code)
     * @param  Closure(string): mixed  $input  reads one input field
     */
    public function __construct(
        private readonly ?Employee $editing,
        private readonly ?User $by,
        private readonly Closure $input,
        private readonly bool $import = false,
    ) {}

    /**
     * The clean-up done before validation: names collapsed, emails trimmed and lower-cased ('' becomes null), CNIC without spaces or
     * dashes, IBAN without spaces and in capitals, currency in capitals ('' becomes null). Returns only the keys it
     * changed, to merge over the input.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function prepare(array $input): array
    {
        $merge = [];

        foreach (['first_name', 'last_name'] as $field) {
            if (is_string($input[$field] ?? null)) {
                $merge[$field] = Names::normalise($input[$field]);
            }
        }

        if (is_string($input['email'] ?? null)) {
            $lower = mb_strtolower(trim($input['email']));
            $merge['email'] = $lower === '' ? null : $lower;
        }

        if (is_string($input['cnic'] ?? null)) {
            $stripped = (string) preg_replace('/[\s-]+/', '', $input['cnic']);
            $merge['cnic'] = $stripped === '' ? null : $stripped;
        }

        // The personal email is for contact only: no uniqueness, but the same trim and case as the work email.
        if (is_string($input['personal_email'] ?? null)) {
            $lower = mb_strtolower(trim($input['personal_email']));
            $merge['personal_email'] = $lower === '' ? null : $lower;
        }

        if (is_string($input['father_name'] ?? null)) {
            $merge['father_name'] = Names::normalise($input['father_name']) ?: null;
        }

        if (is_string($input['iban'] ?? null)) {
            $stripped = mb_strtoupper((string) preg_replace('/\s+/u', '', $input['iban']));
            $merge['iban'] = $stripped === '' ? null : $stripped;
        }

        if (is_string($input['sales_target_currency'] ?? null)) {
            $upper = mb_strtoupper(trim($input['sales_target_currency']));
            $merge['sales_target_currency'] = $upper === '' ? null : $upper;
        }

        return $merge;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $employee = $this->editing;
        $id = $employee?->getKey();

        $rules = [
            'first_name' => ['bail', 'required', 'string', 'max:100'],
            'last_name' => ['bail', 'required', 'string', 'max:100'],
            // Optional: a person may be added before the company email is known (no login until it is added).
            'email' => ['bail', 'nullable', 'string', 'email', 'max:255', $this->emailIsFree($employee)],
            'phone' => ['nullable', 'string', 'max:30'],
            'dob' => ['bail', 'nullable', 'date_format:Y-m-d', 'before:today', $this->oldEnough()],
            'gender' => ['nullable', 'string', Rule::in(config('hrm.employees.genders'))],
            'cnic' => ['nullable', 'string', 'regex:/^\d{13}$/', Rule::unique('employees', 'cnic')->ignore($id)],
            // Staff sheet fields (1.8.0). The personal email is for contact only (the login stays `email`), so it is not unique.
            'personal_email' => ['nullable', 'string', 'email', 'max:255'],
            'father_name' => ['nullable', 'string', 'max:100'],
            'marital_status' => ['nullable', 'string', Rule::in(config('hrm.employees.marital_statuses'))],
            'department_id' => ['bail', 'required', 'integer', 'exists:departments,id'],
            'designation_id' => ['bail', 'required', 'integer', 'exists:designations,id', $this->designationBelongsToDepartment()],
            'manager_id' => ['bail', 'nullable', 'integer', 'exists:employees,id', $this->managerIsAllowed($employee)],
            // "Also reports to". Absent from the input means "leave as it is" (an import file of an older template has
            // no such column); see secondManagerIsAllowed() for the rules on top of the first manager's.
            'second_manager_id' => ['bail', 'sometimes', 'nullable', 'integer', 'exists:employees,id', $this->managerIsAllowed($employee, 'second_manager_id'), $this->secondManagerIsAllowed($employee)],
            'joining_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'probation_end_date' => ['bail', 'nullable', 'date_format:Y-m-d', 'after:joining_date'],
            // The month the next increment is due ("2026-03"), a reminder for HR; not a salary change.
            'next_increment_month' => ['nullable', 'string', 'date_format:Y-m'],
            // A seller's monthly target: a whole amount, optionally with a currency and a note.
            'sales_target' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'sales_target_currency' => ['nullable', 'string', Rule::in(config('hrm.employees.sales_currencies'))],
            'sales_target_note' => ['nullable', 'string', 'max:255'],
            'employment_type' => ['required', 'string', Rule::in(config('hrm.employees.employment_types'))],
            'device_user_id' => ['nullable', 'string', 'max:20', Rule::unique('employees', 'device_user_id')->ignore($id)],
            // Attendance (Phase 3). Absent from the input means "leave as it is" (the Excel import never sends them,
            // so an imported person gets the default shift and is not exempt). Null shift = the default shift.
            'shift_id' => ['bail', 'nullable', 'integer', 'exists:shifts,id'],
            'attendance_exempt' => ['sometimes', 'boolean'],
            // May clock in / out from the portal (PortalPunchController). Absent means "leave as it is", as above.
            'portal_punch' => ['sometimes', 'boolean'],
            'role' => ['nullable', 'string', Rule::in(config('hrm.roles'))],
            'address' => ['nullable', 'string', 'max:1000'],
            'emergency_name' => ['nullable', 'string', 'max:100'],
            'emergency_phone' => ['nullable', 'string', 'max:30'],
            'bank_name' => ['nullable', 'string', 'max:100'],
            'account_title' => ['nullable', 'string', 'max:100'],
            'account_number' => ['nullable', 'string', 'max:50'],
            'iban' => ['nullable', 'string', 'max:34', 'regex:/^[A-Z]{2}[0-9]{2}[A-Z0-9]{10,30}$/'],
        ];

        if ($employee === null) {
            // A new person is active or on probation; every other status is a change made later. An import may load
            // people who have already left (see the class comment).
            $rules['status'] = ['required', 'string', Rule::in($this->import ? config('hrm.employees.statuses') : ['active', 'probation'])];
        }

        if ($this->by?->hasRole('admin')) {
            // Blank means "assign" on create; on edit the code can be changed but never emptied.
            $rules['employee_code'] = [$employee === null ? 'nullable' : 'required', 'string', 'regex:'.EmployeeCode::PATTERN, Rule::unique('employees', 'employee_code')->ignore($id)];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public static function attributes(): array
    {
        return [
            'dob' => 'date of birth',
            'cnic' => 'CNIC',
            'department_id' => 'department',
            'designation_id' => 'designation',
            'manager_id' => 'reporting manager',
            'second_manager_id' => 'second manager',
            'joining_date' => 'joining date',
            'probation_end_date' => 'probation end date',
            'employment_type' => 'employment type',
            'device_user_id' => 'machine user ID',
            'shift_id' => 'shift',
            'attendance_exempt' => 'attendance exempt',
            'portal_punch' => 'clock in from the portal',
            'employee_code' => 'employee ID',
            'emergency_name' => 'emergency contact name',
            'emergency_phone' => 'emergency contact phone',
            'account_number' => 'account number',
            'personal_email' => 'personal email',
            'father_name' => "father's name",
            'marital_status' => 'marital status',
            'next_increment_month' => 'next increment month',
            'sales_target' => 'sales target',
            'sales_target_currency' => 'sales target currency',
            'sales_target_note' => 'sales target note',
            'iban' => 'IBAN',
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'cnic.regex' => 'The CNIC must have exactly 13 digits (dashes are fine).',
            'cnic.unique' => 'An employee with this CNIC already exists.',
            'device_user_id.unique' => 'This machine user ID is already used by another employee.',
            'employee_code.regex' => 'The code must look like LUM-045.',
            'employee_code.unique' => 'This employee code is already taken.',
            'dob.before' => 'The date of birth must be in the past.',
            'probation_end_date.after' => 'The probation end date must be after the joining date.',
            'status.in' => 'A new employee starts as Active or on Probation.',
            'iban.regex' => 'The IBAN must start with two letters and two digits, then letters or digits (spaces are fine), for example PK36MEZN0000001234567890.',
            'next_increment_month.date_format' => 'The next increment month must look like 2026-03.',
        ];
    }

    private function input(string $key): mixed
    {
        return ($this->input)($key);
    }

    /** Case-insensitive uniqueness among employees, and the login rules of the account that carries this email. */
    private function emailIsFree(?Employee $employee): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($employee): void {
            $lower = mb_strtolower((string) $value);

            $duplicate = Employee::query()->whereRaw('LOWER(email) = ?', [$lower])
                ->when($employee !== null, fn ($q) => $q->whereKeyNot($employee->getKey()));

            if ($duplicate->exists()) {
                $fail('An employee with this email already exists.');

                return;
            }

            $account = User::query()->whereRaw('LOWER(email) = ?', [$lower])->first();

            if ($account === null) {
                return;
            }

            if ($account->employee_id !== null && ($employee === null || (int) $account->employee_id !== (int) $employee->getKey())) {
                $fail('This email already belongs to the login of another employee.');

                return;
            }

            $own = $employee?->user;

            if ($own !== null && $own->getKey() !== $account->getKey()) {
                $fail('A user with this email already exists.');
            }
        };
    }

    /** At least 16 years old on the joining date. */
    private function oldEnough(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $joining = $this->input('joining_date');

            if (! is_string($value) || ! is_string($joining)) {
                return;
            }

            try {
                $born = Carbon::createFromFormat('!Y-m-d', $value);
                $joined = Carbon::createFromFormat('!Y-m-d', $joining);
            } catch (Throwable) {
                return;
            }

            if ($born !== null && $joined !== null && $born->gt($joined->copy()->subYears(16))) {
                $fail('The date of birth must be at least 16 years before the joining date.');
            }
        };
    }

    private function designationBelongsToDepartment(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $department = $this->input('department_id');

            if (! is_scalar($department) || ! Department::query()->whereKey($department)->exists()) {
                return; // the department rule reports it
            }

            if (! Designation::query()->whereKey($value)->where('department_id', $department)->exists()) {
                $fail('This designation does not belong to the chosen department.');
            }
        };
    }

    /**
     * Not the person themselves, no loop (through either manager), and (when it changes) not someone who has left.
     *
     * @param  'manager_id'|'second_manager_id'  $field
     */
    private function managerIsAllowed(?Employee $employee, string $field = 'manager_id'): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($employee, $field): void {
            $manager = (int) $value;

            if ($employee !== null) {
                if ($manager === (int) $employee->getKey()) {
                    $fail('An employee cannot report to themselves.');

                    return;
                }

                if (ManagerLoop::wouldCreateCycle((int) $employee->getKey(), $manager)) {
                    $fail('This would make the reporting line loop back on itself.');

                    return;
                }
            }

            $stored = $employee?->getAttribute($field);
            $unchanged = $stored !== null && (int) $stored === $manager;
            $status = Employee::query()->whereKey($manager)->value('status');

            if (! $unchanged && in_array($status, ['resigned', 'terminated'], true)) {
                $fail('This person has left the company and cannot be a manager.');
            }
        };
    }

    /**
     * The second manager, on top of the first manager's rules: only next to a first manager, never the first manager
     * again, and (when it changes) someone Active or on Probation (the people the picker offers).
     */
    private function secondManagerIsAllowed(?Employee $employee): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($employee): void {
            $second = (int) $value;
            $first = $this->input('manager_id');

            if (! is_scalar($first) || (string) $first === '') {
                $fail('Choose who this person reports to first, then a second manager.');

                return;
            }

            if ((int) $first === $second) {
                $fail('The second manager must be someone other than the first.');

                return;
            }

            $unchanged = $employee?->second_manager_id !== null && (int) $employee->second_manager_id === $second;
            $status = Employee::query()->whereKey($second)->value('status');

            if (! $unchanged && ! in_array($status, ['active', 'probation'], true)) {
                $fail('The second manager must be Active or on Probation.');
            }
        };
    }
}
