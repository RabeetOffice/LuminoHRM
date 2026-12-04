<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Support\Assets\DashboardAssets;
use App\Support\Attendance\AttendanceClock;
use App\Support\Attendance\DashboardAttendance;
use App\Support\Attendance\MonthGrid;
use App\Support\Attendance\PortalPunch;
use App\Support\EmployeeAccess;
use App\Support\EmployeeFiles;
use App\Support\Exits\DashboardExits;
use App\Support\Growth\IncrementRoster;
use App\Support\Growth\IncrementSchedule;
use App\Support\Leave\DashboardLeave;
use App\Support\Leave\LeaveBalances;
use App\Support\Payroll\DashboardPayroll;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The dashboard. Every figure is worked out here, for the viewer, and a figure the viewer may not have is ABSENT from
 * the props (not zero, not empty):
 *
 *   employeeCount  {scope: 'company'|'team', total, probation}  for employees.view-all / employees.view-team only.
 *                  Active + probation employees inside EmployeeAccess::scope (Admin/HR: the company; a Manager:
 *                  their own record + direct reports). A plain Employee gets no key and no tile.
 *   birthdays      {month, label, today, people: [{id, name, designation, department, photo_url, day, is_today}]}  for
 *                  employees.view-all only (the date of birth is restricted). Active + probation people working today
 *                  (joined, not past the last working day, as on the leave calendar) whose birthday
 *                  falls in the current month of the company's display zone, sorted by day; 29 February birthdays show
 *                  on the 28th in other years. Only the day of the month is sent: never the year or the full date.
 *   attendanceToday, lateToday, attendanceTrend
 *                  for attendance.view-all / attendance.view-team only, over the same people as employeeCount
 *                  (App\Support\Attendance\DashboardAttendance: today's counts, today's late people, the last 30 closed
 *                  days). Nobody outside the scope is counted or named.
 *   myAttendance   for everyone else with an employee record: their own month so far (MonthGrid totals) and today.
 *   portalPunch    {date, punches, next}  for a person allowed to clock in from the portal (PortalPunch::card): today's
 *                  punch times and whether the button clocks in or out. Absent otherwise.
 *   attendanceDay  {date, calendar_date, differs, cutoff}  with either of the above: the attendance day the "today"
 *                  figures belong to. After midnight and before the day cutoff it is the previous calendar day
 *                  (differs = true), and the page labels the figures with it.
 *   pendingLeaves, onLeaveToday, leaveByStatus
 *                  for leave.approve-all / leave.approve-team only (App\Support\Leave\DashboardLeave): open requests
 *                  the viewer may decide now (the "Waiting for me" count), who is on approved leave on the attendance
 *                  day (names, type, full or half; leavers left out), and this month's requests by status. Everyone for
 *                  leave.approve-all, else own record + direct reports. Never a reason or an attachment.
 *   hasEmployee    bool: the account is linked to an employee record.
 *   myLeave        {year, lines, total_available}  for everyone with an employee record who lacks payroll.view (the
 *                  "Leave Balance" tile replaces "Payroll This Month"): their own balance lines for the current leave
 *                  year; total_available sums the paid lines only.
 *   payrollThisMonth {month, label, status: none|draft|approved|paid, headcount, net (paisa), run_id, url}  for
 *                  payroll.view only (App\Support\Payroll\DashboardPayroll): the run of the month before the current
 *                  attendance month (paid in the first days of this month). No salary figure reaches anyone else.
 *   latestPayslip  {month, label, net (paisa), download_url}  for everyone with an employee record: their OWN latest
 *                  line of an approved or paid run (never a draft); absent when there is none.
 *   myAssets       {count, names, more}  for everyone with an employee record: how many assets they hold, the names of the
 *                  first 5 and how many more there are (App\Support\Assets\DashboardAssets). No cost, no codes, nobody
 *                  else's assets; absent without an employee record.
 *   increments     {window_days, due_count, upcoming_count, people: [{id, name, designation, photo_url, due_month, status,
 *                  days, proposed}]}  for increments.manage only (App\Support\Growth\IncrementRoster::dashboard): people
 *                  whose increment is due this month or overdue, and people due within the reminder window (Settings >
 *                  Increments). Names and months only: never a salary figure.
 *   exitsWaiting   {count, items: [{id, label, url}]}  for exit.clearance / exit.approve-team / exit.manage only
 *                  (App\Support\Exits\DashboardExits): exits waiting for the viewer's decision (their manager step, or the
 *                  final step), approved exits with clearance unfinished (exit.clearance) and settlements ready to approve
 *                  (exit.manage). Names and stages only; no reason, no figure. The card shows above zero.
 *   upcomingLeavers {count, names, more}  for exit.clearance only: approved exits with the last working day in the next 30
 *                  days, up to five names.
 */
