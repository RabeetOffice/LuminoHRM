<?php

namespace App\Http\Controllers;

use App\Actions\Employees\ChangeReportingLine;
use App\Models\Employee;
use App\Models\OrgChartPosition;
use App\Support\Audit\Audit;
use App\Support\EmployeeAccess;
use App\Support\EmployeeFiles;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The organization chart. The people come ONLY from EmployeeAccess::scope (Admin and HR: everyone; a Manager: themself
 * and their direct reports), and only active and probation employees are drawn. Each node carries the name, code,
 * designation, department, photo route and second manager (when shown) and nothing else (no email, phone, CNIC, dates or status).
 *
 * `manager_id` in a node is rewritten to the nearest ancestor that is ALSO in the chart: a person whose manager is
 * hidden (inactive, resigned, terminated, or outside the viewer's scope) hangs under the first shown person above
 * them, or becomes a root when there is none. The walk keeps a visited set and a depth cap, so a reporting loop in old
 * or imported data cannot hang the request. A loop among shown people is left in the data; the page breaks it
 * (resources/js/lib/org-tree.ts).
 */
class OrganizationChartController extends Controller
{
    /** The statuses drawn on the chart. */
    public const STATUSES = ['active', 'probation'];

    /** How far up a hidden chain is followed before giving up (a root). Far deeper than any real company. */
    public const MAX_DEPTH = 1000;

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->canAny(['employees.view-all', 'employees.view-team']), 403);

        // One query for the people, two for their departments and designations (eager loaded).
        $people = (new EmployeeAccess($user))->scope(Employee::query())
            ->whereIn('status', self::STATUSES)
            ->select(['id', 'employee_code', 'first_name', 'last_name', 'department_id', 'designation_id', 'manager_id', 'second_manager_id', 'photo_path', 'updated_at'])
            ->with(['department:id,name,parent_id', 'department.parent:id,name', 'designation:id,name'])
            ->orderBy('id')
            ->get();

        $shown = array_fill_keys($people->pluck('id')->all(), true);
        $parents = $this->parentsIfNeeded($people->all(), $shown);

        $nodes = $people->map(function (Employee $e) use ($shown, $parents) {
            $manager = self::nearestShown($e->manager_id, $shown, $parents);

            return [
                'id' => $e->id,
                'name' => $e->full_name,
                'code' => $e->employee_code,
                'designation' => $e->designation?->name,
                'department' => $e->department?->label(),
                'photo_url' => EmployeeFiles::photoUrl($e),
                // Never the person themself (a loop through hidden people can lead back to them).
                'manager_id' => $manager === $e->id ? null : $manager,
                // A dotted "also reports to" hint: only when that second manager is on the chart, and never the
                // person themself or the manager they already hang under.
                'second_manager_id' => $e->second_manager_id !== null
                    && isset($shown[$e->second_manager_id])
                    && $e->second_manager_id !== $e->id
                    && $e->second_manager_id !== $manager
                    ? (int) $e->second_manager_id : null,
            ];
        })->values()->all();

        // The shared saved layout, for the people on this chart only: [{id, x, y}, ...].
        $positions = OrgChartPosition::query()
            ->whereIn('employee_id', array_keys($shown))
            ->orderBy('employee_id')
            ->get(['employee_id', 'x', 'y'])
            ->map(fn (OrgChartPosition $p) => ['id' => $p->employee_id, 'x' => $p->x, 'y' => $p->y])
            ->values()->all();

        return Inertia::render('organization-chart/index', [
            'nodes' => $nodes,
            'positions' => $positions,
            // Drag-to-connect is the employee edit's permission (it changes manager_id); others get a read-only chart.
            'canEdit' => $user->can('employees.manage'),
        ]);
    }

    /**
     * PATCH organization-chart/{employee}/manager: set or clear the first and/or second manager (the keys sent are
     * the ones that change). Same rules and audit as the employee edit (ChangeReportingLine). JSON: the stored ids.
     */
    public function manager(Request $request, Employee $employee, ChangeReportingLine $change): JsonResponse
    {
        $data = $request->validate([
            'manager_id' => ['sometimes', 'nullable', 'integer'],
            'second_manager_id' => ['sometimes', 'nullable', 'integer'],
        ]);
        abort_if($data === [], 422, 'Send manager_id or second_manager_id.');

        // Only people the viewer can see (the chart's own scope) may be moved or chosen.
        $access = new EmployeeAccess($request->user());
        abort_unless($access->canView($employee), 403);

        foreach ($data as $id) {
            if ($id !== null) {
                $other = Employee::query()->whereKey((int) $id)->first();
                abort_unless($other !== null && $access->canView($other), 422, 'Choose someone on the chart.');
            }
        }

        $changed = $change->handle($employee, $data, $request->user());
        $employee->refresh();

        return response()->json([
            'changed' => $changed,
            'manager_id' => $employee->manager_id,
            'second_manager_id' => $employee->second_manager_id,
        ]);
    }

    /** How far from the origin a card may be saved (canvas pixels). Far beyond any real chart. */
    public const MAX_COORD = 1_000_000;

    /**
     * PUT organization-chart/positions: save where cards sit on the shared layout (Arrange). Body:
     * {positions: [{id, x, y}, ...]}; x and y null removes that person's saved spot (undo back to the automatic
     * layout). Only people the viewer can see. Moving cards changes nobody's reporting line and is not audited
     * (only a reset is). JSON: how many rows were written.
     */
    public function positions(Request $request): JsonResponse
    {
        $data = $request->validate([
            'positions' => ['required', 'array', 'min:1', 'max:2000'],
            'positions.*.id' => ['required', 'integer', 'distinct'],
            'positions.*.x' => ['present', 'nullable', 'integer', 'between:-'.self::MAX_COORD.','.self::MAX_COORD, 'required_with:positions.*.y'],
            'positions.*.y' => ['present', 'nullable', 'integer', 'between:-'.self::MAX_COORD.','.self::MAX_COORD, 'required_with:positions.*.x'],
        ]);

        /** @var list<array{id: int, x: int|null, y: int|null}> $rows */
        $rows = $data['positions'];
        $ids = array_map(fn (array $r): int => (int) $r['id'], $rows);

        $visible = (new EmployeeAccess($request->user()))->scope(Employee::query())->whereKey($ids)->count();
        abort_unless($visible === count($ids), 422, 'Choose people on the chart.');

        $by = $request->user()->getKey();
        $now = now();
        $place = [];
        $clear = [];

        foreach ($rows as $row) {
            if ($row['x'] === null || $row['y'] === null) {
                $clear[] = (int) $row['id'];
            } else {
                $place[] = [
                    'employee_id' => (int) $row['id'],
                    'x' => (int) $row['x'],
                    'y' => (int) $row['y'],
                    'updated_by' => $by,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::transaction(function () use ($place, $clear): void {
            if ($clear !== []) {
                OrgChartPosition::query()->whereIn('employee_id', $clear)->delete();
            }

            if ($place !== []) {
                OrgChartPosition::query()->upsert($place, ['employee_id'], ['x', 'y', 'updated_by', 'updated_at']);
            }
        });

        return response()->json(['saved' => count($place), 'cleared' => count($clear)]);
    }

    /**
     * DELETE organization-chart/positions: "Auto arrange". Clears the whole shared layout, so everyone sees the
     * automatic tree again, and writes one audit entry. JSON: how many saved spots were cleared.
     */
    public function resetPositions(Request $request): JsonResponse
    {
        $cleared = DB::transaction(function () use ($request): int {
            $count = OrgChartPosition::query()->count();
            OrgChartPosition::query()->delete();

            Audit::record('organization', 'Organization chart layout reset', null, [
                'old' => ['saved card positions' => $count],
                'attributes' => ['saved card positions' => 0],
            ], $request->user());

            return $count;
        });

        return response()->json(['cleared' => $cleared]);
    }

    /**
     * The whole id => manager_id map, read only when some shown person's manager is not shown (one extra, flat
     * query of two integer columns; it never leaves the server). Otherwise an empty map, since nothing needs walking.
     *
     * @param  array<int, Employee>  $people
     * @param  array<int, true>  $shown
     * @return array<int, int|null>
     */
    private function parentsIfNeeded(array $people, array $shown): array
    {
        foreach ($people as $e) {
            if ($e->manager_id !== null && ! isset($shown[$e->manager_id])) {
                return Employee::query()->pluck('manager_id', 'id')
                    ->map(fn ($id) => $id === null ? null : (int) $id)
                    ->all();
            }
        }

        return [];
    }

    /**
     * The first id on the chain starting at $managerId (the manager, then their manager ...) that is shown, or null.
     * Stops at a repeated id (a loop) and after MAX_DEPTH steps.
     *
     * @param  array<int, true>  $shown
     * @param  array<int, int|null>  $parents
     */
    public static function nearestShown(?int $managerId, array $shown, array $parents): ?int
    {
        $current = $managerId;
        $seen = [];

        for ($step = 0; $current !== null && $step < self::MAX_DEPTH; $step++) {
            if (isset($shown[$current])) {
                return $current;
            }

            if (isset($seen[$current])) {
                return null;
            }

            $seen[$current] = true;
            $current = $parents[$current] ?? null;
        }

        return null;
    }
}
