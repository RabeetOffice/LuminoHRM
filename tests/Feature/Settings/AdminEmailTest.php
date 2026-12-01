<?php

use App\Models\User;
use Spatie\Activitylog\Models\Activity;

function changeOwnEmail(User $user, string $email, array $extra = ['current_password' => 'password'])
{
    return test()->actingAs($user)->from('/settings/profile')
        ->patch('/settings/profile', ['name' => $user->name, 'email' => $email, ...$extra]);
}

it('lets an Admin change their own email, verified, normalised and audited', function () {
    $admin = userWithRole('admin');
    $old = $admin->email;

    changeOwnEmail($admin, '  New.Admin@Example.com ')->assertSessionHasNoErrors();

    $admin->refresh();
    $log = Activity::where('log_name', 'users')->latest('id')->first();

    expect($admin->email)->toBe('new.admin@example.com')
        ->and($admin->email_verified_at)->not->toBeNull()
        ->and($admin->hasRole('admin'))->toBeTrue()
        ->and($log->properties['old']['email'])->toBe($old)
        ->and($log->properties['attributes']['email'])->toBe('new.admin@example.com');
});

it('refuses a missing or wrong current password', function (array $extra) {
    $admin = userWithRole('admin');
    $old = $admin->email;

    changeOwnEmail($admin, 'new@example.com', $extra)->assertSessionHasErrors('current_password');

    expect($admin->refresh()->email)->toBe($old);
})->with([[[]], [['current_password' => 'wrong']]]);

it('refuses an invalid, blank or taken email', function (string $email) {
    User::factory()->create(['email' => 'taken@example.com']);
    $admin = userWithRole('admin');
    $old = $admin->email;

    changeOwnEmail($admin, $email)->assertSessionHasErrors('email');

    expect($admin->refresh()->email)->toBe($old);
})->with(['not-an-email', '', 'Taken@Example.com']);

it('asks an Admin for no password when only the name changes', function () {
    $admin = userWithRole('admin');

    $this->actingAs($admin)->patch('/settings/profile', ['name' => 'New Name', 'email' => $admin->email])->assertSessionHasNoErrors();

    expect($admin->refresh()->name)->toBe('New Name');
});

it('ignores an email posted by anyone else, even with the right password', function (string $role) {
    $user = userWithRole($role);
    $old = $user->email;

    changeOwnEmail($user, 'new@example.com')->assertSessionHasNoErrors();

    expect($user->refresh()->email)->toBe($old);
})->with(['hr', 'manager', 'employee']);