class DashboardController extends Controller
{
    /** The statuses counted as "employed". */
    public const COUNTED = ['active', 'probation'];

    public function index(Request $request, AttendanceClock $clock, LeaveBalances $balances): Response
    {
        $user = $request->user();
        $access = new EmployeeAccess($user);
        // Whether the account is linked to an employee record (the page words its empty cards by it).
        $props = ['hasEmployee' => $user->employee_id !== null && Employee::query()->whereKey($user->employee_id)->exists()];

        if ($user->canAny(['employees.view-all', 'employees.view-team'])) {
            $props['employeeCount'] = $this->employeeCount($access, $user->can('employees.view-all'));
        }

        if ($user->can('employees.view-all')) {
            $props['birthdays'] = $this->birthdays($access);
        }

        if ($user->canAny(['attendance.view-all', 'attendance.view-team'])) {
            // The same people as the employee count: EmployeeAccess::scope (Admin/HR: everyone; Manager: own + reports).
            // Whoever sees every attendance record also sees every punch (even of an unknown machine user).
            $attendance = new DashboardAttendance($clock, $access->scope(Employee::query()), $user->can('attendance.view-all'));
            $props['attendanceDay'] = DashboardAttendance::day($clock);
            $props['attendanceToday'] = $attendance->today();
            $props['lateToday'] = $attendance->late();
            $props['attendanceTrend'] = $attendance->trend();
        } elseif ($user->employee_id !== null) {
            $props['attendanceDay'] = DashboardAttendance::day($clock);
            $props['myAttendance'] = $this->myAttendance($clock, (int) $user->employee_id);
        }

        $portal = PortalPunch::card($user->employee_id, $clock);

        if ($portal !== null) {
            $props['portalPunch'] = $portal;
        }

        if ($user->canAny(['leave.approve-all', 'leave.approve-team'])) {
            $leave = new DashboardLeave($clock, $user);
            $props['pendingLeaves'] = $leave->pending();
            $props['onLeaveToday'] = $leave->onLeaveToday();
            $props['leaveByStatus'] = $leave->byStatus();
        }

        if ($user->employee_id !== null && ! $user->can('payroll.view')) {
            $mine = DashboardLeave::mine($balances, $clock, (int) $user->employee_id);

            if ($mine !== null) {
                $props['myLeave'] = $mine;
            }
        }

        if ($user->can('payroll.view')) {
            $props['payrollThisMonth'] = DashboardPayroll::thisMonth($clock);
        }

        if ($user->employee_id !== null) {
            $payslip = DashboardPayroll::latestPayslip((int) $user->employee_id);

            if ($payslip !== null) {
                $props['latestPayslip'] = $payslip;
            }
        }

        if ($user->employee_id !== null) {
            $props['myAssets'] = DashboardAssets::mine((int) $user->employee_id);
        }

        if ($user->can('increments.manage')) {
            $props['increments'] = IncrementRoster::dashboard(IncrementSchedule::today());
        }

        if ($user->canAny(['exit.clearance', 'exit.approve-team', 'exit.manage'])) {
            $props['exitsWaiting'] = DashboardExits::waiting($user);
        }

        if ($user->can('exit.clearance')) {
            $props['upcomingLeavers'] = DashboardExits::upcoming();
        }

        return Inertia::render('dashboard', $props);
    }

