<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\User;
use App\Services\TwoFactor\TwoFactor;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/** "Forgot your password": a link by email, then a new password. The answer never says whether an address has an account. */
class PasswordResetController extends Controller
{
    public function forgot(Request $request)
    {
        $data = $request->validate(['email' => 'required|email']);

        Password::sendResetLink(['email' => $data['email']]); // nothing is said about whether it worked: that would reveal who has an account

        return ['message' => 'If that email has an account, a link to choose a new password is on its way.'];
    }

    public function reset(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string',
            'email' => 'required|email',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $status = Password::reset($data, function (User $user, string $password) use ($request) {
            $user->forceFill(['password' => $password])->save(); // hashed by the model
            $user->tokens()->delete(); // everywhere this person was signed in is signed out
            TwoFactor::forgetDevices($user);
            ActivityLog::create(['company_id' => $user->company_id, 'user_id' => $user->id, 'user_name' => $user->name, 'action' => 'password_reset', 'description' => 'Chose a new password with an emailed link', 'ip' => $request->ip()]);
            event(new PasswordReset($user));
        });

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => 'This link is not valid any more. Ask for a new one.']);
        }

        return ['message' => 'Your password has been changed. Sign in with the new one.'];
    }
}
