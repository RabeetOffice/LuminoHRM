<?php

namespace App\Actions\Employees;

use App\Actions\CreateUserAccount;
use App\Actions\SetUserActive;
use App\Actions\UpdateUserAccount;
use App\Models\Employee;
use App\Models\EmployeeBankAccount;
use App\Models\EmployeeContact;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\EmployeeRoles;
use App\Support\ManagerLoop;
use App\Support\Names;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

/**
 * The pieces CreateEmployee and UpdateEmployee share: cleaning the posted data, writing the satellite rows, building the
 * one audit entry's old/new values, and giving the employee a login account (linking an existing one or creating one).
 *
 * Everything here runs inside the caller's database transaction. Model auditing is switched off for the rows written
 * here (disableLogging) because the caller records ONE entry for the whole save.
 *
 * The company email is optional: an employee without one has no login (provideLogin() does nothing) until it is added.
 *
 * The data shape every action accepts (flat keys, all optional unless the form requires them):
 *   employee: first_name, last_name, email (company email = login; null for none yet), personal_email, father_name, phone, dob, gender, marital_status, cnic,
 *             department_id, designation_id, manager_id, second_manager_id,
 *             next_increment_month, sales_target, sales_target_currency, sales_target_note,
 *             joining_date, probation_end_date, employment_type, status, device_user_id, employee_code (Admin only),
 *             shift_id (null = the default shift), attendance_exempt, portal_punch
 *   login:    role
 *   contact:  address, emergency_name, emergency_phone
 *   bank:     bank_name, account_title, account_number, iban
 */
class EmployeeWriter
{
    /** Columns of `employees` the form writes (never photo_path or last_working_day). */
    public const EMPLOYEE_FIELDS = [
        'employee_code', 'device_user_id', 'first_name', 'last_name', 'email', 'phone', 'dob', 'gender', 'cnic',
        'department_id', 'designation_id', 'manager_id', 'second_manager_id', 'joining_date', 'probation_end_date', 'employment_type', 'status',
        'shift_id', 'attendance_exempt', 'portal_punch',
        'personal_email', 'father_name', 'marital_status', 'next_increment_month', 'sales_target', 'sales_target_currency',
        'sales_target_note',
    ];

    public const CONTACT_FIELDS = ['address', 'emergency_name', 'emergency_phone'];

    /** Audit description marking a login that was created together with its employee. */
    public const CREATED_WITH_EMPLOYEE = 'Account created with employee record';

    public const RELEASED = 'Login unlinked from employee (company email removed)';

    public const BANK_FIELDS = ['bank_name', 'account_title', 'account_number', 'iban'];

    private bool $linkedExisting = false;

    private ?User $createdUser = null;

    private bool $releasedLogin = false;

    public function __construct(
        private readonly CreateUserAccount $createAccount,
        private readonly UpdateUserAccount $updateAccount,
        private readonly SetUserActive $setActive,
    ) {}

    /** Forget what the previous save did (the actions call this first, so one instance can be reused). */
    public function reset(): void
    {
        $this->linkedExisting = false;
        $this->createdUser = null;
        $this->releasedLogin = false;
    }

    /** Whether this save disabled and unlinked the login because the company email was cleared. */
    public function releasedLogin(): bool
    {
        return $this->releasedLogin;
    }

    public function linkedExisting(): bool
    {
        return $this->linkedExisting;
    }

    /** The account this call created (its set-password link is sent after the commit), or null. */
    public function createdUser(): ?User
    {
        return $this->createdUser;
    }

    public function sendLinkFor(User $user): bool
    {
        return $this->createAccount->sendLink($user);
    }

