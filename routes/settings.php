<?php

use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    // Throttled like the password form: changing the email asks for the current password.
    Route::patch('settings/profile', [ProfileController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    // No account deletion: accounts are disabled by an Admin, never removed.
    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    // Where you're signed in: sign one device, or all the others, out.
    Route::delete('settings/sessions/others', [SecurityController::class, 'destroyOtherSessions'])
        ->middleware(['throttle:6,1', RequirePassword::class])
        ->name('sessions.destroy-others');
    Route::delete('settings/sessions/{session}', [SecurityController::class, 'destroySession'])
        ->middleware(['throttle:20,1', RequirePassword::class])
        ->where('session', '[a-f0-9]{32}')
        ->name('sessions.destroy');

    Route::inertia('settings/appearance', 'settings/appearance')->name('appearance.edit');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
