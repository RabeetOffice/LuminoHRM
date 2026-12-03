<?php

use App\Support\Attendance\AttendanceClock;
use App\Support\Attendance\AttendanceRebuilder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

// Data migration: days closed before the full-shift rule (1.3.0) and its 5-minute leeway (1.3.1) kept their old Late
// mark, because a closed day is only decided again when something changes it. This decides every day since the
// attendance start date again with the rules in force now. Manual rows and locked payroll months are left alone by
// the rebuilder. Running it again changes nothing. A failure is logged and does not stop the update: the same can be
// done by hand with `php artisan hrm:attendance-rebuild --from=... --to=...`.
return new class extends Migration
{
    /** Rebuilds at most this many days back from today, so a long-running site cannot time out the update. */
    private const MAX_DAYS = 120;

    public function up(): void
    {
        $start = AttendanceClock::startDate();

        if ($start === null) {
            return;
        }

        try {
            $today = app(AttendanceClock::class)->attendanceToday();
            $earliest = CarbonImmutable::parse($today)->subDays(self::MAX_DAYS)->format('Y-m-d');
            $from = max($start, $earliest);

            if ($from <= $today) {
                app(AttendanceRebuilder::class)->rebuildRange($from, $today);
            }
        } catch (Throwable $e) {
            Log::warning('Attendance rebuild for the full-shift rule failed: '.$e->getMessage());
        }
    }

    public function down(): void
    {
        // Nothing to undo: the days are decided from the punches and can be rebuilt at any time.
    }
};