    /**
     * Only the keys present in $data, cleaned: names collapsed, emails lower-cased, CNIC digits only, IBAN in capitals without spaces, empty strings null.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function employeeAttributes(array $data, bool $mayEditCode): array
    {
        $attributes = [];

        foreach (self::EMPLOYEE_FIELDS as $field) {
            if (! array_key_exists($field, $data) || ($field === 'employee_code' && ! $mayEditCode)) {
                continue;
            }

            $value = $this->clean($field, $data[$field]);

            // The code is never blank: a blank means "keep it" (create assigns the next one itself).
            if ($field === 'employee_code' && $value === null) {
                continue;
            }

            $attributes[$field] = $value;
        }

        return $attributes;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public function satelliteAttributes(array $data, array $fields): array
    {
        $attributes = [];

        foreach ($fields as $field) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $this->clean($field, $data[$field]);
            }
        }

        return $attributes;
    }

    private function clean(string $field, mixed $value): mixed
    {
        if ($field === 'attendance_exempt' || $field === 'portal_punch') {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        if (! is_string($value)) {
            return $value;
        }

        $value = match ($field) {
            'first_name', 'last_name' => Names::normalise($value),
            'email', 'personal_email' => Str::lower(trim($value)),
            'father_name' => Names::normalise($value),
            'iban' => Str::upper((string) preg_replace('/\s+/u', '', $value)),
            'sales_target_currency' => Str::upper(trim($value)),
            'cnic' => (string) preg_replace('/[\s-]+/', '', $value),
            default => trim($value),
        };

        return $value === '' ? null : $value;
    }

    /**
     * Refuses a manager that does not exist or would make the reporting line loop back on itself.
     *
     * @param  'manager_id'|'second_manager_id'  $field
     */
    public function assertManager(?int $employeeId, mixed $managerId, string $field = 'manager_id'): void
    {
        if ($managerId === null) {
            return;
        }

        $managerId = (int) $managerId;

        if (! Employee::query()->whereKey($managerId)->exists()) {
            throw ValidationException::withMessages([$field => 'Choose an existing employee as the manager.']);
        }

        if ($employeeId !== null && ManagerLoop::wouldCreateCycle($employeeId, $managerId)) {
            throw ValidationException::withMessages([$field => 'This would make the reporting line loop back on itself.']);
        }
    }

    /**
     * Refuses a second manager without a first one, or the same person twice (the validation says so first; this is
     * the last check before the row is written, for callers that skip the form).
     */
    public function assertSecondManager(mixed $managerId, mixed $secondManagerId): void
    {
        if ($secondManagerId === null) {
            return;
        }

        if ($managerId === null) {
            throw ValidationException::withMessages(['second_manager_id' => 'Choose who this person reports to first, then a second manager.']);
        }

        if ((int) $managerId === (int) $secondManagerId) {
            throw ValidationException::withMessages(['second_manager_id' => 'The second manager must be someone other than the first.']);
        }
    }

    /**
     * Creates or updates the contact and bank rows from $data. Returns the changed columns as old/new values
     * (a new row counts only its non-empty values) for the audit entry.
     *
     * @param  array<string, mixed>  $data
     * @return array{old: array<string, mixed>, attributes: array<string, mixed>}
     */
    public function saveSatellites(Employee $employee, array $data): array
    {
        $changes = ['old' => [], 'attributes' => []];

        $groups = [
            ['relation' => 'contact', 'fields' => self::CONTACT_FIELDS],
            ['relation' => 'bankAccount', 'fields' => self::BANK_FIELDS],
        ];

        foreach ($groups as $group) {
            $fields = $group['fields'];
            $attributes = $this->satelliteAttributes($data, $fields);

            if ($attributes === []) {
                continue;
            }

            $row = $employee->{$group['relation']}()->first();
            $isNew = $row === null;

            if ($isNew) {
                $attributes = array_filter($attributes, fn ($value) => $value !== null);

                if ($attributes === []) {
                    continue;
                }

                $row = $group['relation'] === 'contact' ? new EmployeeContact : new EmployeeBankAccount;
                $row->employee_id = $employee->getKey();
            }

            $row->disableLogging();
            $row->fill($attributes);

            if (! $isNew && ! $row->isDirty()) {
                continue;
            }

            foreach (array_keys($row->getDirty()) as $key) {
                if (in_array($key, $fields, true)) {
                    $changes['old'][$key] = $isNew ? null : $row->getOriginal($key);
                    $changes['attributes'][$key] = $row->getAttribute($key);
                }
            }

            $row->save();
            $employee->unsetRelation($group['relation']);
        }

        return $changes;
    }

