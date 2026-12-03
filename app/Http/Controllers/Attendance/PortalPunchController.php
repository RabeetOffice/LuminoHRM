<?php

namespace App\Http\Controllers\Attendance;

use App\Http\Controllers\Controller;
use App\Models\DevicePunch;
use App\Models\Employee;
use App\Models\User;
use App\Support\Attendance\AttendanceClock;
use App\Support\Attendance\AttendanceRebuilder;
use App\Support\Attendance\PortalPunch;
use App\Support\Attendance\PunchIngestor;
use App\Support\PayrollLock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * POST /my/attendance/punch: the signed-in person clocks in or out from the portal (see App\Support\Attendance\
 * PortalPunch). Their OWN record only: the account's employee_id; nothing in the request names a person.
 *
 * Refused (403) without an employee record, without "Can clock in from the portal" or when not Active / Probation.
 * Refused with a message (nothing stored) when today's attendance day is in a frozen payroll month (PayrollLock, the
 * person's variant) or when their previous portal punch was less than PortalPunch::GUARD_SECONDS ago. Both checks and
 * the insert run under the employee row lock (lock order: employee, then payroll_runs, then attendance), so two clicks
 * at once store one punch.
 *
 * The punch time is now on the company wall clock (AttendanceClock::now(), settings('company.timezone')), stored naive
 * like a machine punch (the machines are set to the same zone by the iclock handshake), and the request IP is kept.
 * The day is marked for a rebuild exactly as an ATTLOG upload marks it (PunchIngestor::storePortal) and then decided
 * at once, so the person sees the result straight away; should that fail, the every-minute rebuild of marked days
 * decides it as it does for machine punches.
 */
class PortalPunchController extends Controller
{
    public function store(Request $request, AttendanceClock $clock, PunchIngestor $ingestor, AttendanceRebuilder $rebuilder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_if($user->employee_id === null, 403);

        $time = $clock->now()->format('Y-m-d H:i:s');
        $date = $clock->attendanceDateFor($time);
        $ip = $request->ip();

        /** @var array{0: 'ok'|'error', 1: string, 2: Employee|null} $outcome */
        $outcome = DB::transaction(function () use ($user, $time, $date, $ip, $ingestor): array {
            $employee = Employee::query()->whereKey($user->employee_id)->lockForUpdate()->first();

            abort_if($employee === null || ! PortalPunch::allowed($employee), 403);
            $month = substr($date, 0, 7);

            if (PayrollLock::isLockedFor((int) $employee->id, $month)) {
                return ['error', PayrollLock::messageForEmployee((int) $employee->id, $month), null];
            }

            $previous = DevicePunch::query()->toBase()
                ->where('employee_id', $employee->id)
                ->where('source', 'portal')
                ->max('punch_time');

            if (is_string($previous) && abs(strtotime($time) - strtotime(substr($previous, 0, 19))) < PortalPunch::GUARD_SECONDS) {
                return ['error', 'You punched less than a minute ago. Wait a moment before punching again.', null];
            }

            // Odd punches before this one: they were in, so this is the clock-out (the label the card showed).
            $out = count(PortalPunch::todaysTimes((int) $employee->id, $date)) % 2 === 1;
            $ingestor->storePortal($employee, $time, $ip);

            return ['ok', ($out ? 'Clocked out at ' : 'Clocked in at ').substr($time, 11, 5).'.', $employee];
        });

        [$status, $message, $employee] = $outcome;

        if ($status === 'error' || $employee === null) {
            return back()->with('error', $message);
        }

        try {
            $rebuilder->rebuild($employee, $date);
        } catch (Throwable $e) {
            // The day stays marked (needs_rebuild): the every-minute rebuild decides it. The punch itself is stored.
            report($e);
        }

        return back()->with('success', $message);
    }
}
