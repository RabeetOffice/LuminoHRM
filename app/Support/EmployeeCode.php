<?php

namespace App\Support;

use App\Models\Employee;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Hands out employee codes: LUM-001, LUM-002, ... (zero-padded to 3 digits, growing past LUM-999), after the highest
 * LUM- code in use.
 *
 * How a caller uses it (the code is only reserved by saving the row, so read and save in ONE transaction):
 *
 *   $employee = DB::transaction(function () use ($data) {
 *       $code = EmployeeCode::next();                      // reads the existing codes FOR UPDATE
 *       return Employee::create([...$data, 'employee_code' => $code]);
 *   }, attempts: 3);                                       // retried by Laravel on a deadlock
 *
 * On MariaDB the lock makes a second request that calls next() wait until the first has committed, then see
 * its code and take the next one. The lock is the fast path; the unique index on employees.employee_code is the
 * backstop. If a request still loses the race (an empty table, where there is no row to lock, can deadlock or
 * insert twice), the database refuses the INSERT with a unique violation. Catch it, ask isCodeConflict(), and
 * run the whole transaction again once or twice:
 *
 *   try { ... } catch (UniqueConstraintViolationException $e) {
 *       if (! EmployeeCode::isCodeConflict($e)) { throw $e; }   // a duplicate email or CNIC is the user's to fix
 *       // run the transaction again: next() now sees the winner's code
 *   }
 *
 * SQLite (the test database) ignores row locks, so tests can only prove the backstop, not the waiting.
 */
class EmployeeCode
{
    /** The company's employee IDs: LUM-045, LUM-100 (the number is also the person's user ID on the machine). */
    public const PREFIX = 'LUM-';

    /** Digits a new code is zero-padded to (LUM-001); larger numbers simply grow (LUM-1000). */
    public const DIGITS = 3;

    /**
     * What a typed code must look like: LUM- and at least three digits. Codes handed out before the company format
     * (LD- and four digits) stay valid, so those employees can still be saved; new codes are never given that form.
     */
    public const PATTERN = '/^(?:LUM-\d{3,}|LD-\d{4,})$/';

    /** The next free code. Call it inside the transaction that will save the employee (see the class comment). */
    public static function next(): string
    {
        return DB::transaction(function () {
            $highest = 0;

            foreach (self::lockedCodes()->pluck('employee_code') as $code) {
                $number = self::number((string) $code);

                if ($number !== null) {
                    $highest = max($highest, $number);
                }
            }

            return self::format($highest + 1);
        });
    }

    /** LUM-045 for 45. */
    public static function format(int $number): string
    {
        return self::PREFIX.str_pad((string) $number, self::DIGITS, '0', STR_PAD_LEFT);
    }

    /** 45 for LUM-045; null for any other form (the old LD- codes never feed the LUM- sequence). */
    public static function number(string $code): ?int
    {
        return preg_match('/^LUM-(\d+)$/', strtoupper($code), $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * Every existing code, read with FOR UPDATE so concurrent callers queue up behind the first.
     *
     * @return Builder<Employee>
     */
    public static function lockedCodes(): Builder
    {
        return Employee::query()->select('employee_code')->where('employee_code', 'like', self::PREFIX.'%')->lockForUpdate();
    }

    /**
     * True when the unique violation is on the employee code (not the email, CNIC or machine ID). Reads the driver's own
     * message ("UNIQUE constraint failed: employees.employee_code" on SQLite, "... for key 'employees_employee_code_unique'"
     * on MariaDB), not the exception text, which also quotes the whole INSERT.
     */
    public static function isCodeConflict(UniqueConstraintViolationException $e): bool
    {
        $driverMessage = (string) ($e->errorInfo[2] ?? '');

        return str_contains($driverMessage, 'employees.employee_code') || str_contains($driverMessage, 'employees_employee_code_unique');
    }
}
