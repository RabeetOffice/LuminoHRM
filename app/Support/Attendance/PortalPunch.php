<?php

namespace App\Support\Attendance;

use App\Models\DevicePunch;
use App\Models\Employee;

/**
 * Clock in / clock out from the portal, for people who cannot use the attendance machine (work from home, another
 * office). HR / Admin turn it on per person (employees.portal_punch, "Can clock in from the portal"); the person then
 * sees a card on the Dashboard and on My Attendance (card()) and posts to PortalPunchController.
 *
 * A portal punch is an ordinary punch (device_punches, source "portal", no device, the request IP kept): the same
 * rebuild decides the day from it, with the same rules as machine punches, so a portal punch and a machine punch on the
 * same day simply count together.
 *
 * The button label is kept simple: an odd number of the person's punches on today's attendance day (every source)
 * means they are in, so the next one is a clock-out; otherwise a clock-in. The day itself is decided by the rebuild
 * (first punch in, last punch out), whatever the button said.
 */
final class PortalPunch
{
    /** Who may punch from the portal: currently working (the same statuses the machine user ID assignment uses). */
    public const WORKING_STATUSES = ['active', 'probation'];

    /** A second portal punch less than this many seconds after the previous one is refused (a double click). */
    public const GUARD_SECONDS = 60;

    /** Whether $employee may clock in / out from the portal now. */
    public static function allowed(?Employee $employee): bool
    {
        return $employee !== null
            && (bool) $employee->portal_punch
            && in_array($employee->status, self::WORKING_STATUSES, true);
    }

    /**
     * The card for $employeeId, or null when they may not punch from the portal: today's attendance day, its punch
     * times ("H:i", oldest first, every source) and which button comes next.
     *
     * @return array{date: string, punches: list<string>, next: 'in'|'out'}|null
     */
    public static function card(?int $employeeId, AttendanceClock $clock): ?array
    {
        if ($employeeId === null) {
            return null;
        }

        $employee = Employee::query()->find($employeeId, ['id', 'status', 'portal_punch']);

        if (! self::allowed($employee)) {
            return null;
        }

        $today = $clock->attendanceToday();
        $punches = self::todaysTimes((int) $employeeId, $today);

        return [
            'date' => $today,
            'punches' => $punches,
            'next' => count($punches) % 2 === 1 ? 'out' : 'in',
        ];
    }

    /**
     * The person's punch times on attendance day $date, "H:i", oldest first.
     *
     * @return list<string>
     */
    public static function todaysTimes(int $employeeId, string $date): array
    {
        $times = DevicePunch::query()->toBase()
            ->where('employee_id', $employeeId)
            ->where('punch_date', $date)
            ->orderBy('punch_time')
            ->orderBy('id')
            ->pluck('punch_time')
            ->all();

        return array_values(array_map(fn (mixed $time): string => substr(is_string($time) ? $time : '', 11, 5), $times));
    }
}
