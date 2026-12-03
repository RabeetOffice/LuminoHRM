<?php

use App\Support\Attendance\AttendanceClock;
use App\Support\Attendance\AttendanceRebuilder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Data migration (1.4.1): the company's own structure, as HR confirmed it in the team sheet on 2026-12-03.
//   - Departments: Production, Australia, UK, Ireland, HR, IT. "Australia Sales", "UK Sales" and "UK & Ireland Sales"
//     are renamed (ids kept). Production's sub-departments (Development, Design, ...) are folded back into Production:
//     teams are shown by each person's manager instead. A sub-department still holding someone not in the sheet, or
//     still used by a KPI, is kept so nothing is lost.
//   - Designations: per base role a plain, "Junior" and "Sr." version, and a head ("Head of Development",
//     "Head of Sales"...). Old designations nobody uses any more are removed (skipped when a KPI still points at them).
//   - Shifts: Production 10:00-19:00, Australia 04:00-15:00, UK & Ireland 13:00-22:00, a personal 09:00-17:30 shift
//     and a flexible work-from-home shift (any 9 hours). Grace, half day and weekly offs are copied from the default
//     shift. The default shift itself is not changed.
//   - Each listed employee (matched by employee code; missing codes are skipped) gets department, designation, shift
//     and manager: a team head reports to the department head; everyone else to the head of their role in their
//     department when there is one (content writers to the Head of Content Writing), otherwise to the department head
//     (none in HR, IT and Ireland). "Can clock in from the portal" is only switched ON here, never off.
//   - Attendance since the start date is then decided again with the new shifts (as the 2026_12_03_110000 migration).
// Query builder only: no model events or audit entries (a system write). Running it again changes nothing.
// Test databases start empty, so up() does nothing under the test runner; the tests call apply() directly.
return new class extends Migration
{
    private const PRODUCTION_ROLES = [
        'Developer' => 'Development',
        'Designer' => 'Design',
        'Content Writer' => 'Content Writing',
        'SEO' => 'SEO',
        'Video Editor' => 'Video Editing',
        'Social Media Marketing' => 'Social Media',
        'Publisher' => 'Publishing',
    ];

    private const SALES_ROLES = ['Front Sales', 'Upseller', 'Project Manager', 'Vice President'];

    private const SALES_DEPARTMENTS = ['Australia' => 'Australia Sales', 'UK' => 'UK Sales', 'Ireland' => 'UK & Ireland Sales'];

    /** name => [start, end, flexible] */
    private const SHIFTS = [
        'production' => ['Production', '10:00', '19:00', false],
        'australia' => ['Australia', '04:00', '15:00', false],
        'uk' => ['UK & Ireland', '13:00', '22:00', false],
        'moiz' => ['Moiz Imran (9 AM - 5:30 PM)', '09:00', '17:30', false],
        'wfh' => ['Work from home (flexible 9 hours)', '09:00', '18:00', true],
    ];

    private const HEAD_OF_COMPANY_PRODUCTION = 'LUM-039';

    /** [code, department, role, level ('' | Junior | Sr. | Head), shift key, portal clock-in] */
    private const PEOPLE = [
        ['LUM-010', 'HR', 'HR', '', 'production', false],
        ['LUM-093', 'IT', 'IT', '', 'production', false],
        ['LUM-008', 'Production', 'Content Writer', '', 'production', false],
        ['LUM-018', 'Production', 'Content Writer', '', 'production', false],
        ['LUM-026', 'Production', 'Social Media Marketing', '', 'moiz', false],
        ['LUM-027', 'Production', 'Video Editor', '', 'production', false],
        ['LUM-029', 'Production', 'Video Editor', '', 'production', false],
        ['LUM-034', 'Production', 'Social Media Marketing', '', 'production', false],
        ['LUM-037', 'Production', 'Social Media Marketing', '', 'production', false],
        ['LUM-038', 'Production', 'Developer', 'Sr.', 'production', false],
        ['LUM-039', 'Production', 'Production', 'Head', 'production', false],
        ['LUM-041', 'Production', 'Content Writer', 'Head', 'production', false],
        ['LUM-058', 'Production', 'Designer', '', 'production', false],
        ['LUM-059', 'Production', 'SEO', '', 'production', false],
        ['LUM-062', 'Production', 'Video Editor', '', 'production', false],
        ['LUM-063', 'Production', 'Social Media Marketing', 'Junior', 'production', false],
        ['LUM-067', 'Production', 'Social Media Marketing', '', 'wfh', true],
        ['LUM-068', 'Production', 'Video Editor', 'Junior', 'production', false],
        ['LUM-074', 'Production', 'Designer', 'Sr.', 'production', false],
        ['LUM-077', 'Production', 'Designer', '', 'production', false],
        ['LUM-081', 'Production', 'SEO', '', 'production', false],
        ['LUM-084', 'Production', 'Social Media Marketing', '', 'production', false],
        ['LUM-085', 'Production', 'Content Writer', '', 'production', false],
        ['LUM-087', 'Production', 'Social Media Marketing', '', 'production', false],
        ['LUM-091', 'Production', 'SEO', '', 'production', false],
        ['LUM-003', 'UK', 'Vice President', 'Head', 'uk', false],
        ['LUM-004', 'UK', 'Project Manager', 'Sr.', 'uk', false],
        ['LUM-035', 'UK', 'Upseller', '', 'uk', false],
        ['LUM-055', 'UK', 'Front Sales', '', 'uk', false],
        ['LUM-070', 'UK', 'Front Sales', '', 'uk', false],
        ['LUM-071', 'UK', 'Front Sales', '', 'uk', false],
        ['LUM-079', 'Ireland', 'Upseller', '', 'uk', false],
        ['LUM-080', 'UK', 'Front Sales', '', 'uk', false],
        ['LUM-086', 'UK', 'Front Sales', '', 'uk', false],
        ['LUM-089', 'UK', 'Project Manager', '', 'uk', false],
        ['LUM-090', 'UK', 'Front Sales', '', 'uk', false],
        ['LUM-092', 'UK', 'Project Manager', '', 'uk', false],
        ['LUM-094', 'UK', 'Front Sales', 'Junior', 'uk', false],
        ['LUM-095', 'Ireland', 'Project Manager', '', 'uk', false],
        ['LUM-060', 'Australia', 'Upseller', '', 'australia', false],
        ['LUM-076', 'Australia', 'Vice President', 'Head', 'australia', false],
        ['LUM-088', 'Australia', 'Vice President', '', 'australia', false],
        ['LUM-096', 'Australia', 'Front Sales', '', 'australia', false],
        ['LUM-097', 'Australia', 'Project Manager', '', 'australia', false],
        ['LUM-100', 'Australia', 'Front Sales', 'Junior', 'australia', false],
        ['LUM-101', 'Australia', 'Front Sales', 'Junior', 'australia', false],
        ['LUM-045', 'Production', 'Developer', 'Head', 'production', false],
    ];

    private const RETRY_DAYS = 120;

    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $this->apply();
        $this->rebuildAttendance();
    }

    public function apply(): void
    {
        DB::transaction(function (): void {
            $departments = [
                'Production' => $this->department('Production', []),
                'HR' => $this->department('HR', []),
                'IT' => $this->department('IT', []),
            ];
            foreach (self::SALES_DEPARTMENTS as $name => $old) {
                $departments[$name] = $this->department($name, [$old]);
            }

            // The full set of designations per department.
            $wanted = [];
            $wanted[$departments['Production']] = ['Head of Production'];
            foreach (self::PRODUCTION_ROLES as $role => $team) {
                array_push($wanted[$departments['Production']], $role, "Junior {$role}", "Sr. {$role}", "Head of {$team}");
            }
            foreach (array_keys(self::SALES_DEPARTMENTS) as $name) {
                $wanted[$departments[$name]] = ['Head of Sales'];
                foreach (self::SALES_ROLES as $role) {
                    array_push($wanted[$departments[$name]], $role, "Junior {$role}", "Sr. {$role}");
                }
            }
            $wanted[$departments['HR']] = ['HR'];
            $wanted[$departments['IT']] = ['IT'];

            foreach ($wanted as $departmentId => $names) {
                foreach ($names as $name) {
                    $this->designation($departmentId, $name);
                }
            }

            $shifts = array_map(fn (array $s): int => $this->shift(...$s), self::SHIFTS);

            // Department, designation, shift and portal flag; managers in a second pass once everyone is placed.
            $placed = []; // code => [id, department, role, level]
            foreach (self::PEOPLE as [$code, $department, $role, $level, $shift, $portal]) {
                $employeeId = DB::table('employees')->where('employee_code', $code)->value('id');

                if ($employeeId === null) {
                    continue;
                }

                $update = [
                    'department_id' => $departments[$department],
                    'designation_id' => $this->designation($departments[$department], $this->title($department, $role, $level)),
                    'shift_id' => $shifts[$shift],
                    'updated_at' => now(),
                ];

                if ($portal) {
                    $update['portal_punch'] = true;
                }

                DB::table('employees')->where('id', $employeeId)->update($update);
                $placed[$code] = [(int) $employeeId, $department, $role, $level];
            }

            foreach ($placed as $code => [$id, $department, $role, $level]) {
                DB::table('employees')->where('id', $id)->update(['manager_id' => $this->managerOf($code, $placed)]);
            }

            $this->foldSubDepartments($departments['Production']);
            $this->removeUnused(array_keys($wanted), $wanted);
        });
    }

    public function down(): void
    {
        // Intentionally empty: the company's data stays.
    }

    /** "Sr. Developer", "Junior Front Sales", "Head of Development", "Head of Sales", "Head of Production"... */
    private function title(string $department, string $role, string $level): string
    {
        if ($level === 'Head') {
            return match (true) {
                $department === 'Production' && $role === 'Production' => 'Head of Production',
                isset(self::PRODUCTION_ROLES[$role]) => 'Head of '.self::PRODUCTION_ROLES[$role],
                isset(self::SALES_DEPARTMENTS[$department]) => 'Head of Sales',
                default => $role,
            };
        }

        return $level === '' ? $role : "{$level} {$role}";
    }

    /** @param  array<string, array{0: int, 1: string, 2: string, 3: string}>  $placed */
    private function managerOf(string $code, array $placed): ?int
    {
        [, $department, $role, $level] = $placed[$code];
        $deptHead = null;
        $roleHead = null;

        foreach ($placed as $other => [$id, $otherDepartment, $otherRole, $otherLevel]) {
            if ($other === $code || $otherDepartment !== $department || $otherLevel !== 'Head') {
                continue;
            }

            if ($other === self::HEAD_OF_COMPANY_PRODUCTION || ($department !== 'Production' && $deptHead === null)) {
                $deptHead = $id;
            }

            if ($department === 'Production' && $otherRole === $role) {
                $roleHead = $id;
            }
        }

        if ($code === self::HEAD_OF_COMPANY_PRODUCTION || ($department !== 'Production' && $level === 'Head')) {
            return null;
        }

        return $level === 'Head' ? $deptHead : ($roleHead ?? $deptHead);
    }

    /**
     * The id of the department called $name (top level), renaming the first existing $formerNames when it is missing.
     *
     * @param  list<string>  $formerNames
     */
    private function department(string $name, array $formerNames): int
    {
        $existing = DB::table('departments')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first(['id']);

        if ($existing === null) {
            foreach ($formerNames as $former) {
                $old = DB::table('departments')->whereRaw('LOWER(name) = ?', [mb_strtolower($former)])->first(['id']);

                if ($old !== null) {
                    DB::table('departments')->where('id', $old->id)->update(['name' => $name, 'parent_id' => null, 'updated_at' => now()]);

                    return (int) $old->id;
                }
            }

            return (int) DB::table('departments')->insertGetId(['name' => $name, 'parent_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        }

        DB::table('departments')->where('id', $existing->id)->whereNotNull('parent_id')->update(['parent_id' => null, 'updated_at' => now()]);

        // A department of the old name left over beside the new one: its people move to the new one.
        foreach ($formerNames as $former) {
            $old = DB::table('departments')->whereRaw('LOWER(name) = ?', [mb_strtolower($former)])->value('id');

            if ($old !== null && (int) $old !== (int) $existing->id) {
                $this->moveDepartment((int) $old, (int) $existing->id);
            }
        }

        return (int) $existing->id;
    }

    private function designation(int $departmentId, string $name): int
    {
        $id = DB::table('designations')->where('department_id', $departmentId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');

        return $id !== null ? (int) $id : (int) DB::table('designations')->insertGetId([
            'department_id' => $departmentId, 'name' => $name, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function shift(string $name, string $start, string $end, bool $flexible): int
    {
        $default = DB::table('shifts')->where('is_default', true)->first(['grace_minutes', 'half_day_hours', 'weekly_offs']);
        $values = [
            'start_time' => $start,
            'end_time' => $end,
            'is_flexible' => $flexible,
            'updated_at' => now(),
        ];
        $id = DB::table('shifts')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');

        if ($id !== null) {
            DB::table('shifts')->where('id', $id)->update($values);

            return (int) $id;
        }

        return (int) DB::table('shifts')->insertGetId($values + [
            'name' => $name,
            'grace_minutes' => $default->grace_minutes ?? 15,
            'half_day_hours' => $default->half_day_hours ?? 4,
            'weekly_offs' => $default->weekly_offs ?? json_encode(['saturday', 'sunday']),
            'is_default' => false,
            'created_at' => now(),
        ]);
    }

    /** People and designations of $from move to $to (same designation name, created there when missing). */
    private function moveDepartment(int $from, int $to): void
    {
        $people = DB::table('employees')->where('department_id', $from)->get(['id', 'designation_id']);

        foreach ($people as $person) {
            $name = (string) DB::table('designations')->where('id', $person->designation_id)->value('name');
            DB::table('employees')->where('id', $person->id)->update([
                'department_id' => $to,
                'designation_id' => $this->designation($to, $name),
                'updated_at' => now(),
            ]);
        }

        $this->deleteIfUnused($from);
    }

    /** Production's sub-departments: their people (anyone not in the sheet) move to Production, then they go. */
    private function foldSubDepartments(int $production): void
    {
        foreach (DB::table('departments')->where('parent_id', $production)->pluck('id') as $child) {
            $this->moveDepartment((int) $child, $production);
        }
    }

    /**
     * Designations nobody holds any more in the restructured departments, then any department left empty.
     *
     * @param  list<int>  $departmentIds
     * @param  array<int, array<int, string>>  $wanted
     */
    private function removeUnused(array $departmentIds, array $wanted): void
    {
        foreach ($departmentIds as $departmentId) {
            $keep = array_map('mb_strtolower', $wanted[$departmentId]);
            $unused = DB::table('designations')->where('department_id', $departmentId)
                ->whereNotIn('id', DB::table('employees')->select('designation_id'))
                ->get(['id', 'name']);

            foreach ($unused as $designation) {
                if (! in_array(mb_strtolower((string) $designation->name), $keep, true)) {
                    $this->tryDelete('designations', (int) $designation->id);
                }
            }
        }
    }

    private function deleteIfUnused(int $departmentId): void
    {
        if (DB::table('employees')->where('department_id', $departmentId)->exists()
            || DB::table('departments')->where('parent_id', $departmentId)->exists()) {
            return;
        }

        foreach (DB::table('designations')->where('department_id', $departmentId)->pluck('id') as $designation) {
            $this->tryDelete('designations', (int) $designation);
        }

        if (! DB::table('designations')->where('department_id', $departmentId)->exists()) {
            $this->tryDelete('departments', $departmentId);
        }
    }

    /** Deletes one row unless something still points at it (a KPI, a past record): then it is kept. */
    private function tryDelete(string $table, int $id): void
    {
        try {
            DB::transaction(fn () => DB::table($table)->where('id', $id)->delete());
        } catch (Throwable) {
            // Still referenced: keep it.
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
            $from = max($start, CarbonImmutable::parse($today)->subDays(self::RETRY_DAYS)->format('Y-m-d'));

            if ($from <= $today) {
                app(AttendanceRebuilder::class)->rebuildRange($from, $today);
            }
        } catch (Throwable $e) {
            Log::warning('Attendance rebuild after the team restructure failed: '.$e->getMessage());
        }
    }
};
