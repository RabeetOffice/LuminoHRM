<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * One decision about a person's increment cycle (Growth > Increments): a proposal (pending, then approved or rejected)
 * or a skipped cycle. Written only by App\Actions\Growth\IncrementDecisions, which audits every change. Money in integer
 * paisa; months "Y-m". Never deleted: it is the person's increment history.
 *
 * @property int $id
 * @property int $employee_id
 * @property string $status pending | approved | rejected | skipped
 * @property string $cycle_month "Y-m": the due month this is about
 * @property string|null $effective_month "Y-m": proposals only
 * @property int|null $rating 1 to 5
 * @property string|null $rating_label
 * @property int|null $old_basic paisa a month
 * @property int|null $new_basic paisa a month
 * @property string|null $strengths
 * @property string|null $improvements
 * @property array{from: string, to: string, late: int, absent: int, half_day: int, on_leave: int}|null $attendance
 * @property int|null $sales_target
 * @property string|null $sales_currency
 * @property int|null $sales_achieved
 * @property string|null $reason
 * @property int|null $salary_profile_id
 * @property int|null $proposed_by
 * @property int|null $decided_by
 * @property Carbon|null $decided_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class SalaryIncrement extends Model
{
    protected $fillable = [
        'employee_id', 'status', 'cycle_month', 'effective_month', 'rating', 'rating_label', 'old_basic', 'new_basic',
        'strengths', 'improvements', 'attendance', 'sales_target', 'sales_currency', 'sales_achieved', 'reason',
        'salary_profile_id', 'proposed_by', 'decided_by', 'decided_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'old_basic' => 'integer',
            'new_basic' => 'integer',
            'attendance' => 'array',
            'sales_target' => 'integer',
            'sales_achieved' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (SalaryIncrement $increment): void {
            if (! in_array($increment->status, (array) config('hrm.increments.statuses'), true)) {
                throw new InvalidArgumentException("Unknown increment status [{$increment->status}].");
            }
        });
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<User, $this> */
    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    /** The increment in basis points (1000 = 10%), rounded half up; null without both amounts or with no old basic. */
    public function percentBp(): ?int
    {
        if ($this->old_basic === null || $this->new_basic === null || $this->old_basic <= 0) {
            return null;
        }

        $diff = $this->new_basic - $this->old_basic;
        $sign = $diff < 0 ? -1 : 1;

        return $sign * intdiv(abs($diff) * 10000 * 2 + $this->old_basic, $this->old_basic * 2);
    }
}