    /**
     * The viewer's own month so far (MonthGrid totals: never pending, nothing outside the employment window or after
     * today), and today's status. Null when the account's employee record is gone.
     *
     * @return array{month: string, label: string, totals: array<string, int|float>, today: array{status: string|null, clock_in: string|null, clock_out: string|null}|null}|null
     */
    private function myAttendance(AttendanceClock $clock, int $employeeId): ?array
    {
        $employee = Employee::query()->find($employeeId, ['id', 'joining_date', 'last_working_day']);

        if ($employee === null) {
            return null;
        }

        $grid = MonthGrid::for(MonthGrid::currentMonth($clock), $clock);

        if ($grid === null) {
            return null;
        }

        $row = $grid->rows([$employee])[$employee->id];
        $todayIndex = (int) substr($clock->attendanceToday(), 8, 2) - 1;
        $cell = $row['cells'][$todayIndex] ?? null;

        return [
            'month' => $grid->month,
            'label' => $grid->label(),
            'totals' => $row['totals'],
            'today' => $cell === null ? null : [
                'status' => array_search($cell[0], MonthGrid::CODES, true) ?: null,
                'clock_in' => is_string($cell[2]) ? $cell[2] : null,
                'clock_out' => is_string($cell[3]) ? $cell[3] : null,
            ],
        ];
    }

    /** @return array{scope: string, total: int, probation: int} */
    private function employeeCount(EmployeeAccess $access, bool $company): array
    {
        $byStatus = $access->scope(Employee::query())
            ->whereIn('status', self::COUNTED)
            ->toBase()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'scope' => $company ? 'company' : 'team',
            'total' => (int) $byStatus->sum(),
            'probation' => (int) ($byStatus['probation'] ?? 0),
        ];
    }

    /**
     * Everyone working today (active or probation, joined, not past the last working day) whose birthday falls in the
     * current month of the company's display zone, sorted by day then name. Each person carries only the day of the month (never the year or the full date).
     *
     * @return array{month: int, label: string, today: int, people: list<array{id: int, name: string, designation: string|null, department: string|null, photo_url: string|null, day: int, is_today: bool}>}
     */
    private function birthdays(EmployeeAccess $access): array
    {
        $today = Date::now()->setTimezone($this->displayZone());
        $month = (int) $today->format('n');
        $day = (int) $today->format('j');
        // Born on 29 February: celebrated on 28 February when this year has no 29th.
        $leapless = $month === 2 && ! $today->isLeapYear();
        $date = $today->format('Y-m-d');

        $people = $access->scope(Employee::query())
            ->whereIn('status', self::COUNTED)
            // Working today, as on the leave calendar: not past their last working day, and already started. "<"
            // tomorrow, not "<=" today: SQLite may hold "Y-m-d 00:00:00".
            ->where(fn ($q) => $q->whereNull('last_working_day')->orWhere('last_working_day', '>=', $date))
            ->where('joining_date', '<', $today->copy()->addDay()->format('Y-m-d'))
            ->whereNotNull('dob')
            ->whereMonth('dob', $month)
            // dob is read only to work out the day of the month; it is never sent.
            ->select(['id', 'first_name', 'last_name', 'department_id', 'designation_id', 'photo_path', 'dob', 'updated_at'])
            ->with(['designation:id,name', 'department:id,name'])
            ->get();

        $rows = $people->map(function (Employee $e) use ($day, $leapless) {
            $born = (int) $e->dob->format('j');
            $celebrated = $leapless && $born === 29 ? 28 : $born;

            return [
                'id' => $e->id,
                'name' => $e->full_name,
                'designation' => $e->designation?->name,
                'department' => $e->department?->name,
                'photo_url' => EmployeeFiles::photoUrl($e),
                'day' => $celebrated,
                'is_today' => $celebrated === $day,
            ];
        })->sortBy([['day', 'asc'], ['name', 'asc'], ['id', 'asc']]);

        return [
            'month' => $month,
            'label' => $today->format('F'),
            'today' => $day,
            'people' => array_values($rows->all()),
        ];
    }

    /** The company display timezone, or the app timezone when the setting is unusable. */
    private function displayZone(): string
    {
        $zone = (string) settings('company.timezone', config('app.timezone'));

        try {
            new \DateTimeZone($zone);
        } catch (\Throwable) {
            return (string) config('app.timezone');
        }

        return $zone;
    }
}
