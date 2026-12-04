<?php

namespace App\Actions\Growth;

use App\Actions\Payroll\SaveSalaryProfile;
use App\Http\Controllers\Payroll\SalaryProfileController;
use App\Models\Employee;
use App\Models\SalaryComponent;
use App\Models\SalaryIncrement;
use App\Models\SalaryProfile;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\Growth\IncrementSchedule;
use App\Support\Payroll\Money;
use App\Support\PayrollLock;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Growth > Increments: propose, approve, reject and skip. Each runs in ONE transaction whose first statement locks the
 * employee row (the payroll lock order: employee, then the run rows PayrollLock share-locks), and reads its decisions
 * after the lock.
 *
 *   $d->propose($hr, $employee, $data);     // a pending proposal (one at a time per person)
 *   $d->approve($admin, $increment);        // new salary profile from the 1st of the effective month, due month moves on
 *   $d->reject($admin, $increment, 'Budget');
 *   $d->skip($hr, $employee, 'On long leave'); // records the skipped cycle and moves the due month on
 *
 * Approving goes through SaveSalaryProfile::create, so its rules apply unchanged: payroll.run and not one's own salary
 * (403), not before joining, not in or before an approved / paid payroll month or a settled month, not twice on one
 * date. Its effective_from refusals come back on effective_month. The new profile copies the tax rule and every
 * component of the profile in force on that date; only the basic changes.
 *
 * Audited (area performance, shown as Growth; subject the employee): "Increment proposed|approved|rejected|skipped" with
 * the months, the rating and (proposals) the old and new basic in paisa and as text. The salary profile writes its own
 * payroll entry; moving next_increment_month writes the employee's own entry.
 */
class IncrementDecisions
{
    public function __construct(private readonly SaveSalaryProfile $salaries) {}

