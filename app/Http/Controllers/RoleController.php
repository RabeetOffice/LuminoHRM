<?php

namespace App\Http\Controllers;

use App\Actions\Roles\ManageRoles;
use App\Exceptions\AccountRuleViolation;
use App\Support\Roles;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Users & Roles > Roles & permissions. The routes sit behind can:users.manage (which only the Admin role may hold, see
 * Roles::ADMIN_ONLY); every write also insists on the Admin role itself, so nobody else can give themselves more power.
 */
class RoleController extends Controller
{
    public function index(Request $request): Response
    {
        $builtIn = Roles::builtIn();

        $roles = Role::query()->where('guard_name', 'web')->withCount('users')->with('permissions:id,name')->get()
            ->sortBy(fn (Role $role) => [
                in_array($role->name, $builtIn, true) ? array_search($role->name, $builtIn, true) : count($builtIn),
                mb_strtolower((string) $role->name),
            ])
            ->map(fn (Role $role) => [
                'id' => $role->id,
                'name' => $role->name,
                'label' => Roles::label((string) $role->name),
                'built_in' => Roles::isBuiltIn((string) $role->name),
                'is_admin' => $role->name === Roles::ADMIN,
                'users_count' => (int) $role->getAttribute('users_count'),
                'permissions' => $role->permissions->pluck('name')->sort()->values()->all(),
            ])
            ->values()->all();

        return Inertia::render('users/roles', [
            'roles' => $roles,
            'groups' => $this->groups(),
            'adminOnly' => Roles::ADMIN_ONLY,
            'canEdit' => $request->user()->hasRole(Roles::ADMIN),
        ]);
    }

    public function store(Request $request, ManageRoles $manage): RedirectResponse
    {
        $this->ensureAdmin($request);
        $data = $request->validate([
            'name' => $this->nameRules(null),
            'copy_from' => ['nullable', 'integer', Rule::exists('roles', 'id')->where('guard_name', 'web')],
        ]);

        $copyFrom = isset($data['copy_from']) ? Role::query()->whereKey($data['copy_from'])->first() : null;

        try {
            $role = $manage->create($data['name'], $copyFrom, $request->user());
        } catch (UniqueConstraintViolationException) {
            return back()->withErrors(['name' => 'A role with this name already exists.']);
        }

        return back()->with('success', "Role \"{$role->name}\" created.");
    }

    public function update(Request $request, Role $role, ManageRoles $manage): RedirectResponse
    {
        $this->ensureAdmin($request);
        $data = $request->validate(['name' => $this->nameRules($role)]);

        try {
            $manage->rename($role, $data['name'], $request->user());
        } catch (AccountRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        } catch (UniqueConstraintViolationException) {
            return back()->withErrors(['name' => 'A role with this name already exists.']);
        }

        return back()->with('success', 'Role renamed.');
    }

    public function permissions(Request $request, Role $role, ManageRoles $manage): RedirectResponse
    {
        $this->ensureAdmin($request);
        $known = Permission::query()->where('guard_name', 'web')->pluck('name')->all();
        $data = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => ['bail', 'required', 'string', 'distinct', Rule::in($known)],
        ]);

        try {
            $changed = $manage->setPermissions($role, array_values($data['permissions']), $request->user());
        } catch (AccountRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        return $changed
            ? back()->with('success', 'Permissions saved for '.Roles::label((string) $role->name).'.')
            : back()->with('info', 'No change.');
    }

    public function destroy(Request $request, Role $role, ManageRoles $manage): RedirectResponse
    {
        $this->ensureAdmin($request);

        try {
            $manage->delete($role, $request->user());
        } catch (AccountRuleViolation $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Role deleted.');
    }

    private function ensureAdmin(Request $request): void
    {
        abort_unless($request->user()?->hasRole(Roles::ADMIN), 403, 'Only an Admin can change roles and permissions.');
    }

    /** @return list<mixed> */
    private function nameRules(?Role $editing): array
    {
        return [
            'bail', 'required', 'string', 'max:'.Roles::NAME_MAX, 'regex:'.Roles::NAME_PATTERN,
            function (string $attribute, mixed $value, Closure $fail) use ($editing): void {
                $lower = mb_strtolower(trim((string) $value));
                $reserved = array_map('mb_strtolower', [...Roles::builtIn(), ...array_values(Roles::BUILT_IN_LABELS)]);

                if (in_array($lower, $reserved, true)) {
                    $fail('This name belongs to a built-in role.');

                    return;
                }

                $taken = Role::query()->where('guard_name', 'web')
                    ->when($editing !== null, fn ($q) => $q->whereKeyNot($editing->getKey()))
                    ->pluck('name')
                    ->contains(fn ($name) => mb_strtolower((string) $name) === $lower);

                if ($taken) {
                    $fail('A role with this name already exists.');
                }
            },
        ];
    }

    /**
     * The matrix rows: every permission that exists, grouped by module in the catalogue's order (unknown ones last).
     *
     * @return list<array{group: string, permissions: list<array{name: string, label: string, description: string}>}>
     */
    private function groups(): array
    {
        $names = Permission::query()->where('guard_name', 'web')->pluck('name')->map(fn ($n) => (string) $n)->all();
        $order = [];

        foreach (Roles::CATALOGUE as $permissions) {
            foreach (array_keys($permissions) as $name) {
                $order[] = $name;
            }
        }

        usort($names, function (string $a, string $b) use ($order): int {
            $ia = array_search($a, $order, true);
            $ib = array_search($b, $order, true);

            return [$ia === false ? PHP_INT_MAX : $ia, $a] <=> [$ib === false ? PHP_INT_MAX : $ib, $b];
        });

        $groups = [];

        foreach ($names as $name) {
            $info = Roles::describe($name);
            $groups[$info['group']][] = ['name' => $name, 'label' => $info['label'], 'description' => $info['description']];
        }

        return array_map(
            fn (string $group, array $permissions) => ['group' => $group, 'permissions' => $permissions],
            array_keys($groups),
            array_values($groups),
        );
    }
}
