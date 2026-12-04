<?php

namespace App\Support\Growth;

use App\Models\Employee;
use App\Models\SalaryIncrement;
use App\Support\EmployeeFiles;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everyone employed now (active or probation, not past the last working day) with their increment due month, as the Increments page, the dashboard card
 * and the daily reminder read it. Three queries whatever the number of people: the people (with designation and
 * department), their last approved increments, and their pending proposals.
 *
 *   IncrementRoster::people('2026-12-04');                 // every person, soonest due first
 *   IncrementRoster::dashboard('2026-12-04');              // the card: due this month (or overdue) and inside the window
 */
final class IncrementRoster
{
    /**
     * @param  (callable(Builder<Employee>): mixed)|null  $narrow  extra conditions on the employee query
     * @return list<array{employee: Employee, due: string, status: string, days: int, last: string|null, pending: int|null}>
     */
    public static function people(string $today, ?callable $narrow = null): array
    {
        $query = Employee::query()
            ->whereIn('status', IncrementSchedule::EMPLOYED)
            // Not someone still marked active after their last working day (the rest of the app treats them as gone).
            ->where(fn (Builder $q) => $q->whereNull('last_working_day')->orWhere('last_working_day', '>=', $today))
            ->whereNotNull('joining_date')
            ->with(['designation:id,name', 'department:id,name']);

        if ($narrow !== null) {
            $narrow($query);
        }

        $employees = $query->get();
        $ids = array_values(array_map('intval', $employees->modelKeys()));
        $last = IncrementSchedule::lastIncrements($ids);
        $pending = $ids === [] ? [] : SalaryIncrement::query()->whereIn('employee_id', $ids)->where('status', 'pending')
            ->pluck('id', 'employee_id')->mapWithKeys(fn ($id, $employeeId) => [(int) $employeeId => (int) $id])->all();
        $cycle = IncrementSchedule::cycleMonths();

        $rows = [];

        foreach ($employees as $employee) {
            $id = (int) $employee->id;
            $due = IncrementSchedule::dueMonth($employee->next_increment_month, $employee->joining_date->format('Y-m-d'), $last[$id] ?? null, $today, $cycle);

            $rows[] = [
                'employee' => $employee,
                'due' => $due,
                'status' => IncrementSchedule::status($due, $today),
                'days' => IncrementSchedule::daysUntil($due, $today),
                'last' => $last[$id] ?? null,
                'pending' => $pending[$id] ?? null,
            ];
        }

        usort($rows, fn (array $a, array $b) => [$a['due'], $a['employee']->full_name, $a['employee']->id] <=> [$b['due'], $b['employee']->full_name, $b['employee']->id]);

        return $rows;
    }

    /**
     * The dashboard card: people due this month or overdue, and people whose due month starts within the reminder window.
     * Names, designations and months only: never a salary figure.
     *
     * @return array{window_days: int, due_count: int, upcoming_count: int, people: list<array{id: int, name: string, designation: string|null, photo_url: string|null, due_month: string, status: string, days: int, proposed: bool}>}
     */
    public static function dashboard(string $today): array
    {
        $window = IncrementSchedule::remindDays();
        $people = [];
        $due = 0;

        foreach (self::people($today) as $row) {
            if (! IncrementSchedule::inWindow($row['due'], $today, $window)) {
                continue;
            }

            if (in_array($row['status'], [IncrementSchedule::OVERDUE, IncrementSchedule::THIS_MONTH], true)) {
                $due++;
            }

            $people[] = [
                'id' => (int) $row['employee']->id,
                'name' => $row['employee']->full_name,
                'designation' => $row['employee']->designation?->name,
                'photo_url' => EmployeeFiles::photoUrl($row['employee']),
                'due_month' => $row['due'],
                'status' => $row['status'],
                'days' => $row['days'],
                'proposed' => $row['pending'] !== null,
            ];
        }

        return [
            'window_days' => $window,
            'due_count' => $due,
            'upcoming_count' => count($people) - $due,
            'people' => $people,
        ];
    }
}