    /**
     * @param  array{rating: int|null, strengths: string|null, improvements: string|null, new_basic: int, effective_month: string, sales_achieved: int|null}  $data
     */
    public function propose(User $by, Employee $employee, array $data): SalaryIncrement
    {
        return DB::transaction(function () use ($by, $employee, $data): SalaryIncrement {
            $locked = $this->lockEmployee($by, $employee->id);
            $this->checkEmployed($locked, 'increment');

            if (SalaryIncrement::query()->where('employee_id', $locked->id)->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['increment' => "{$locked->full_name} already has a proposal waiting. Approve or reject it first."]);
            }

            $today = IncrementSchedule::today();
            $due = IncrementSchedule::dueFor($locked, $today);
            $month = (string) $data['effective_month'];
            $this->checkMonth($locked, $month);

            $current = $this->profileOn($locked, $month.'-01');
            $rating = IncrementSchedule::rating($data['rating'] ?? null);
            $sales = (bool) settings('increments.show_sales') && $locked->sales_target !== null;

            $increment = new SalaryIncrement;
            $increment->forceFill([
                'employee_id' => $locked->id,
                'status' => 'pending',
                'cycle_month' => $due,
                'effective_month' => $month,
                'rating' => $rating['rating'] ?? null,
                'rating_label' => $rating['label'] ?? null,
                'old_basic' => (int) $current->basic,
                'new_basic' => (int) $data['new_basic'],
                'strengths' => $data['strengths'] ?? null,
                'improvements' => $data['improvements'] ?? null,
                'attendance' => settings('increments.show_attendance') ? IncrementSchedule::attendance($locked, $due, $today) : null,
                'sales_target' => $sales ? $locked->sales_target : null,
                'sales_currency' => $sales ? $locked->sales_target_currency : null,
                'sales_achieved' => $sales ? ($data['sales_achieved'] ?? null) : null,
                'proposed_by' => $by->id,
            ])->save();

            Audit::record('performance', 'Increment proposed', $locked, ['increment' => $increment->id, 'attributes' => self::snapshot($increment)], $by);

            return $increment;
        }, 3);
    }

    public function approve(User $by, SalaryIncrement $increment): SalaryIncrement
    {
        return DB::transaction(function () use ($by, $increment): SalaryIncrement {
            $locked = $this->lockEmployee($by, $increment->employee_id);
            $current = $this->lockPending($increment);
            $this->checkEmployed($locked, 'increment');
            $month = (string) $current->effective_month;
            $this->checkMonth($locked, $month);

            $base = $this->profileOn($locked, $month.'-01');

            try {
                $profile = $this->salaries->create($by, $locked, [
                    'effective_from' => $month.'-01',
                    'basic' => (int) $current->new_basic,
                    'tax_mode' => $base->tax_mode,
                    'tax_value' => (int) $base->tax_value,
                    'tax_base' => $base->tax_base,
                    'note' => 'Increment'.(($bp = self::bp((int) $base->basic, (int) $current->new_basic)) === null ? '' : ' of '.SaveSalaryProfile::percent(abs($bp)).'%'),
                    'components' => $base->components->map(fn (SalaryComponent $c) => [
                        'name' => $c->name, 'type' => $c->type, 'amount' => (int) $c->amount, 'is_taxable' => (bool) $c->is_taxable,
                    ])->all(),
                ]);
            } catch (ValidationException $e) {
                throw ValidationException::withMessages(['effective_month' => $e->errors()['effective_from'][0] ?? $e->getMessage()]);
            }

            $current->forceFill([
                'status' => 'approved',
                // The basic the new salary actually replaces (it may have changed since the proposal).
                'old_basic' => (int) $base->basic,
                'salary_profile_id' => $profile->id,
                'decided_by' => $by->id,
                'decided_at' => now(),
            ])->save();

            $next = IncrementSchedule::addMonths($month, IncrementSchedule::cycleMonths());
            $locked->forceFill(['next_increment_month' => $next])->save();

            Audit::record('performance', 'Increment approved', $locked, [
                'increment' => $current->id,
                'profile' => $profile->id,
                'attributes' => [...self::snapshot($current), 'next_increment_month' => $next],
            ], $by);

            return $current;
        }, 3);
    }

    public function reject(User $by, SalaryIncrement $increment, string $reason): SalaryIncrement
    {
        return DB::transaction(function () use ($by, $increment, $reason): SalaryIncrement {
            $locked = $this->lockEmployee($by, $increment->employee_id);
            $current = $this->lockPending($increment);

            $current->forceFill([
                'status' => 'rejected',
                'reason' => $reason,
                'decided_by' => $by->id,
                'decided_at' => now(),
            ])->save();

            Audit::record('performance', 'Increment rejected', $locked, [
                'increment' => $current->id,
                'attributes' => ['cycle_month' => $current->cycle_month, 'effective_month' => $current->effective_month, 'reason' => $reason],
            ], $by);

            return $current;
        }, 3);
    }

    public function skip(User $by, Employee $employee, string $reason): SalaryIncrement
    {
        return DB::transaction(function () use ($by, $employee, $reason): SalaryIncrement {
            $locked = $this->lockEmployee($by, $employee->id);
            $this->checkEmployed($locked, 'reason');

            if (SalaryIncrement::query()->where('employee_id', $locked->id)->where('status', 'pending')->exists()) {
                throw ValidationException::withMessages(['reason' => 'A proposal is waiting. Approve or reject it before skipping the cycle.']);
            }

            $due = IncrementSchedule::dueFor($locked);
            $next = IncrementSchedule::addMonths($due, IncrementSchedule::cycleMonths());

            $increment = new SalaryIncrement;
            $increment->forceFill([
                'employee_id' => $locked->id,
                'status' => 'skipped',
                'cycle_month' => $due,
                'reason' => $reason,
                'proposed_by' => $by->id,
                'decided_by' => $by->id,
                'decided_at' => now(),
            ])->save();

            $locked->forceFill(['next_increment_month' => $next])->save();

            Audit::record('performance', 'Increment skipped', $locked, [
                'increment' => $increment->id,
                'attributes' => ['cycle_month' => $due, 'reason' => $reason, 'next_increment_month' => $next],
            ], $by);

            return $increment;
        }, 3);
    }

    /** The increment of $new over $old in basis points, rounded half up (negative for a cut); null without an old basic. */
    public static function bp(int $old, int $new): ?int
    {
        return (new SalaryIncrement)->forceFill(['old_basic' => $old, 'new_basic' => $new])->percentBp();
    }

    /**
     * The proposal as the audit log records it.
     *
     * @return array<string, mixed>
     */
    public static function snapshot(SalaryIncrement $i): array
    {
        return [
            'cycle_month' => $i->cycle_month,
            'effective_month' => $i->effective_month,
            'rating' => $i->rating,
            'rating_label' => $i->rating_label,
            'old_basic' => $i->old_basic,
            'old_basic_text' => $i->old_basic === null ? null : Money::format($i->old_basic),
            'new_basic' => $i->new_basic,
            'new_basic_text' => $i->new_basic === null ? null : Money::format($i->new_basic),
            'sales_achieved' => $i->sales_achieved,
        ];
    }

    /**
     * First statement of the transaction: the employee row lock. Never one's own increment unless Admin (as salaries).
     *
     * @throws AuthorizationException
     */
    private function lockEmployee(User $by, int $employeeId): Employee
    {
        $locked = Employee::query()->whereKey($employeeId)->lockForUpdate()->firstOrFail();

        if (! $by->hasRole('admin') && $by->employee_id !== null && (int) $by->employee_id === (int) $locked->id) {
            throw new AuthorizationException('You cannot decide your own increment.');
        }

        return $locked;
    }

    /**
     * Increments are for people employed now (active or probation, not past the last working day), as on the roster. A
     * pending proposal of someone who has left can still be rejected. Read after the employee lock.
     *
     * @throws ValidationException
     */
    private function checkEmployed(Employee $employee, string $key): void
    {
        $lastDay = $employee->last_working_day?->format('Y-m-d');

        if (! in_array($employee->status, IncrementSchedule::EMPLOYED, true) || ($lastDay !== null && $lastDay < IncrementSchedule::today())) {
            throw ValidationException::withMessages([$key => $employee->full_name.' is no longer employed, so there is no increment to decide.']);
        }
    }

    /** @throws ValidationException */
    private function lockPending(SalaryIncrement $increment): SalaryIncrement
    {
        $current = SalaryIncrement::query()->whereKey($increment->id)->lockForUpdate()->firstOrFail();

        if ($current->status !== 'pending') {
            throw ValidationException::withMessages(['increment' => 'This proposal was already decided.']);
        }

        return $current;
    }

    /**
     * The month must be on or after joining and not frozen by payroll (approved / paid run or a settled month). Read
     * after the employee lock.
     *
     * @throws ValidationException
     */
    private function checkMonth(Employee $employee, string $month): void
    {
        if ($month < $employee->joining_date->format('Y-m')) {
            throw ValidationException::withMessages(['effective_month' => 'The increment cannot start before '.$employee->full_name.' joined.']);
        }

        if (PayrollLock::isLockedFor((int) $employee->id, $month)) {
            throw ValidationException::withMessages(['effective_month' => PayrollLock::messageForEmployee((int) $employee->id, $month)]);
        }
    }

    /**
     * The salary in force on $date (else the first one after it), with its components.
     *
     * @throws ValidationException when the person has no salary at all
     */
    private function profileOn(Employee $employee, string $date): SalaryProfile
    {
        $profiles = SalaryProfile::query()->where('employee_id', $employee->id)->with('components')
            ->orderBy('effective_from')->orderBy('id')->get()->all();
        $profile = SalaryProfileController::currentOf($profiles, $date);

        if ($profile === null) {
            throw ValidationException::withMessages(['increment' => $employee->full_name.' has no salary yet. Add one in Payroll > Salary Profiles first.']);
        }

        return $profile;
    }
}
