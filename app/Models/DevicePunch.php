<?php

namespace App\Models;

use App\Casts\NaiveDateTime;
use App\Support\Attendance\AttendanceClock;
use Carbon\CarbonImmutable;
use Database\Factories\DevicePunchFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use LogicException;

/**
 * One punch as the machine sent it. Stored once (unique device_id + device_user_id + punch_time) and never edited.
 *
 * punch_time is the machine's local wall-clock time, stored and read back exactly as received (App\Casts\NaiveDateTime:
 * no zone conversion by Eloquent; the DATETIME column is not converted by the database session either).
 * punch_date is the attendance day of punch_time (AttendanceClock::attendanceDateFor: its date, or the day before when it is
 * before the day cutoff): it is set here when the punch is first saved, from the stored punch_time string, and cannot be
 * written on its own. Later saves keep it, so changing the cutoff setting affects new punches only.
 * It is kept as the plain "Y-m-d" string.
 *
 * employee_id is the employee whose device_user_id matched when the punch was stored (null for an unknown user).
 *
 * source "portal": a clock in / out made on the portal by the person themselves (PortalPunchController), for people
 * who cannot use the machine. It has no device (device_id null: see the 2026_12_04_100100 migration for why there is no
 * virtual device row), its device_user_id is PORTAL_USER_PREFIX + the employee id (never a machine PIN, so relinking a
 * machine user ID never moves it), punch_time is the company wall clock when it was made and ip_address the address it
 * came from. Machine punches have ip_address null.
 * Not audited: punches have device_logs and this table.
 *
 * @property int $id
 * @property int|null $device_id null for a portal punch
 * @property string $device_user_id
 * @property int|null $employee_id
 * @property CarbonImmutable $punch_time
 * @property string $punch_date "Y-m-d"
 * @property string|null $verify_type
 * @property string|null $status_code
 * @property string $source device | import | manual | portal
 * @property string|null $ip_address the portal punch's request address; null for every other source
 * @property Carbon|null $created_at
 */
class DevicePunch extends Model
{
    /** @use HasFactory<DevicePunchFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /** device_user_id of a portal punch: this + the employee id ("WEB-12"). Never a machine PIN. */
    public const PORTAL_USER_PREFIX = 'WEB-';

    protected $fillable = ['device_id', 'device_user_id', 'employee_id', 'punch_time', 'verify_type', 'status_code', 'source', 'ip_address'];

    protected $attributes = ['source' => 'device'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'punch_time' => NaiveDateTime::class,
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (DevicePunch $punch): void {
            $raw = $punch->getAttributes()['punch_time'] ?? null;

            if (! is_string($raw) || $raw === '') {
                throw new InvalidArgumentException('A punch needs a punch_time.');
            }

            if (! in_array($punch->source, (array) config('hrm.attendance.punch_sources'), true)) {
                throw new InvalidArgumentException("Unknown punch source [{$punch->source}].");
            }

            // Derived, never set on its own: the attendance day of exactly the stored string (its date, or the day
            // before when it is before the day cutoff). Only when the punch is new (or its time changes, which the
            // updating guard refuses anyway): a later save, such as relinking employee_id, keeps the day it was
            // stored with even after the cutoff setting changed.
            if (! $punch->exists || $punch->isDirty('punch_time')) {
                $punch->attributes['punch_date'] = app(AttendanceClock::class)->attendanceDateFor($raw);
            } elseif ($punch->isDirty('punch_date')) {
                $punch->attributes['punch_date'] = $punch->getOriginal('punch_date');
            }
        });

        static::updating(function (DevicePunch $punch): void {
            if ($punch->isDirty(['device_id', 'device_user_id', 'punch_time'])) {
                throw new LogicException('A stored punch is never changed.');
            }
        });
    }

    /** @return BelongsTo<Device, $this> */
    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
