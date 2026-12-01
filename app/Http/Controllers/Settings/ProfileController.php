<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(): Response
    {
        return Inertia::render('settings/profile');
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $user->fill($request->safe()->only(['name']));

        if ($request->changesEmail()) {
            // As in Users & Roles: an email set by an Admin counts as verified, so they are never locked out.
            $user->email = $request->validated('email');
            $user->email_verified_at = now();
        }

        try {
            // The model logs the change itself.
            $user->save();
        } catch (UniqueConstraintViolationException) {
            return back()->withErrors(['email' => 'A user with this email already exists.']);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }
}
