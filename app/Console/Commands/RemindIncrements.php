<?php

namespace App\Console\Commands;

use App\Mail\IncrementsDue;
use App\Models\User;
use App\Support\Growth\IncrementRoster;
use App\Support\Growth\IncrementSchedule;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * hrm:increments-remind (routes/console.php, daily). Mails every active HR / Admin user (increments.manage) the people
 * whose increment is due, overdue or due within the reminder window (Settings > Increments) and who were not mailed for
 * that due month before. Each (person, due month) is mailed once: increment_reminders records it in the same
 * transaction that queues the mails (queued after the commit). A recipient is never sent their own name. Idempotent.
 */
class RemindIncrements extends Command
{
    protected $signature = 'hrm:increments-remind';

    protected $description = 'Mail HR and Admin about increments coming up';

    public function handle(): int
    {
        $today = IncrementSchedule::today();
        $window = IncrementSchedule::remindDays();

        $due = array_values(array_filter(
            IncrementRoster::people($today),
            fn (array $row) => IncrementSchedule::inWindow($row['due'], $today, $window),
        ));

        if ($due === []) {
            return self::SUCCESS;
        }

        $sent = DB::table('increment_reminders')
            ->whereIn('employee_id', array_map(fn (array $row) => (int) $row['employee']->id, $due))
            ->get(['employee_id', 'due_month'])
            ->map(fn ($r) => $r->employee_id.'|'.$r->due_month)
            ->flip();

        $fresh = array_values(array_filter($due, fn (array $row) => ! isset($sent[$row['employee']->id.'|'.$row['due']])));

        if ($fresh === []) {
            return self::SUCCESS;
        }

        $recipients = User::permission('increments.manage')->where('is_active', true)->orderBy('id')->get();

        DB::transaction(function () use ($fresh, $recipients): void {
            foreach ($fresh as $row) {
                DB::table('increment_reminders')->insertOrIgnore([
                    'employee_id' => $row['employee']->id,
                    'due_month' => $row['due'],
                    'sent_at' => now(),
                ]);
            }

            foreach ($recipients as $user) {
                $people = [];

                foreach ($fresh as $row) {
                    if ((int) $row['employee']->id !== (int) $user->employee_id) {
                        $people[] = ['name' => $row['employee']->full_name, 'designation' => $row['employee']->designation?->name, 'due_month' => $row['due']];
                    }
                }

                if ($people !== []) {
                    Mail::to($user)->queue(new IncrementsDue($user->name, $people));
                }
            }
        });

        $this->info(count($fresh).' increment reminder(s) sent.');

        return self::SUCCESS;
    }
}
