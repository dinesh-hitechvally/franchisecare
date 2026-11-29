<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Media;
use App\Models\User;
use App\Services\TwoFactor\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(Request $request)
    {
        $data = $request->validate([
            'company_name' => 'required|string|max:255',
            'name' => 'required|string|max:255',
            'email' => ['required', 'email', Rule::unique('users')->whereNull('deleted_at')],
            'password' => 'required|string|min:8|confirmed',
        ]);

        $user = DB::transaction(function () use ($data) {
            $company = Company::create(['name' => $data['company_name'], 'from_name' => $data['company_name']]);

            return User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'company_id' => $company->id,
                'role' => Role::Owner, // whoever creates a company owns it
            ]);
        });

        return $this->session($user);
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email', 'password' => 'required', 'device' => 'nullable|string|max:100']);
        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            if ($user) {
                $this->audit($user, 'login_failed', 'Failed sign-in', $request);
            }
            throw ValidationException::withMessages(['email' => 'Invalid credentials.']);
        }

        // a second step is set up: the password alone does not sign anyone in, it starts a challenge that a code turns into a session,
        // unless this browser entered a code recently enough (the person chooses how often under Two-step verification)
        if (TwoFactor::enabled($user) && TwoFactor::trusted($user, $request->input('device'))) {
            $this->audit($user, 'login', 'Signed in on a trusted browser', $request);

            return $this->session($user);
        }
        if (TwoFactor::enabled($user)) {
            $this->audit($user, 'login_password', 'Password accepted, waiting for the second step', $request);
            $sent = TwoFactor::autoSend($user);

            return [
                'two_factor' => true,
                'challenge' => TwoFactor::challenge($user),
                'trust_days' => $user->two_factor_frequency->days(), // 0: a code is asked for every time
                'preferred' => $user->two_factor_preferred?->value,
                'sent' => $sent, // the ways a code was already sent to
                'methods' => TwoFactor::ordered($user)->map(fn ($m) => ['type' => $m->type->value, 'label' => $m->type->label(), 'hint' => TwoFactor::hint($user, $m)])->values(),
            ];
        }

        $this->audit($user, 'login', 'Signed in', $request);

        return $this->session($user);
    }

    public function me(Request $request)
    {
        return $this->payload($request->user());
    }

    public function logout(Request $request)
    {
        $this->audit($request->user(), 'logout', 'Signed out', $request);
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    public function session(User $user)
    {
        // a sign-in lasts a limited time (SANCTUM_LOGIN_DAYS), then the person signs in again; API keys are made elsewhere and do not expire
        $token = $user->createToken('spa', ['*'], now()->addDays((int) config('sanctum.login_days', 30)))->plainTextToken;

        return ['token' => $token] + $this->payload($user);
    }

    protected function audit(User $user, string $action, string $text, Request $request): void
    {
        ActivityLog::create(['company_id' => $user->company_id, 'user_id' => $user->id, 'user_name' => $user->name, 'action' => $action, 'description' => $text, 'ip' => $request->ip()]);
    }

    public function payload(User $user): array
    {
        return ['user' => $user->only('id', 'name', 'email', 'phone', 'job_title', 'role') + ['two_factor' => TwoFactor::enabled($user)], 'company' => $user->company->only('id', 'name') + ['logo_url' => Media::logoUrl($user->company)]];
    }
}
