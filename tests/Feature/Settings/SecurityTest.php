<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Support\ActiveSessions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Fortify\Features;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_page_is_displayed()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);
        Features::passkeys([
            'confirmPassword' => true,
        ]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/security')
                ->where('canManagePasskeys', true)
                ->where('passkeys', [])
                ->where('canManageTwoFactor', true)
                ->where('twoFactorEnabled', false),
            );
    }

    public function test_security_page_requires_password_confirmation_when_enabled()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        $user = User::factory()->create();

        Features::twoFactorAuthentication([
            'confirm' => true,
            'confirmPassword' => true,
        ]);

        $response = $this->actingAs($user)
            ->get(route('security.edit'));

        $response->assertRedirect(route('password.confirm'));
    }

    public function test_security_page_renders_without_two_factor_when_feature_is_disabled()
    {
        $this->skipUnlessFortifyHas(Features::twoFactorAuthentication());

        config(['fortify.features' => []]);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/security')
                ->where('canManagePasskeys', false)
                ->where('passkeys', [])
                ->where('canManageTwoFactor', false)
                ->missing('twoFactorEnabled')
                ->missing('requiresConfirmation'),
            );
    }

    public function test_password_can_be_updated()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('new-password', $user->refresh()->password));
        $this->assertGuest();
    }

    public function test_correct_password_must_be_provided_to_update_password()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'wrong-password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ]);

        $response
            ->assertSessionHasErrors('current_password')
            ->assertRedirect(route('security.edit'));
    }

    public function test_changing_the_password_signs_out_everywhere_including_this_browser()
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create(['remember_token' => 'old-token']);
        $other = User::factory()->create();
        $this->insertSession('other-device', $user->id);
        $this->insertSession('someone-else', $other->id);

        $this->actingAs($user)
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('sessions', ['id' => 'other-device']);
        $this->assertDatabaseHas('sessions', ['id' => 'someone-else']);
        $this->assertNotSame('old-token', $user->refresh()->remember_token);
        $this->assertGuest();
    }

    public function test_a_failed_password_change_leaves_other_sessions_alone()
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create();
        $this->insertSession('other-device', $user->id);

        $this->actingAs($user)
            ->put(route('user-password.update'), [
                'current_password' => 'wrong',
                'password' => 'new-password',
                'password_confirmation' => 'new-password',
            ])
            ->assertSessionHasErrors('current_password');

        $this->assertDatabaseHas('sessions', ['id' => 'other-device']);
    }

    public function test_the_security_page_lists_where_the_user_is_signed_in()
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create();
        $this->insertSession('phone', $user->id, 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Version/17.0 Mobile/15E148 Safari/604.1');
        $this->insertSession('not-mine', User::factory()->create()->id);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManageSessions', true)
                ->has('sessions', 1)
                ->where('sessions.0.browser', 'Safari')
                ->where('sessions.0.platform', 'iPhone')
                ->where('sessions.0.is_current', false)
                ->missing('sessions.0.id'));
    }

    public function test_one_other_device_can_be_signed_out()
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create(['remember_token' => 'old-token']);
        $this->insertSession('phone', $user->id);
        $this->insertSession('laptop', $user->id);

        $key = ActiveSessions::key('phone');

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('sessions.destroy', $key))
            ->assertRedirect();

        $this->assertDatabaseMissing('sessions', ['id' => 'phone']);
        $this->assertDatabaseHas('sessions', ['id' => 'laptop']);
        $this->assertNotSame('old-token', $user->refresh()->remember_token);
        $this->assertAuthenticatedAs($user);
    }

    public function test_another_users_device_cannot_be_signed_out()
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->insertSession('theirs', $other->id);
        $key = ActiveSessions::key('theirs');

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('sessions.destroy', $key))
            ->assertNotFound();

        $this->assertDatabaseHas('sessions', ['id' => 'theirs']);
    }

    public function test_all_other_devices_can_be_signed_out()
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->insertSession('phone', $user->id);
        $this->insertSession('laptop', $user->id);
        $this->insertSession('someone-else', $other->id);

        $this->actingAs($user)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('sessions.destroy-others'))
            ->assertRedirect();

        $this->assertDatabaseMissing('sessions', ['id' => 'phone']);
        $this->assertDatabaseMissing('sessions', ['id' => 'laptop']);
        $this->assertDatabaseHas('sessions', ['id' => 'someone-else']);
        $this->assertAuthenticatedAs($user);
    }

    private function insertSession(string $id, int $userId, string $agent = ''): void
    {
        DB::table('sessions')->insert([
            'id' => $id, 'user_id' => $userId, 'payload' => 'x', 'last_activity' => time(), 'user_agent' => $agent,
        ]);
    }
}
