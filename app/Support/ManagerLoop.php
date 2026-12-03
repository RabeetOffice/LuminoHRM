<?php

namespace App\Support;

use App\Models\Employee;

/**
 * Keeps the reporting lines free of loops: nobody is, directly or through others, their own manager. A reporting line
 * is either manager (manager_id or second_manager_id), so "above" and "below" follow both.
 *
 * Both walks keep a visited set and a hard cap, so a loop that already exists in corrupt data (or a runaway chain) ends
 * the walk instead of hanging the request.
 */
final class ManagerLoop
{
    /** Longest chain either walk follows. Real organisations are a few levels deep. */
    public const MAX_DEPTH = 100;

    /** Most people the upward walk visits (two managers each, so the walk is a graph, not a chain). */
    private const MAX_VISITED = 2000;

    /**
     * Would making $managerId a manager (first or second) of $employeeId put the employee above themselves?
     * Walks up from the proposed manager through both managers of each person; true when the walk reaches the employee,
     * or runs past the caps (a chain that deep cannot be trusted). A loop elsewhere in the data that does not include the
     * employee is not a new cycle, so the walk just stops there.
     */
    public static function wouldCreateCycle(int $employeeId, ?int $managerId, int $maxDepth = self::MAX_DEPTH): bool
    {
        if ($managerId === null) {
            return false;
        }

        $visited = [];
        $level = [$managerId];

        for ($depth = 0; $level !== []; $depth++) {
            if ($depth > $maxDepth || count($visited) > self::MAX_VISITED) {
                return true;
            }

            $next = [];

            foreach ($level as $current) {
                if ($current === $employeeId) {
                    return true;
                }

                $visited[$current] = true;
            }

            foreach (Employee::query()->whereKey($level)->get(['id', 'manager_id', 'second_manager_id']) as $row) {
                foreach ([$row->manager_id, $row->second_manager_id] as $up) {
                    if ($up !== null && ! isset($visited[(int) $up])) {
                        $next[(int) $up] = (int) $up;
                    }
                }
            }

            $level = array_values($next);
        }

        return false;
    }

    /**
     * Everyone below $employeeId at any depth, through either manager (the people who cannot be chosen as their manager).
     *
     * @return list<int>
     */
    public static function descendantIds(int $employeeId, int $maxDepth = self::MAX_DEPTH): array
    {
        $seen = [$employeeId => true];
        $found = [];
        $level = [$employeeId];

        for ($depth = 0; $depth < $maxDepth && $level !== []; $depth++) {
            $next = [];

            $below = Employee::query()
                ->where(fn ($q) => $q->whereIn('manager_id', $level)->orWhereIn('second_manager_id', $level))
                ->pluck('id');

            foreach ($below as $id) {
                $id = (int) $id;

                if (! isset($seen[$id])) {
                    $seen[$id] = true;
                    $found[] = $id;
                    $next[] = $id;
                }
            }

            $level = $next;
        }

        return $found;
    }
}
