<?php

namespace App\Http\Controllers\Growth;

use App\Actions\Growth\IncrementDecisions;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Payroll\SalaryProfileController;
use App\Http\Requests\Growth\IncrementReasonRequest;
use App\Http\Requests\Growth\IncrementRequest;
use App\Models\Department;
use App\Models\Employee;
use App\Models\SalaryIncrement;
use App\Models\SalaryProfile;
use App\Models\User;
use App\Support\Growth\IncrementRoster;
use App\Support\Growth\IncrementSchedule;
use App\Support\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Growth > Increments: who is due an increment, the proposal form, and the decisions.
 *
 * GET  /growth/increments?search=&department=&status=        can:increments.manage
 * GET  /growth/increments/{employee}                         can:increments.manage (the person's page and form)
 * POST /growth/increments/{employee}                         can:increments.manage (propose)
 * POST /growth/increments/{employee}/skip                    can:increments.manage
 * POST /growth/increments/proposals/{increment}/approve      can:increments.approve
 * POST /growth/increments/proposals/{increment}/reject       can:increments.approve
 *
 * Salary figures (current basic and gross, old and new basic) are part of these pages: increments.manage is Admin and HR,
 * the same people as payroll.view. A person whose due month is computed (no next_increment_month) is never overdue.
 */
class IncrementController extends Controller
{
    public function index(Request $request): Response
    {
        $today = IncrementSchedule::today();
        $search = ListQuery::stringParam($request, 'search');
        $departmentId = $this->departmentId($request);
        $status = $request->query('status');
        $status = is_string($status) && in_array($status, IncrementSchedule::STATUSES, true) ? $status : null;

        $all = IncrementRoster::people($today, function (Builder $q) use ($search, $departmentId): void {
            $q->when($departmentId !== null, fn (Builder $w) => $w->where('department_id', $departmentId))
                ->when($search !== '', fn (Builder $w) => $w->where(fn (Builder $s) => $s
                    ->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('employee_code', 'like', "%{$search}%")));
        });

        $counts = array_fill_keys(IncrementSchedule::STATUSES, 0);
        foreach ($all as $row) {
            $counts[$row['status']]++;
        }

        $rows = array_values(array_filter($all, fn (array $row) => $status === null || $row['status'] === $status));
        $ids = array_map(fn (array $row) => (int) $row['employee']->id, $rows);
        $profiles = SalaryProfile::query()->whereIn('employee_id', $ids)->with('components')
            ->orderBy('effective_from')->orderBy('id')->get()->groupBy('employee_id');
        $lastBp = $this->lastPercents($ids);

        return Inertia::render('growth/increments/index', [
            'rows' => array_map(function (array $row) use ($profiles, $today, $lastBp): array {
                $e = $row['employee'];
                $current = SalaryProfileController::currentOf($profiles->get($e->id)?->all() ?? [], $today);

                return [
                    'id' => (int) $e->id,
                    'code' => $e->employee_code,
                    'name' => $e->full_name,
                    'designation' => $e->designation?->name,
                    'department' => $e->department?->name,
                    'joining_date' => $e->joining_date->format('Y-m-d'),
                    'salary' => $current === null ? null : ['basic' => (int) $current->basic, 'gross' => $current->gross()],
                    'last' => $row['last'] === null ? null : ['month' => $row['last'], 'bp' => $lastBp[(int) $e->id] ?? null],
                    'due_month' => $row['due'],
                    'status' => $row['status'],
                    'days' => $row['days'],
                    'pending' => $row['pending'] !== null,
                ];
            }, $rows),
            'counts' => $counts,
            'filters' => ['search' => $search, 'department' => $departmentId, 'status' => $status],
            'departments' => Department::query()->orderBy('name')->get(['id', 'name'])->map(fn (Department $d) => ['id' => $d->id, 'name' => $d->name])->all(),
            'cycleMonths' => IncrementSchedule::cycleMonths(),
            'today' => $today,
        ]);
    }

    public function show(Request $request, Employee $employee): Response
    {
        /** @var User $user */
        $user = $request->user();
        $today = IncrementSchedule::today();
        $due = IncrementSchedule::dueFor($employee, $today);
        $employee->load(['designation:id,name', 'department:id,name']);

        $profiles = SalaryProfile::query()->where('employee_id', $employee->id)->with('components')
            ->orderBy('effective_from')->orderBy('id')->get()->all();
        $current = SalaryProfileController::currentOf($profiles, $today);

        $history = SalaryIncrement::query()->where('employee_id', $employee->id)
            ->with(['proposer:id,name', 'decider:id,name'])
            ->orderByDesc('id')->get();
        $pending = $history->firstWhere('status', 'pending');
        $own = $user->employee_id !== null && (int) $user->employee_id === (int) $employee->id && ! $user->hasRole('admin');
        $sales = (bool) settings('increments.show_sales') && $employee->sales_target !== null;

        return Inertia::render('growth/increments/show', [
            'employee' => [
                'id' => (int) $employee->id,
                'code' => $employee->employee_code,
                'name' => $employee->full_name,
                'designation' => $employee->designation?->name,
                'department' => $employee->department?->name,
                'joining_date' => $employee->joining_date->format('Y-m-d'),
                'status' => $employee->status,
            ],
            'salary' => $current === null ? null : [
                'basic' => (int) $current->basic,
                'gross' => $current->gross(),
                'effective_from' => $current->effective_from->toDateString(),
            ],
            'due' => [
                'month' => $due,
                'status' => IncrementSchedule::status($due, $today),
                'days' => IncrementSchedule::daysUntil($due, $today),
                'stored' => $employee->next_increment_month !== null,
            ],
            'attendance' => settings('increments.show_attendance') ? IncrementSchedule::attendance($employee, $due, $today) : null,
            'sales' => $sales ? ['target' => (int) $employee->sales_target, 'currency' => $employee->sales_target_currency] : null,
            'scale' => IncrementSchedule::scale(),
            'defaultBp' => IncrementSchedule::defaultBp(),
            'cycleMonths' => IncrementSchedule::cycleMonths(),
            'pending' => $pending === null ? null : self::row($pending),
            'history' => array_values($history->where('status', '!=', 'pending')->map(fn (SalaryIncrement $i) => self::row($i))->all()),
            'can' => [
                'propose' => ! $own && $current !== null && $pending === null,
                'decide' => ! $own && $user->can('increments.approve'),
                'skip' => ! $own && $pending === null,
            ],
        ]);
    }

    public function store(IncrementRequest $request, Employee $employee, IncrementDecisions $decisions): RedirectResponse
    {
        $decisions->propose($request->user(), $employee, $request->incrementData());

        return to_route('growth.increments.show', $employee)->with('success', 'Increment proposed.');
    }

    public function skip(IncrementReasonRequest $request, Employee $employee, IncrementDecisions $decisions): RedirectResponse
    {
        $decisions->skip($request->user(), $employee, (string) $request->validated('reason'));

        return to_route('growth.increments.show', $employee)->with('success', 'Cycle skipped. The next increment moves on a cycle.');
    }

    public function approve(Request $request, SalaryIncrement $increment, IncrementDecisions $decisions): RedirectResponse
    {
        $decisions->approve($request->user(), $increment);

        return to_route('growth.increments.show', $increment->employee_id)->with('success', 'Increment approved. The new salary is saved.');
    }

    public function reject(IncrementReasonRequest $request, SalaryIncrement $increment, IncrementDecisions $decisions): RedirectResponse
    {
        $decisions->reject($request->user(), $increment, (string) $request->validated('reason'));

        return to_route('growth.increments.show', $increment->employee_id)->with('success', 'Proposal rejected.');
    }

    /**
     * One increment row as the person's page shows it (amounts in paisa, the percentage in basis points).
     *
     * @return array<string, mixed>
     */
    public static function row(SalaryIncrement $i): array
    {
        return [
            'id' => $i->id,
            'status' => $i->status,
            'cycle_month' => $i->cycle_month,
            'effective_month' => $i->effective_month,
            'rating' => $i->rating,
            'rating_label' => $i->rating_label,
            'old_basic' => $i->old_basic,
            'new_basic' => $i->new_basic,
            'bp' => $i->percentBp(),
            'strengths' => $i->strengths,
            'improvements' => $i->improvements,
            'attendance' => $i->attendance,
            'sales' => $i->sales_target === null ? null : ['target' => $i->sales_target, 'currency' => $i->sales_currency, 'achieved' => $i->sales_achieved],
            'reason' => $i->reason,
            'proposed_by' => $i->proposer?->name,
            'decided_by' => $i->decider?->name,
            'decided_on' => $i->decided_at?->format('Y-m-d'),
            'proposed_on' => $i->created_at?->format('Y-m-d'),
        ];
    }

    /**
     * Per employee, the percentage of their latest approved increment (basis points). One query.
     *
     * @param  list<int>  $ids
     * @return array<int, int|null>
     */
    private function lastPercents(array $ids): array
    {
        $result = [];

        foreach (SalaryIncrement::query()->whereIn('employee_id', $ids)->where('status', 'approved')
            ->orderBy('effective_month')->orderBy('id')->get(['employee_id', 'old_basic', 'new_basic']) as $i) {
            $result[(int) $i->employee_id] = $i->percentBp();
        }

        return $result;
    }

    private function departmentId(Request $request): ?int
    {
        $value = $request->query('department');

        if (! is_scalar($value) || ! ctype_digit((string) $value) || strlen((string) $value) > 9) {
            return null;
        }

        return Department::query()->whereKey((int) $value)->exists() ? (int) $value : null;
    }
}