    /**
     * Gives $employee a login: links an existing account that has no employee yet (its role is kept unless the actor
     * may and did change it), or creates one. Runs in the caller's transaction; the set-password link is NOT sent
     * here (see createdUser()). Returns the account, or null when the employee has no company email yet (no login).
     *
     * $passwordHash: see CreateUserAccount::create() (server-made hash only; null = a fresh random password).
     *
     * @throws ValidationException when the account belongs to another employee
     */
    public function provideLogin(Employee $employee, User $by, mixed $postedRole, #[\SensitiveParameter] ?string $passwordHash = null): ?User
    {
        if ($employee->email === null || $employee->email === '') {
            return null;
        }

        $existing = User::query()
            ->whereRaw('LOWER(email) = ?', [Str::lower($employee->email)])
            ->lockForUpdate()
            ->first();

        if ($existing === null) {
            $role = EmployeeRoles::resolve($by, null, $postedRole) ?? EmployeeRoles::DEFAULT;
            $user = $this->createAccount->create($employee->full_name, $employee->email, $role, $by, $passwordHash);
            $user->forceFill(['employee_id' => $employee->getKey()])->save();
            // Remembered so DeleteEmployee knows this login was made for this person (and may go with them).
            Audit::record('users', self::CREATED_WITH_EMPLOYEE, $user, ['employee_id' => $employee->getKey()], $by);
            $this->createdUser = $user;

            return $user;
        }

        if ($existing->employee_id !== null && (int) $existing->employee_id !== (int) $employee->getKey()) {
            throw ValidationException::withMessages(['email' => 'This email already belongs to the login of another employee.']);
        }

        if (! EmployeeRoles::mayTouchAccount($by, $existing)) {
            throw ValidationException::withMessages(['email' => EmployeeRoles::PRIVILEGED_MESSAGE]);
        }

        $current = EmployeeRoles::currentRole($existing);
        $role = EmployeeRoles::resolve($by, $current, $postedRole, linking: true);

        $existing->forceFill(['employee_id' => $employee->getKey()])->save();
        $this->updateAccount->handle($existing, $employee->full_name, $employee->email, $role ?? $current ?? EmployeeRoles::DEFAULT, actor: $by);

        // A login released when the company email was cleared (releaseLogin) was disabled with it: giving the email
        // back to the SAME person gives the sign-in back, unless they have left. Given to someone else, it stays off: the
        // previous holder may still know its password (an Admin enables it after setting a new one).
        if (! $existing->is_active && ! in_array($employee->status, ChangeEmployeeStatus::DISABLING, true)
            && $this->releasedFrom($existing) === (int) $employee->getKey()) {
            $this->setActive->handle($existing, true, $by);
        }

        $this->linkedExisting = true;

        return $existing;
    }

    /**
     * The company email was cleared: the person can no longer sign in. The account is disabled (SetUserActive: sessions
     * end, the last-admin rule applies) and unlinked, and keeps its own email, so adding that email back links it again (and enables it, provideLogin).
     * The caller has already checked EmployeeRoles::mayTouchAccount.
     */
    public function releaseLogin(User $account, User $by): void
    {
        $this->setActive->handle($account, false, $by);

        $previous = $account->employee_id;
        $account->forceFill(['employee_id' => null])->save();
        Audit::record('users', self::RELEASED, $account, ['employee_id' => null, 'previous_employee_id' => $previous], $by);
        $this->releasedLogin = true;
    }

    /** The employee this login was last released from (releaseLogin's audit entry), or null. */
    private function releasedFrom(User $account): ?int
    {
        $entry = Activity::query()
            ->where('log_name', 'users')
            ->where('subject_type', $account->getMorphClass())
            ->where('subject_id', $account->getKey())
            ->where('description', self::RELEASED)
            ->latest('id')
            ->first();

        $id = $entry?->properties['previous_employee_id'] ?? null;

        return is_numeric($id) ? (int) $id : null;
    }

    /** Keeps the linked account's name, email and (if the actor changed it) role in step, through the Phase 1 path. */
    public function syncLogin(Employee $employee, User $account, User $by, mixed $postedRole): void
    {
        if ($employee->email === null || $employee->email === '') {
            $this->releaseLogin($account, $by);

            return;
        }

        $current = EmployeeRoles::currentRole($account);
        $role = EmployeeRoles::resolve($by, $current, $postedRole);

        if ($role === null && $account->name === $employee->full_name && $account->email === $employee->email) {
            return;
        }

        $this->updateAccount->handle($account, $employee->full_name, $employee->email, $role ?? $current ?? EmployeeRoles::DEFAULT, actor: $by);
    }

    /** A value as it is stored in the audit log: dates as Y-m-d, everything else as it is. */
    public static function auditValue(mixed $value): mixed
    {
        return $value instanceof CarbonInterface ? $value->format('Y-m-d') : $value;
    }
}
