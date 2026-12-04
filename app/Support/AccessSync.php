<?php

namespace App\Support;

use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Idempotent creation of roles, permissions and (optionally) the first Admin. Never overwrites an Admin's edits to a
 * role's permissions (see syncRolesAndPermissions).
 * Called by RolePermissionSeeder and by the data migration, so production gets
 * its access data from `migrate --force` without a manual seed step.
 */
class AccessSync
{
    public const ADMIN_CREATED = 'created';

    public const ADMIN_EXISTS = 'exists';

    public const ADMIN_NO_ENV = 'skipped_no_env';

    public const ADMIN_INVALID_EMAIL = 'skipped_invalid_email';

    public const ADMIN_EMAIL_IN_USE = 'skipped_email_in_use';

    /**
     * @return string one of the ADMIN_* constants (never contains the email or password)
     */
    public function run(): string
    {
        $this->syncRolesAndPermissions();

        return $this->createFirstAdmin();
    }

    /**
     * Runs on every deploy (hrm:sync-access), from System > Updates and from data migrations, so it must never undo what
     * an Admin set on Users & Roles > Roles & permissions:
     *
     * - every permission in config hrm.permissions exists;
     * - Admin always holds every permission (it can never lose access);
     * - a built-in role created now (a fresh install) gets its defaults from config;
     * - a permission created now (a new feature) is given to the roles config lists for it;
     * - nothing else changes: an existing role keeps exactly the permissions an Admin gave it.
     *
     * To give an EXISTING permission to a role on live, write a data migration that does it explicitly.
     */
    public function syncRolesAndPermissions(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $map = config('hrm.permissions');
        $existing = Permission::query()->where('guard_name', 'web')->pluck('name')->all();
        $created = [];

        foreach (array_keys($map) as $name) {
            if (! in_array($name, $existing, true)) {
                $created[] = (string) $name;
            }

            Permission::findOrCreate((string) $name, 'web');
        }

        foreach (config('hrm.roles') as $roleName) {
            $isNew = ! Role::query()->where('name', $roleName)->where('guard_name', 'web')->exists();
            $role = Role::findOrCreate($roleName, 'web');
            $defaults = array_keys(array_filter($map, fn (array $roles) => in_array($roleName, $roles, true)));

            if ($roleName === Roles::ADMIN) {
                $role->givePermissionTo(Permission::query()->where('guard_name', 'web')->get());
            } elseif ($isNew) {
                $role->syncPermissions($defaults);
            } elseif ($toAdd = array_values(array_intersect($defaults, $created))) {
                $role->givePermissionTo($toAdd);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Creates the first Admin from HRM_ADMIN_EMAIL / HRM_ADMIN_PASSWORD, only when
     * no admin exists and both values are set. Never logs or prints the password.
     */
    public function createFirstAdmin(): string
    {
        if (User::role('admin')->exists()) {
            return self::ADMIN_EXISTS;
        }

        $email = trim((string) config('hrm.admin.email'));
        $password = (string) config('hrm.admin.password');

        if ($email === '' || $password === '') {
            return self::ADMIN_NO_ENV;
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return self::ADMIN_INVALID_EMAIL;
        }

        // Never take over an existing account that is not an admin.
        if (User::whereRaw('lower(email) = ?', [strtolower($email)])->exists()) {
            return self::ADMIN_EMAIL_IN_USE;
        }

        // One transaction with its audit entry (no causer: this runs from a console command or a migration).
        DB::transaction(function () use ($email, $password): void {
            $user = new User(['name' => 'Administrator', 'email' => $email, 'password' => $password]);
            $user->email_verified_at = now();
            $user->is_active = true;
            // The password lives in an env seed: it is temporary, and the first sign-in asks for the Admin's own.
            if (Schema::hasColumn('users', 'must_change_password')) {
                $user->must_change_password = true;
            }
            $user->save();
            $user->assignRole('admin');

            Audit::record('users', 'First admin created by system', $user, [
                'attributes' => ['name' => $user->name, 'email' => $user->email, 'role' => 'admin'],
            ]);
        });

        return self::ADMIN_CREATED;
    }
}
