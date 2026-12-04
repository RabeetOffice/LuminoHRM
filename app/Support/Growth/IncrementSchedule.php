<?php

namespace App\Support\Growth;

use App\Models\Attendance;
use App\Models\Employee;
use App\Models\SalaryIncrement;
use App\Support\Attendance\AttendanceClock;
use App\Support\Settings;
use DateTimeImmutable;

/**
 * When each person's increment is due, and the increment settings as the code uses them (Settings > Increments, read at
 * runtime and clamped to sane bounds, so a hand-edited row cannot break the page).
 *
 *   IncrementSchedule::dueMonth('2027-01', '2025-03-10', null, '2026-12-04');   // "2027-01": next_increment_month wins
 *   IncrementSchedule::dueMonth(null, '2025-03-10', null, '2026-12-04');        // "2027-03": Mar 2025 + 6, +12, +18, +24 -> first not past
 *   IncrementSchedule::dueMonth(null, '2025-03-10', '2026-08', '2026-12-04');   // "2027-02": six months after the last increment
 *   IncrementSchedule::dueMonth(null, '2025-03-10', '2026-04', '2026-12-04');   // "2026-10": overdue, nobody acted on it
 *   IncrementSchedule::status('2026-11', '2026-12-04');                          // "overdue"
 *
 * Due month: the employee's next_increment_month when set (approving or skipping moves it on), else the first cycle month
 * after the last approved increment, even when past (overdue: nobody acted on it); with no increment recorded yet, the
 * first cycle month after joining that is not in the past (the cycles before the app are unknown).
 */
final class IncrementSchedule
{
    public const OVERDUE = 'overdue';

    public const THIS_MONTH = 'due_this_month';

    public const NEXT_MONTH = 'due_next_month';

    public const UPCOMING = 'upcoming';

    /** The statuses an employee may be in, for filters (in display order). */
    public const STATUSES = [self::OVERDUE, self::THIS_MONTH, self::NEXT_MONTH, self::UPCOMING];

    /** Employment statuses that get increments (the people counted as employed). */
    public const EMPLOYED = ['active', 'probation'];

    public static function cycleMonths(): int
    {
        return max(1, min((int) config('hrm.increments.max_cycle_months'), (int) Settings::get('increments.cycle_months', 6)));
    }

    public static function remindDays(): int
    {
        return max(0, min((int) config('hrm.increments.max_remind_days'), (int) Settings::get('increments.remind_days', 30)));
    }

    public static function defaultBp(): int
    {
        return max(0, (int) Settings::get('increments.default_bp', 1000));
    }

    /**
     * The performance scale, rating 1 first.
     *
     * @return list<array{rating: int, label: string, bp: int}>
     */
    public static function scale(): array
    {
        $scale = [];

        foreach (array_values((array) Settings::get('increments.scale', [])) as $i => $row) {
            $row = is_array($row) ? $row : [];
            $scale[] = [
                'rating' => $i + 1,
                'label' => is_string($row['label'] ?? null) && $row['label'] !== '' ? $row['label'] : 'Rating '.($i + 1),
                'bp' => max(0, (int) ($row['bp'] ?? 0)),
            ];
        }

        return $scale;
    }

    /** @return array{rating: int, label: string, bp: int}|null */
    public static function rating(?int $rating): ?array
    {
        foreach (self::scale() as $row) {
            if ($row['rating'] === $rating) {
                return $row;
            }
        }

        return null;
    }

    /** Today in the company's zone, "Y-m-d" (frozen time in tests moves it). */
    public static function today(): string
    {
        return app(AttendanceClock::class)->today()->format('Y-m-d');
    }

    /** "Y-m" plus (or minus) $months months. */
    public static function addMonths(string $month, int $months): string
    {
        [$year, $mon] = array_map('intval', explode('-', $month));
        $index = $year * 12 + ($mon - 1) + $months;

        return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
    }

    /**
     * @param  string|null  $stored  the employee's next_increment_month ("Y-m")
     * @param  string  $joiningDate  "Y-m-d"
     * @param  string|null  $lastIncrement  the effective month of the last approved increment ("Y-m")
     * @param  string  $today  "Y-m-d"
     */
    public static function dueMonth(?string $stored, string $joiningDate, ?string $lastIncrement, string $today, ?int $cycle = null): string
    {
        if ($stored !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $stored) === 1) {
            return $stored;
        }

