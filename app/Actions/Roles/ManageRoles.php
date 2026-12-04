<?php

namespace App\Actions\Roles;

use App\Exceptions\AccountRuleViolation;
use App\Models\User;
use App\Support\Audit\Audit;
use App\Support\Roles;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles & permissions edits (Admin only; the controller checks who asks). Each change is one transaction with its audit
 * entry, and spatie's permission cache is cleared afterwards so the next request sees the new rights.
 *
 * - Admin's permissions are never edited: it always holds every permission.
 * - The built-in roles cannot be renamed or deleted; a custom role cannot be deleted while any account holds it.
 * - Roles::ADMIN_ONLY permissions are never given to another role.
 */
class ManageRoles
{
    public const ADMIN_LOCKED = 'Admin always has every permission. Its access cannot be changed.';

    public const BUILT_IN_LOCKED = 'The built-in roles cannot be renamed or deleted.';

    public const IN_USE = 'This role is still given to some users. Give them another role first.';

    /** $copyFrom: a role whose permissions the new role starts with (Admin-only permissions are left out), or null. */
    public function create(string $name, ?Role $copyFrom, User $by): Role
    {
        $role = DB::transaction(function () use ($name, $copyFrom, $by): Role {
            $role = new Role(['name' => $name, 'guard_name' => 'web']);
            $role->save();
            $permissions = $copyFrom === null ? [] : $this->grantable($copyFrom->permissions()->pluck('name')->all());
            $role->syncPermissions($permissions);

            Audit::record('users', "Role created: {$name}", $role, [
                'attributes' => [
                    'role' => $name,
                    'copied_from' => $copyFrom === null ? null : Roles::label((string) $copyFrom->name),
                    'permissions' => $permissions,
                ],
            ], $by);

            return $role;
        });

        $this->forgetCache();

        return $role;
    }

    /** @throws AccountRuleViolation */
    public function rename(Role $role, string $name, User $by): void
    {
        DB::transaction(function () use ($role, $name, $by): void {
            $locked = Role::query()->whereKey($role->getKey())->lockForUpdate()->firstOrFail();
            $old = (string) $locked->name;

            if (Roles::isBuiltIn($old)) {
                throw new AccountRuleViolation(self::BUILT_IN_LOCKED);
            }

            if ($old === $name) {
                return;
            }

            $locked->name = $name;
            $locked->save();

            Audit::record('users', "Role renamed from {$old} to {$name}", $locked, [
                'old' => ['role' => $old],
                'attributes' => ['role' => $name],
            ], $by);
        });

        $this->forgetCache();
    }

    /** @throws AccountRuleViolation */
    public function delete(Role $role, User $by): void
    {
        DB::transaction(function () use ($role, $by): void {
            $locked = Role::query()->whereKey($role->getKey())->lockForUpdate()->firstOrFail();
            $name = (string) $locked->name;

            if (Roles::isBuiltIn($name)) {
                throw new AccountRuleViolation(self::BUILT_IN_LOCKED);
            }

            if ($locked->users()->exists()) {
                throw new AccountRuleViolation(self::IN_USE);
            }

            $permissions = $locked->permissions()->pluck('name')->sort()->values()->all();

            Audit::record('users', "Role deleted: {$name}", $locked, [
                'old' => ['role' => $name, 'permissions' => $permissions],
            ], $by);

            $locked->delete();
        });

        $this->forgetCache();
    }

    /**
     * Sets exactly these permissions on the role. Returns false when nothing changed (no audit entry then).
     *
     * @param  list<string>  $permissions  names that exist (the request checked them)
     *
     * @throws AccountRuleViolation
     */
    public function setPermissions(Role $role, array $permissions, User $by): bool
    {
        $changed = DB::transaction(function () use ($role, $permissions, $by): bool {
            $locked = Role::query()->whereKey($role->getKey())->lockForUpdate()->firstOrFail();
            $name = (string) $locked->name;

            if ($name === Roles::ADMIN) {
                throw new AccountRuleViolation(self::ADMIN_LOCKED);
            }

            if (array_intersect($permissions, Roles::ADMIN_ONLY) !== []) {
                throw new AccountRuleViolation('Only the Admin role may manage users and roles.');
            }

            $before = $locked->permissions()->pluck('name')->all();
            $after = array_values(array_unique($permissions));
            $added = array_values(array_diff($after, $before));
            $removed = array_values(array_diff($before, $after));
            sort($added);
            sort($removed);

            if ($added === [] && $removed === []) {
                return false;
            }

            $locked->syncPermissions($after);

            Audit::record('users', 'Role permissions changed', $locked, [
                'attributes' => ['role' => Roles::label($name), 'added' => $added, 'removed' => $removed],
            ], $by);

            return true;
        });

        $this->forgetCache();

        return $changed;
    }

    /**
     * @param  array<int, mixed>  $names
     * @return list<string> the names another role may hold (no Admin-only permission)
     */
    private function grantable(array $names): array
    {
        $names = array_map(fn ($name) => (string) $name, $names);
        $known = Permission::query()->where('guard_name', 'web')->whereIn('name', $names)->pluck('name')->all();

        return array_values(array_diff($known, Roles::ADMIN_ONLY));
    }

    private function forgetCache(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
