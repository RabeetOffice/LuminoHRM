<?php

namespace App\Support;

use Spatie\Permission\Models\Role;

/**
 * The roles an account may hold: the four built-in ones (config hrm.roles, never renamed or deleted) and the custom
 * roles an Admin makes on Users & Roles > Roles & permissions. What each role may do lives in the database (spatie
 * role_has_permissions), edited by an Admin; config hrm.permissions only gives the starting defaults (see AccessSync).
 *
 * Also the plain-English catalogue of permissions the matrix shows: one label and one line per permission, grouped by
 * module. A permission added to config without an entry here still shows (its name as the label, under "Other").
 */
final class Roles
{
    public const ADMIN = 'admin';

    public const BUILT_IN_LABELS = ['admin' => 'Admin', 'hr' => 'HR', 'manager' => 'Manager', 'employee' => 'Employee'];

    /**
     * Permissions only the Admin role ever holds. users.manage creates accounts and gives roles (Admin included), so
     * granting it to another role would let that role make itself Admin.
     */
    public const ADMIN_ONLY = ['users.manage'];

    /** A custom role's name: letters, digits, spaces, "-", "_", "&" and ".", starting with a letter or digit. */
    public const NAME_PATTERN = '/^[\pL\pN][\pL\pN \-_&.]*$/u';

    public const NAME_MAX = 40;

    /**
     * Module => [permission => [label, description]]. The order is the matrix's order.
     *
     * @var array<string, array<string, array{0: string, 1: string}>>
     */
    public const CATALOGUE = [
        'Organization' => [
            'org.manage' => ['Manage the organization', 'Add and edit departments, designations, branches and the org chart.'],
        ],
        'Employees' => [
            'employees.view-all' => ['See all employees', 'Open every employee record and the full employee list.'],
            'employees.view-team' => ['See their team', 'Open the records of the people who report to them.'],
            'employees.manage' => ['Add and edit employees', 'Create employees, change their details, import and bulk edit.'],
            'employees.delete' => ['Delete employees', 'Permanently remove an employee record.'],
        ],
        'Attendance' => [
            'attendance.view-all' => ["See everyone's attendance", 'Daily and monthly attendance for the whole company.'],
            'attendance.view-team' => ["See their team's attendance", 'Daily and monthly attendance for their direct reports.'],
            'attendance.edit' => ['Correct attendance', 'Make manual corrections and decide correction requests.'],
        ],
        'Leave' => [
            'leave.approve-all' => ["Approve anyone's leave", 'Give the final decision on leave requests for everyone.'],
            'leave.approve-team' => ["Approve their team's leave", 'Decide the leave requests of their direct reports first.'],
        ],
        'Payroll' => [
            'payroll.view' => ['See payroll', 'Open payroll runs, payslips and salary profiles.'],
            'payroll.run' => ['Run payroll', 'Prepare payroll runs and change salaries.'],
            'payroll.approve' => ['Approve payroll', 'Approve and finalise a payroll run.'],
        ],
        'Growth' => [
            'increments.manage' => ['Manage increments', 'See the increment list, propose increments, skip a cycle and change increment settings.'],
            'increments.approve' => ['Decide increments', 'Approve or reject proposed salary increments.'],
        ],
        'Assets' => [
            'assets.manage' => ['Manage assets', 'Add, edit and retire company assets.'],
            'assets.assign' => ['Give and take back assets', 'Hand assets to employees and record their return.'],
            'assets.view-team' => ["See their team's assets", 'See which assets their direct reports hold.'],
        ],
        'Exit' => [
            'exit.manage' => ['Manage exits', 'Record and run resignations and exits for anyone.'],
            'exit.clearance' => ['Run exit clearance', 'Clearance, final settlements, experience letters and the Exit settings.'],
            'exit.approve-team' => ["Approve their team's resignations", 'Decide the resignations of their direct reports first.'],
        ],
        'Settings & system' => [
            'settings.manage' => ['Company settings and updates', 'Every Settings group, and System > Updates.'],
            'settings.attendance-leave' => ['Attendance and leave settings', 'The Attendance and Leave groups of Settings.'],
            'users.manage' => ['Users and roles', 'Create accounts, give roles and change what each role may do. Admin only.'],
            'audit.view' => ['Audit log', 'Read the audit log of every change.'],
        ],
    ];

    /** @return list<string> the built-in role names, in config order */
    public static function builtIn(): array
    {
        return array_values(config('hrm.roles'));
    }

    public static function isBuiltIn(string $name): bool
    {
        return in_array($name, self::builtIn(), true);
    }

    /** @return list<string> every role an account may hold: the built-in ones first, then custom roles by name */
    public static function names(): array
    {
        $custom = Role::query()->where('guard_name', 'web')->whereNotIn('name', self::builtIn())
            ->orderBy('name')->pluck('name')->map(fn ($name) => (string) $name)->values()->all();

        return [...self::builtIn(), ...$custom];
    }

    public static function exists(string $name): bool
    {
        return in_array($name, self::names(), true);
    }

    public static function label(string $name): string
    {
        return self::BUILT_IN_LABELS[$name] ?? $name;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (string $name) => ['value' => $name, 'label' => self::label($name)], self::names());
    }

    /** @return array{label: string, description: string, group: string} */
    public static function describe(string $permission): array
    {
        foreach (self::CATALOGUE as $group => $permissions) {
            if (isset($permissions[$permission])) {
                return ['label' => $permissions[$permission][0], 'description' => $permissions[$permission][1], 'group' => $group];
            }
        }

        return ['label' => $permission, 'description' => '', 'group' => 'Other'];
    }
}