        $cycle ??= self::cycleMonths();
        $current = substr($today, 0, 7);
        $anchor = $lastIncrement ?? substr($joiningDate, 0, 7);
        $due = self::addMonths($anchor, $cycle);

        // Without an increment recorded here, the cycles before the app are unknown (paid or not): the first coming one
        // is shown. After a recorded increment, a cycle nobody acted on stays due and shows as overdue.
        if ($due < $current && $lastIncrement === null) {
            // Whole cycles to skip, at once rather than in a loop.
            $behind = self::monthsBetween($due, $current);
            $due = self::addMonths($due, intdiv($behind + $cycle - 1, $cycle) * $cycle);
        }

        return $due;
    }

    public static function status(string $due, string $today): string
    {
        $current = substr($today, 0, 7);

        return match (true) {
            $due < $current => self::OVERDUE,
            $due === $current => self::THIS_MONTH,
            $due === self::addMonths($current, 1) => self::NEXT_MONTH,
            default => self::UPCOMING,
        };
    }

    /** Days from today to the 1st of the due month: 0 once the month has started (or passed). */
    public static function daysUntil(string $due, string $today): int
    {
        $from = new DateTimeImmutable($today);
        $to = new DateTimeImmutable($due.'-01');

        return $to <= $from ? 0 : (int) $from->diff($to)->days;
    }

    /** Due (or overdue), or starting within the reminder window. */
    public static function inWindow(string $due, string $today, ?int $remindDays = null): bool
    {
        return $due <= substr($today, 0, 7) || self::daysUntil($due, $today) <= ($remindDays ?? self::remindDays());
    }

    /**
     * Per employee id, the effective month of their latest approved increment. One query.
     *
     * @param  list<int>  $employeeIds
     * @return array<int, string>
     */
    public static function lastIncrements(array $employeeIds): array
    {
        if ($employeeIds === []) {
            return [];
        }

        return SalaryIncrement::query()
            ->whereIn('employee_id', $employeeIds)
            ->where('status', 'approved')
            ->groupBy('employee_id')
            ->selectRaw('employee_id, MAX(effective_month) as last_month')
            ->pluck('last_month', 'employee_id')
            ->mapWithKeys(fn ($month, $id) => [(int) $id => (string) $month])
            ->all();
    }

    /** The due month of one employee (one query for their last increment). */
    public static function dueFor(Employee $employee, ?string $today = null): string
    {
        $last = self::lastIncrements([(int) $employee->id])[(int) $employee->id] ?? null;

        return self::dueMonth($employee->next_increment_month, $employee->joining_date->format('Y-m-d'), $last, $today ?? self::today());
    }

    /**
     * The attendance over the cycle that leads to $due: from N months before the due month (or the joining date, when
     * later) to the end of the month before it (or today, when earlier). Closed and open days alike; pending days have no
     * status and are not counted.
     *
     * @return array{from: string, to: string, late: int, absent: int, half_day: int, on_leave: int}
     */
    public static function attendance(Employee $employee, string $due, string $today): array
    {
        $from = max(self::addMonths($due, -self::cycleMonths()).'-01', $employee->joining_date->format('Y-m-d'));
        $monthBefore = new DateTimeImmutable(self::addMonths($due, -1).'-01');
        $to = min($monthBefore->format('Y-m-t'), $today);

        $counts = $to < $from ? collect() : Attendance::query()
            ->where('employee_id', $employee->id)
            ->whereBetween('date', [$from, $to])
            ->whereIn('status', ['late', 'absent', 'half_day', 'on_leave'])
            ->toBase()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'from' => $from,
            'to' => $to,
            'late' => (int) ($counts['late'] ?? 0),
            'absent' => (int) ($counts['absent'] ?? 0),
            'half_day' => (int) ($counts['half_day'] ?? 0),
            'on_leave' => (int) ($counts['on_leave'] ?? 0),
        ];
    }

    private static function monthsBetween(string $from, string $to): int
    {
        [$fy, $fm] = array_map('intval', explode('-', $from));
        [$ty, $tm] = array_map('intval', explode('-', $to));

        return ($ty - $fy) * 12 + ($tm - $fm);
    }
}
