<?php

use App\Actions\Assets\SaveAsset;
use App\Actions\CreateUserAccount;
use App\Actions\Employees\CreateEmployee;
use App\Actions\Employees\DeleteEmployee;
use App\Actions\Employees\EmployeeWriter;
use App\Actions\SetUserActive;
use App\Models\Employee;
use App\Models\User;
use App\Support\Attendance\AttendanceClock;
use App\Support\Attendance\AttendanceRebuilder;
use App\Support\Audit\Audit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Data migration (1.9.0): the owner's corrections to the HR staff sheet, 2026-12-04.
//   - The nine people of the sheet the HRM did not have are added through the app's own CreateEmployee (leave balances,
//     audit): Vimal (LUM-005), Abdul Moeed Khan (LUM-031) and Syed Shaheer (LUM-066) with their company email, the rest
//     without one yet (no login until HR adds it). Machine user ID = the number of the code, as for everyone else.
//   - Then the staff sheet migration (2026_12_06_100100, whose lists now hold the corrections) runs again: it places
//     them, fills their personal details and salary, and moves Moeed and Haroon to Ireland Publishing House, Hira under
//     Soonhan, Shaheer under Usman, Noman to UK hours and Ujala to inactive.
//   - Ujala's login is disabled; Javeria's login email is removed (her account disabled and unlinked; HR adds the right
//     one); Syeda Rida Zehra's IBAN is cleared; Mahad's joining date becomes 2025-07-17 (just after Vimal's).
//   - Noor Ullah's 660cc company car is added under Assets and handed to him.
//   - Sami (LUM-100) is deleted when nothing holds the record (payroll, leave, assets); else he stays terminated and
//     the reason is reported.
//   - The owner (Charagh Kumar, the "Boss") gets an Admin login at charagh@luminodigital.co (no employee record).
//   - Attendance is decided again for the last 120 days (the first import gave everyone a joining date of 2026-12-01,
//     so earlier days were never built for most people).
// The personal data comes from the same git-ignored file as before (uploaded once more, deleted after).
return new class extends Migration
{
    private const SHEET = '2026_12_06_100100_apply_staff_sheet.php';

    /** The same git-ignored file as the staff sheet migration's PAYLOAD. */
    private const PAYLOAD = 'database/data/staff-sheet-2026-12-04.json';

    private const REBUILD_DAYS = 120;

    /** code => [department key, designation, company email or null] (placed fully by the sheet migration afterwards) */
    private const NEW_PEOPLE = [
        'LUM-005' => ['technical', 'Web Developer', null],
        'LUM-031' => ['iph', 'Senior Sales Manager', 'arlo.morris@irelandpublishinghouse.ie'],
        'LUM-066' => ['content', 'Publisher & Formatter', 'publisher@luminodigital.co'],
        'LUM-099' => ['iph', 'Front Sales', null],
        'LUM-103' => ['content', 'Sr. Ebook Editor', null],
        'LUM-104' => ['au', 'Project Manager', null],
        'LUM-105' => ['content', 'Content Writer', null],
        'LUM-106' => ['au', 'Front Sales', null],
        'LUM-107' => ['au', 'Project Manager', null],
    ];

    private const MAHAD_JOINED = '2025-07-17';

    private const MADE_INACTIVE = ['LUM-071'];

    private const BOSS_NAME = 'Charagh Kumar';

    private const BOSS_EMAIL = 'charagh@luminodigital.co';

    /** @var array<string, list<string>> */
    private array $report = [];

    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $this->apply($this->sheetCall('payload'));
        $this->rebuildAttendance();

        @unlink(base_path(self::PAYLOAD));
    }

    public function down(): void
    {
        // Intentionally empty: the company's data stays.
    }

    /**
     * Calls a method of the staff sheet migration (an anonymous class, loaded the way the migrator loads it).
     *
     * @return array<string, mixed>
     */
    private function sheetCall(string $method, mixed ...$args): array
    {
        $sheet = require database_path('migrations/'.self::SHEET);
        $call = [$sheet, $method];

        if (! is_callable($call)) {
            throw new LogicException("The staff sheet migration has no [{$method}] method.");
        }

        $result = $call(...$args);

        return is_array($result) ? $result : [];
    }

    /**
     * @param  array<string, array<string, mixed>>  $details  code => personal details (the sheet migration's payload)
     * @return array<string, mixed> what was done and skipped (also written to the audit log)
     */
    public function apply(array $details): array
    {
        $this->report = [];
        $by = $this->actor();

        // First pass builds the departments and designations the new people are created in.
        $this->sheetCall('apply', $details);
        $this->addPeople($details, $by);
        $placed = $this->sheetCall('apply', $details);

        $this->disableLeaverLogins($by);
        $this->removeLoginEmail('LUM-081', $by);
        $this->clearIban('LUM-085');
        $this->setJoiningDate('LUM-003', self::MAHAD_JOINED);
        $this->giveCar('LUM-096', $by);
        $this->removeEmployee('LUM-100', $by);
        $this->addBoss($by);

        $report = $this->report + ['sheet' => $placed];
        Audit::tryRecord('employees', 'HR staff sheet corrections applied (1.9.0)', null, ['report' => $report]);
        Log::info('HR staff sheet corrections applied', $report);

        return $report;
    }

    /**
     * The owner (the "Boss") gets an Admin login without an employee record (he is not on the payroll or the machine).
     * No email is sent here: an Admin sends the set-password link from Users & Roles, or he uses "Forgot password".
     */
    private function addBoss(User $by): void
    {
        $account = User::query()->whereRaw('LOWER(email) = ?', [self::BOSS_EMAIL])->first();

        if ($account === null) {
            app(CreateUserAccount::class)->create(self::BOSS_NAME, self::BOSS_EMAIL, 'admin', $by);
            $this->report['boss_login_added'][] = self::BOSS_EMAIL;

            return;
        }

        if (! $account->hasRole('admin')) {
            $account->assignRole('admin');
            Audit::tryRecord('users', 'Role changed', $account, ['attributes' => ['role' => 'admin']]);
            $this->report['boss_made_admin'][] = self::BOSS_EMAIL;
        }
    }

    /** The first active Admin: the actions record who did what. */
    private function actor(): User
    {
        return User::role('admin')->where('is_active', true)->orderBy('id')->first()
            ?? throw new RuntimeException('No active Admin account to record the staff sheet corrections under.');
    }

    /** @param  array<string, array<string, mixed>>  $details */
    private function addPeople(array $details, User $by): void
    {
        foreach (self::NEW_PEOPLE as $code => [$department, $title, $email]) {
            if (DB::table('employees')->where('employee_code', $code)->exists()) {
                continue;
            }

            $name = preg_split('/\s+/', trim((string) ($details[$code]['name'] ?? ''))) ?: [];
            $first = $name[0] ?? '';

            if ($first === '') {
                $this->report['not_added_no_details'][] = $code;

                continue;
            }

            // Vimal may already be here under another code (added by hand): he is not added twice.
            if ($code === 'LUM-005') {
                $existing = DB::table('employees')->whereRaw('LOWER(first_name) IN (?, ?)', ['vimal', 'nirmal'])->value('employee_code');
                if ($existing !== null) {
                    $this->report['not_added_already_here'][] = "{$code} (as {$existing})";

                    continue;
                }
            }

            $departmentId = DB::table('departments')->where('name', $this->departmentName($department))->value('id');
            $designationId = DB::table('designations')->where('department_id', $departmentId)->where('name', $title)->value('id');

            if ($email !== null && DB::table('employees')->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->exists()) {
                $this->report['email_already_used'][] = "{$code}: {$email}";
                $email = null;
            }

            $machineId = (string) (int) substr($code, 4);
            if (DB::table('employees')->where('device_user_id', $machineId)->exists()) {
                $this->report['machine_id_taken'][] = "{$code}: {$machineId}";
                $machineId = null;
            }

            $employee = app(CreateEmployee::class)->handle([
                'first_name' => $first,
                'last_name' => count($name) > 1 ? implode(' ', array_slice($name, 1)) : '-',
                'email' => $email,
                'department_id' => $departmentId,
                'designation_id' => $designationId,
                'joining_date' => $details[$code]['joining_date'] ?? app(AttendanceClock::class)->attendanceToday(),
                'status' => 'probation',
                'employment_type' => 'full_time',
                'device_user_id' => $machineId,
            ], $by, false, $code);

            $this->report['added'][] = $code.($employee->email === null ? ' (no company email yet)' : '');
        }
    }

    private function departmentName(string $key): string
    {
        return [
            'technical' => 'Technical', 'content' => 'Content', 'iph' => 'Ireland Publishing House', 'au' => 'Australia',
        ][$key] ?? throw new LogicException("Unknown department [{$key}].");
    }

    /** An inactive person cannot sign in (Ujala became inactive above). Only the people this update made inactive. */
    private function disableLeaverLogins(User $by): void
    {
        $accounts = User::query()->where('is_active', true)
            ->whereIn('employee_id', DB::table('employees')->whereIn('employee_code', self::MADE_INACTIVE)->where('status', 'inactive')->select('id'))
            ->get();

        foreach ($accounts as $account) {
            try {
                app(SetUserActive::class)->handle($account, false, $by);
                $this->report['login_disabled'][] = (string) DB::table('employees')->where('id', $account->employee_id)->value('employee_code');
            } catch (Throwable $e) {
                $this->report['login_not_disabled'][] = $account->email.': '.$e->getMessage();
            }
        }
    }

    /** The email is removed and the login it belonged to is disabled and unlinked; HR adds the right email later. */
    private function removeLoginEmail(string $code, User $by): void
    {
        $employee = Employee::query()->where('employee_code', $code)->first();

        if ($employee === null || $employee->email === null) {
            return;
        }

        $old = $employee->email;
        $account = User::query()->where('employee_id', $employee->id)->first();

        if ($account !== null) {
            try {
                // The app's own release (as when HR clears the email): disabled, unlinked, remembered for this person.
                app(EmployeeWriter::class)->releaseLogin($account, $by);
            } catch (Throwable $e) {
                $this->report['login_email_kept'][] = "{$code}: ".$e->getMessage();

                return;
            }
        }

        DB::table('employees')->where('id', $employee->id)->update(['email' => null, 'updated_at' => now()]);
        Audit::tryRecord('employees', 'Employee updated', $employee, [
            'old' => ['email' => $old], 'attributes' => ['email' => null],
        ]);
        $this->report['login_email_removed'][] = $code;
    }

    private function clearIban(string $code): void
    {
        $id = DB::table('employees')->where('employee_code', $code)->value('id');
        $changed = $id === null ? 0 : DB::table('employee_bank_accounts')->where('employee_id', $id)->whereNotNull('iban')
            ->update(['iban' => null, 'updated_at' => now()]);

        if ($changed > 0) {
            $this->report['iban_removed'][] = $code;
        }
    }

    private function setJoiningDate(string $code, string $date): void
    {
        $row = DB::table('employees')->where('employee_code', $code)->first(['id', 'joining_date']);

        if ($row !== null && substr((string) $row->joining_date, 0, 10) !== $date) {
            DB::table('employees')->where('id', $row->id)->update(['joining_date' => $date, 'updated_at' => now()]);
            $this->report['joining_date_set'][] = "{$code}: {$date}";
        }
    }

    /** A company car in Assets (category "Vehicles"), handed to the person through the app's own actions. */
    private function giveCar(string $code, User $by): void
    {
        $employee = Employee::query()->where('employee_code', $code)->first();

        if ($employee === null || DB::table('asset_assignments')->where('employee_id', $employee->id)
            ->whereIn('asset_id', DB::table('assets')->where('name', 'like', '%660cc%')->select('id'))->exists()) {
            return;
        }

        $category = DB::table('asset_categories')->where('name', 'Vehicles')->value('id')
            ?? DB::table('asset_categories')->insertGetId(['name' => 'Vehicles', 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now()]);

        try {
            $asset = app(SaveAsset::class)->create($by, [
                'name' => 'Company car (660cc)',
                'asset_category_id' => $category,
                'condition' => 'good',
                'notes' => 'Allotted per the HR staff sheet (2026-12-04). Add the registration number and model.',
            ], [
                'employee_id' => (int) $employee->id,
                'assigned_on' => app(AttendanceClock::class)->attendanceToday(),
                'note' => '660cc car allotted',
            ]);
            $this->report['car_given'][] = "{$code}: {$asset->asset_code}";
        } catch (Throwable $e) {
            $this->report['car_not_given'][] = "{$code}: ".$e->getMessage();
        }
    }

    private function removeEmployee(string $code, User $by): void
    {
        $employee = Employee::query()->where('employee_code', $code)->first();

        if ($employee === null) {
            return;
        }

        try {
            app(DeleteEmployee::class)->handle($employee, $by);
            $this->report['deleted'][] = $code;
        } catch (Throwable $e) {
            // Kept as Terminated (login already disabled); HR can remove what holds the record, then delete it.
            $this->report['not_deleted'][] = "{$code}: ".$e->getMessage();
        }
    }

    private function rebuildAttendance(): void
    {
        $start = AttendanceClock::startDate();

        if ($start === null) {
            return;
        }

        try {
            $today = app(AttendanceClock::class)->attendanceToday();
            $from = max($start, Carbon::parse($today)->subDays(self::REBUILD_DAYS)->toDateString());

            if ($from <= $today) {
                app(AttendanceRebuilder::class)->rebuildRange($from, $today);
            }
        } catch (Throwable $e) {
            Log::warning('Attendance rebuild after the staff sheet corrections failed: '.$e->getMessage());
        }
    }
};
