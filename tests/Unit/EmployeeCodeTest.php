<?php

use App\Models\Employee;
use App\Support\EmployeeCode;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

/** Inserts an employee row with an explicit code, bypassing the factory's own sequence. */
function employeeWithCode(string $code): Employee
{
    return Employee::factory()->create(['employee_code' => $code]);
}

it('starts at LUM-001 on an empty table', function () {
    expect(EmployeeCode::next())->toBe('LUM-001');
});

it('continues after the highest numeric suffix', function () {
    employeeWithCode('LUM-009');
    expect(EmployeeCode::next())->toBe('LUM-010');

    employeeWithCode('LUM-002');
    expect(EmployeeCode::next())->toBe('LUM-010');
});

it('grows past 999 without padding', function () {
    employeeWithCode('LUM-999');
    expect(EmployeeCode::next())->toBe('LUM-1000');
});

it('ignores codes that are not LUM- followed by digits, including the old LD- codes', function () {
    employeeWithCode('LUM-003');
    employeeWithCode('LD-0500');
    employeeWithCode('XX-0500');
    employeeWithCode('LUM-ABC');
    employeeWithCode('LUM-12X');

    expect(EmployeeCode::next())->toBe('LUM-004');
});

it('formats and reads LUM- numbers', function () {
    expect(EmployeeCode::format(45))->toBe('LUM-045')
        ->and(EmployeeCode::format(1000))->toBe('LUM-1000')
        ->and(EmployeeCode::number('LUM-045'))->toBe(45)
        ->and(EmployeeCode::number('lum-100'))->toBe(100)
        ->and(EmployeeCode::number('LD-0045'))->toBeNull();
});

it('accepts LUM- codes and the old LD- codes, nothing else', function (string $code, bool $valid) {
    expect(preg_match(EmployeeCode::PATTERN, $code) === 1)->toBe($valid);
})->with([
    ['LUM-045', true], ['LUM-1000', true], ['LD-0001', true],
    ['LUM-45', false], ['LD-001', false], ['lum-045', false], ['EMP-001', false], ['LUM-04A', false],
]);

it('opens its own transaction when the caller has none', function () {
    $begun = 0;
    Event::listen(TransactionBeginning::class, function () use (&$begun) {
        $begun++;
    });

    EmployeeCode::next();
    expect($begun)->toBe(1);
});

it('joins the callers transaction instead of opening another', function () {
    // RefreshDatabase already holds one transaction around the test, so compare with the level before.
    $base = DB::transactionLevel();
    $levels = [];

    DB::transaction(function () use (&$levels) {
        $levels[] = DB::transactionLevel();
        EmployeeCode::next();
        $levels[] = DB::transactionLevel();
    });

    expect($levels)->toBe([$base + 1, $base + 1])->and(DB::transactionLevel())->toBe($base);
});

it('reads the existing codes under a row lock', function () {
    expect(EmployeeCode::lockedCodes()->getQuery()->lock)->toBeTrue();
});

it('hands the same code to a second caller that has not saved yet, and the unique index refuses the loser', function () {
    // SQLite has no row locks, so this is the interleaving a lock prevents on MariaDB: both read before either saves.
    $first = EmployeeCode::next();
    $second = EmployeeCode::next();
    expect($second)->toBe($first);

    employeeWithCode($first);

    // The backstop: the second insert hits the unique index, and the helper recognises it as a code conflict.
    try {
        employeeWithCode($second);
        $this->fail('The unique index should have refused the duplicate code.');
    } catch (UniqueConstraintViolationException $e) {
        expect(EmployeeCode::isCodeConflict($e))->toBeTrue();
    }

    // Retrying after the conflict gives a fresh code.
    expect(EmployeeCode::next())->not->toBe($first)->toBe('LUM-002');
});

it('does not treat another unique violation as a code conflict', function () {
    employeeWithCode('LD-0001');

    try {
        Employee::factory()->create(['employee_code' => 'LD-0002', 'email' => Employee::first()->email]);
        $this->fail('The unique email index should have refused the duplicate.');
    } catch (UniqueConstraintViolationException $e) {
        expect(EmployeeCode::isCodeConflict($e))->toBeFalse();
    }
});
