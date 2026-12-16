<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Support\ActiveSessions;
use App\Support\Audit\Audit;
use App\Support\EndOtherSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request): Response
    {
        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'canManagePasskeys' => Features::canManagePasskeys(),
            'passkeys' => Features::canManagePasskeys()
                ? $request->user()
                    ->passkeys()
                    ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
                    ->latest()
                    ->get()
                    ->map(fn ($passkey) => [
                        'id' => $passkey->id,
                        'name' => $passkey->name,
                        'authenticator' => $passkey->authenticator,
                        'created_at_diff' => $passkey->created_at->diffForHumans(),
                        'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
                    ])
                    ->values()
                    ->all()
                : [],
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'canManageSessions' => ActiveSessions::enabled(),
            'sessions' => ActiveSessions::list($request->user(), $request->session()->getId()),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        return Inertia::render('settings/security', $props);
    }

    /**
     * Update the user's password, then sign out everywhere, this browser too:
     * the user signs in again with the new password.
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();

        $user->update([
            'password' => $request->password,
        ]);

        // This kit controller fires no event; the new password is never recorded.
        Audit::tryRecord('auth', 'Password changed', $user, causer: $user);

        EndOtherSessions::for($user);

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->with('status', __('Your password was changed and you were signed out everywhere. Sign in with your new password.'));
    }

    /**
     * Sign one other device out.
     */
    public function destroySession(Request $request, string $session): RedirectResponse
    {
        $user = $request->user();

        if (! ActiveSessions::end($user, $session, $request->session()->getId())) {
            abort(404);
        }

        Audit::tryRecord('auth', 'Signed out another device', $user, causer: $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('That device was signed out.')]);

        return back();
    }

    /**
     * Sign out every device except this one.
     */
    public function destroyOtherSessions(Request $request): RedirectResponse
    {
        $user = $request->user();

        $count = ActiveSessions::endOthers($user, $request->session()->getId());

        Audit::tryRecord('auth', 'Signed out all other devices', $user, ['count' => $count], causer: $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('All other devices were signed out.')]);

        return back();
    }
}
