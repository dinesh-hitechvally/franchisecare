<?php

namespace App\Http\Controllers;

use App\Enums\TwoFactorType;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\TwoFactor\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The second step of signing in, after the password was right (public: the challenge token from login is the proof of that). */
class TwoFactorChallengeController extends Controller
{
    /** Sends a code by email or SMS. */
    public function send(Request $request)
    {
        $data = $request->validate(['challenge' => 'required|string', 'method' => 'required|in:EMAIL,SMS']);
        $user = TwoFactor::resolve($data['challenge']);
        $method = TwoFactor::methods($user)->firstWhere('type', TwoFactorType::from($data['method']));
        if (! $method) {
            throw ValidationException::withMessages(['method' => 'That way is not set up for this account.']);
        }
        TwoFactor::sendCode($user, $method);

        return ['sent' => true, 'hint' => TwoFactor::hint($user, $method)];
    }

    /** One right code (from an app, a message, or a recovery code) turns the challenge into a session. */
    public function verify(Request $request, AuthController $auth)
    {
        $data = $request->validate(['challenge' => 'required|string', 'method' => 'required|in:TOTP,EMAIL,SMS,RECOVERY', 'code' => 'required|string|max:40', 'remember' => 'nullable|boolean']);
        $user = TwoFactor::resolve($data['challenge']);

        if ($data['method'] === 'RECOVERY') {
            $ok = TwoFactor::useRecoveryCode($user, $data['code']);
        } else {
            $method = TwoFactor::methods($user)->firstWhere('type', TwoFactorType::from($data['method']));
            $ok = $method && TwoFactor::check($user, $method, $data['code']);
        }

        if (! $ok) {
            TwoFactor::failed($data['challenge']);
            $this->audit($user, 'two_factor_failed', 'Wrong second-step code', $request);
            throw ValidationException::withMessages(['code' => 'That code is not right, or it has expired.']);
        }

        TwoFactor::finish($data['challenge']);
        $this->audit($user, 'login', $data['method'] === 'RECOVERY' ? 'Signed in with a recovery code' : 'Signed in (second step passed)', $request);

        $session = $auth->session($user);
        if ($request->boolean('remember') && ($token = TwoFactor::trust($user, $request->userAgent()))) {
            $session['device_token'] = $token; // the browser keeps it, and sends it with the next sign-in
        }

        return $session;
    }

    protected function audit(User $user, string $action, string $text, Request $request): void
    {
        ActivityLog::create(['company_id' => $user->company_id, 'user_id' => $user->id, 'user_name' => $user->name, 'action' => $action, 'description' => $text, 'ip' => $request->ip()]);
    }
}
