<?php

namespace App\Http\Controllers;

use App\Actions\GenerateUserPassword;
use App\Exceptions\AccountRuleViolation;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Generate password" (Users & Roles, and the employee profile where the login is shown). JSON on purpose: the password
 * is shown once in the browser's dialog and never passes through the session, a flash message or a redirect.
 */
class AccountPasswordController extends Controller
{
    public function store(Request $request, User $user, GenerateUserPassword $generate): JsonResponse
    {
        $by = $request->user();
        abort_unless(GenerateUserPassword::mayGenerate($by, $user), 403, 'You may not set a password for this account.');

        $data = $request->validate([
            'must_change' => ['required', 'boolean'],
            'email' => ['required', 'boolean'],
        ]);

        try {
            $result = $generate->handle($user, $by, (bool) $data['must_change'], (bool) $data['email']);
        } catch (AccountRuleViolation $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'password' => $result['password'],
            'emailed' => $result['emailed'],
            'must_change' => (bool) $data['must_change'],
        ])->header('Cache-Control', 'no-store, private');
    }
}
