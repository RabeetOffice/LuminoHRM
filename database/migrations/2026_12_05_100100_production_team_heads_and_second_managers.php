<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Data migration (1.4.2): Production's team heads and second managers, as the owner confirmed them on 2026-12-05.
//   - Heads (matched by employee code): LUM-045 Head of Development, LUM-027 Head of Video Editing, LUM-074 Head of
//     Design, LUM-041 Head of Content Writing, and LUM-039 Head of Production (already set by 2026_12_04_110000; made
//     sure here). A missing designation is created in Production.
//   - The four team heads report to LUM-039 (manager_id) and have no second manager.
//   - Team members report to their team head (manager_id) and ALSO to LUM-039 (second_manager_id): developers LUM-038;
//     video editors LUM-029, LUM-062, LUM-068; designers LUM-058, LUM-077; content writers LUM-008, LUM-018, LUM-085.
//   - Everyone else in Production (not LUM-039, not a head, not in those teams) reports to LUM-039, with no second
//     manager. LUM-039's own managers are left as they are.
//   - A code that does not exist is skipped; without LUM-039 or a Production department nothing changes. A team member
//     whose head is missing reports to LUM-039 alone.
// Query builder only: no model events or audit entries (a system write). Running it again changes nothing.
// Test databases start empty, so up() does nothing under the test runner; the tests call apply() directly.
return new class extends Migration
{
    private const DEPARTMENT = 'Production';

    private const HEAD_OF_PRODUCTION = 'LUM-039';

    /** code => designation */
    private const HEADS = [
        'LUM-039' => 'Head of Production',
        'LUM-045' => 'Head of Development',
        'LUM-027' => 'Head of Video Editing',
        'LUM-074' => 'Head of Design',
        'LUM-041' => 'Head of Content Writing',
    ];

    /** team head code => member codes */
    private const TEAMS = [
        'LUM-045' => ['LUM-038'],
        'LUM-027' => ['LUM-029', 'LUM-062', 'LUM-068'],
        'LUM-074' => ['LUM-058', 'LUM-077'],
        'LUM-041' => ['LUM-008', 'LUM-018', 'LUM-085'],
    ];

    public function up(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        $this->apply();
    }

    public function apply(): void
    {
        DB::transaction(function (): void {
            $production = DB::table('departments')->whereRaw('LOWER(name) = ?', [mb_strtolower(self::DEPARTMENT)])->orderBy('id')->value('id');
            $top = $this->employeeId(self::HEAD_OF_PRODUCTION);

            if ($production === null || $top === null) {
                return;
            }

            $production = (int) $production;

            foreach (self::HEADS as $code => $title) {
                $id = $this->employeeId($code);

                if ($id === null) {
                    continue;
                }

                $update = ['department_id' => $production, 'designation_id' => $this->designation($production, $title)];

                if ($code !== self::HEAD_OF_PRODUCTION) {
                    $update += ['manager_id' => $top, 'second_manager_id' => null];
                }

                $this->update($id, $update);
            }

            $placed = array_keys(self::HEADS);

            foreach (self::TEAMS as $head => $members) {
                $headId = $this->employeeId($head);

                foreach ($members as $code) {
                    $id = $this->employeeId($code);
                    $placed[] = $code;

                    if ($id !== null) {
                        $this->update($id, $headId === null
                            ? ['manager_id' => $top, 'second_manager_id' => null]
                            : ['manager_id' => $headId, 'second_manager_id' => $top]);
                    }
                }
            }

            $others = DB::table('employees')
                ->where('department_id', $production)
                ->whereNotIn('employee_code', $placed)
                ->pluck('id');

            foreach ($others as $id) {
                $this->update((int) $id, ['manager_id' => $top, 'second_manager_id' => null]);
            }
        });
    }

    public function down(): void
    {
        // Intentionally empty: the company's data stays.
    }

    private function employeeId(string $code): ?int
    {
        $id = DB::table('employees')->where('employee_code', $code)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** The id of the designation called $name in the department, created when missing. */
    private function designation(int $departmentId, string $name): int
    {
        $id = DB::table('designations')->where('department_id', $departmentId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->value('id');

        return $id !== null ? (int) $id : (int) DB::table('designations')->insertGetId([
            'department_id' => $departmentId, 'name' => $name, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * Writes only the columns that differ (updated_at only then), so a second run changes nothing.
     *
     * @param  array<string, int|null>  $values
     */
    private function update(int $id, array $values): void
    {
        $row = (array) DB::table('employees')->where('id', $id)->first(array_keys($values));
        $changed = array_filter($values, fn ($value, string $column) => ($row[$column] === null ? null : (int) $row[$column]) !== $value, ARRAY_FILTER_USE_BOTH);

        if ($changed !== []) {
            DB::table('employees')->where('id', $id)->update($changed + ['updated_at' => now()]);
        }
    }
};
