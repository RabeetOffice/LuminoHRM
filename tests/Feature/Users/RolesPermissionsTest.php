<?php

use App\Models\User;
use App\Support\AccessSync;
use App\Support\Roles;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Artisan;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** The permission names a role holds now, sorted. */
function rpHeld(string $role): array
{
    return Role::findByName($role, 'web')->permissions()->pluck('name')->sort()->values()->all();
}

function rpSave(User $by, string $role, array $permissions)
{
    return test()->actingAs($by)->put(route('users.roles.permissions', Role::findByName($role, 'web')->id), ['permissions' => $permissions]);
}

it('shows the matrix with labels, user counts and the admin flag', function () {
    $admin = userWithRole('admin');
    userWithRole('hr');

    $this->actingAs($admin)->get(route('users.roles.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('users/roles')
            ->where('canEdit', true)
            ->where('roles.0.name', 'admin')
            ->where('roles.0.is_admin', true)
            ->where('roles.1.name', 'hr')
            ->where('roles.1.users_count', 1)
            ->where('groups.1.group', 'Employees')
            ->where('groups.1.permissions.2.name', 'employees.manage')
            ->where('groups.1.permissions.2.label', 'Add and edit employees'));
});

it('has a label and description for every permission in config', function () {
    foreach (array_keys(config('hrm.permissions')) as $name) {
        expect(Roles::describe($name)['group'])->not->toBe('Other', $name)
            ->and(Roles::describe($name)['description'])->not->toBe('');
    }
});

it('lets an admin give and take away a permission, and the role holder gains and loses access at once', function () {
    $admin = userWithRole('admin');
    $hr = userWithRole('hr');

    $this->actingAs($hr)->get(route('audit-log.index'))->assertForbidden();

    rpSave($admin, 'hr', [...rpHeld('hr'), 'audit.view'])->assertSessionHas('success');
    expect(rpHeld('hr'))->toContain('audit.view');

    $this->actingAs($hr->fresh())->get(route('audit-log.index'))->assertOk();

    $entry = Activity::query()->where('description', 'Role permissions changed')->latest('id')->first();
    expect($entry->properties['attributes'])->toMatchArray(['role' => 'HR', 'added' => ['audit.view'], 'removed' => []])
        ->and($entry->causer_id)->toBe($admin->id);

    rpSave($admin, 'hr', array_values(array_diff(rpHeld('hr'), ['audit.view', 'payroll.run'])))->assertSessionHas('success');
    $this->actingAs($hr->fresh())->get(route('audit-log.index'))->assertForbidden();

    $entry = Activity::query()->where('description', 'Role permissions changed')->latest('id')->first();
    expect($entry->properties['attributes']['removed'])->toBe(['audit.view', 'payroll.run']);
});

it('refuses HR, even when HR was given users.manage some other way', function () {
    userWithRole('admin');
    $hr = userWithRole('hr');
    $before = rpHeld('hr');

    rpSave($hr, 'hr', [...$before, 'payroll.approve'])->assertForbidden();

    // Even holding the route's permission, only the Admin role may change roles.
    Role::findByName('hr', 'web')->givePermissionTo('users.manage');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    rpSave($hr->fresh(), 'hr', [...$before, 'payroll.approve'])->assertForbidden();
    $this->actingAs($hr->fresh())->post(route('users.roles.store'), ['name' => 'Boss'])->assertForbidden();

    expect(rpHeld('hr'))->not->toContain('payroll.approve');
});

it('never changes the admin column', function () {
    $admin = userWithRole('admin');
    $all = Permission::query()->pluck('name')->sort()->values()->all();

    rpSave($admin, 'admin', ['audit.view'])->assertSessionHas('error');

    expect(rpHeld('admin'))->toBe($all);
});

it('never gives users.manage to another role', function () {
    $admin = userWithRole('admin');

    rpSave($admin, 'manager', [...rpHeld('manager'), 'users.manage'])->assertSessionHas('error');

    expect(rpHeld('manager'))->not->toContain('users.manage');
});

it('creates a custom role from a copy, renames it and deletes it only when nobody holds it', function () {
    $admin = userWithRole('admin');

    $this->actingAs($admin)->post(route('users.roles.store'), [
        'name' => 'Team lead',
        'copy_from' => Role::findByName('manager', 'web')->id,
    ])->assertSessionHas('success');

    $role = Role::findByName('Team lead', 'web');
    expect(rpHeld('Team lead'))->toBe(rpHeld('manager'))
        ->and(Activity::query()->where('description', 'Role created: Team lead')->exists())->toBeTrue();

    // Built-in names and duplicates are refused.
    $this->actingAs($admin)->post(route('users.roles.store'), ['name' => 'HR'])->assertSessionHasErrors('name');
    $this->actingAs($admin)->post(route('users.roles.store'), ['name' => 'team LEAD'])->assertSessionHasErrors('name');

    $this->actingAs($admin)->patch(route('users.roles.update', $role->id), ['name' => 'Supervisor'])->assertSessionHas('success');
    expect($role->fresh()->name)->toBe('Supervisor')
        ->and(Activity::query()->where('description', 'Role renamed from Team lead to Supervisor')->exists())->toBeTrue();

    // The users list offers it and filters by it.
    $member = User::factory()->create();
    $this->actingAs($admin)->put(route('users.update', $member), ['name' => $member->name, 'email' => $member->email, 'role' => 'Supervisor'])
        ->assertSessionHas('success');
    expect($member->fresh()->hasRole('Supervisor'))->toBeTrue();
    $this->actingAs($admin)->get(route('users.index', ['role' => 'Supervisor']))
        ->assertInertia(fn ($page) => $page->where('filters.role', 'Supervisor')->where('users.total', 1)
            ->where('roleOptions', fn ($options) => collect($options)->contains('value', 'Supervisor')));

    $this->actingAs($admin)->delete(route('users.roles.destroy', $role->id))->assertSessionHas('error');
    expect(Role::query()->whereKey($role->id)->exists())->toBeTrue();

    $member->syncRoles(['employee']);
    $this->actingAs($admin)->delete(route('users.roles.destroy', $role->id))->assertSessionHas('success');
    expect(Role::query()->whereKey($role->id)->exists())->toBeFalse()
        ->and(Activity::query()->where('description', 'Role deleted: Supervisor')->exists())->toBeTrue();
});

it('never renames or deletes a built-in role', function () {
    $admin = userWithRole('admin');
    $manager = Role::findByName('manager', 'web');

    $this->actingAs($admin)->patch(route('users.roles.update', $manager->id), ['name' => 'Lead'])->assertSessionHas('error');
    $this->actingAs($admin)->delete(route('users.roles.destroy', $manager->id))->assertSessionHas('error');

    expect($manager->fresh()->name)->toBe('manager');
});

it('keeps an admin edit when the seeder, hrm:sync-access and AccessSync run again', function () {
    $admin = userWithRole('admin');
    rpSave($admin, 'hr', [...array_diff(rpHeld('hr'), ['payroll.run']), 'payroll.approve']);
    rpSave($admin, 'manager', []);
    $hr = rpHeld('hr');

    $this->seed(RolePermissionSeeder::class);
    Artisan::call('hrm:sync-access');
    (new AccessSync)->syncRolesAndPermissions();

    expect(rpHeld('hr'))->toBe($hr)
        ->and(rpHeld('hr'))->toContain('payroll.approve')->not->toContain('payroll.run')
        ->and(rpHeld('manager'))->toBe([]);
});

it('gives a permission added by a future release to admin and to the roles config lists for it, without touching edits', function () {
    $admin = userWithRole('admin');
    rpSave($admin, 'hr', []);

    config(['hrm.permissions' => [...config('hrm.permissions'), 'reports.view' => ['admin', 'hr']]]);
    (new AccessSync)->syncRolesAndPermissions();

    expect(rpHeld('admin'))->toContain('reports.view')
        ->and(rpHeld('hr'))->toBe(['reports.view'])
        ->and(rpHeld('manager'))->not->toContain('reports.view');
});
