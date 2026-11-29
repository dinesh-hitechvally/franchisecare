<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Enums\TwoFactorDelivery;
use App\Enums\TwoFactorFrequency;
use App\Enums\TwoFactorType;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\TwoFactor\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The signed-in person's own second steps: what is set up, adding a way, removing one, recovery codes. Open to every role. */
class TwoFactorController extends Controller
{
    public function show(Request $request)
    {
        return $this->status($request->user());
    }

    /** Starts a way: an authenticator app gets a secret and a QR address; email and SMS get a first code sent. */
    public function start(Request $request, string $type)
    {
        $user = $request->user();
        $type = $this->type($type);

        if ($type === TwoFactorType::Totp) {
            return TwoFactor::startTotp($user);
        }
        if ($type === TwoFactorType::Sms) {
            abort_unless(TwoFactor::available($user)[TwoFactorType::Sms->value], 422, 'Text messages are not set up for this company yet. Ask an admin to connect an SMS service.');
            $data = $request->validate(['phone' => ['required', 'string', 'regex:/^\+[1-9]\d{7,14}$/']], ['phone.regex' => 'Enter the number with its country code, like +61412345678.']);
            TwoFactor::startSent($user, $type, $data['phone']);
        } else {
            TwoFactor::startSent($user, $type);
        }

        return ['sent' => true];
    }

    /** Proves the first code and turns the way on. The first way also returns the recovery codes, which are shown only now. */
    public function confirm(Request $request, string $type)
    {
        $type = $this->type($type);
        $data = $request->validate(['code' => 'required|string|max:20', 'frequency' => ['nullable', Rule::enum(TwoFactorFrequency::class)]]);
        $wasOff = ! TwoFactor::enabled($request->user());
        $codes = TwoFactor::confirm($request->user(), $type, $data['code']);
        if ($wasOff && ! empty($data['frequency'])) { // turning two-step on is the moment to say how often a code is asked for (no password: this only adds protection)
            TwoFactor::setFrequency($request->user(), TwoFactorFrequency::from($data['frequency']));
        }
        $this->audit($request->user(), 'two_factor_on', 'Turned on two-factor sign-in: '.$type->label(), $request);

        return $this->status($request->user()) + ['recovery_codes' => $codes];
    }

    public function destroy(Request $request, string $type)
    {
        $this->password($request);
        $type = $this->type($type);
        TwoFactor::disable($request->user(), $type);
        $this->audit($request->user(), 'two_factor_off', 'Turned off two-factor sign-in: '.$type->label(), $request);

        return $this->status($request->user());
    }

    /** How often a code is asked for. Asking less often weakens protection, so it needs the password. */
    public function settings(Request $request)
    {
        $this->password($request);
        $data = $request->validate(['frequency' => ['required', Rule::enum(TwoFactorFrequency::class)]]);
        TwoFactor::setFrequency($request->user(), TwoFactorFrequency::from($data['frequency']));
        $this->audit($request->user(), 'two_factor_frequency', 'Chose to be asked for a code: '.TwoFactorFrequency::from($data['frequency'])->label(), $request);

        return $this->status($request->user());
    }

    /** Which way is shown first at sign-in, and where the code is sent. */
    public function preferences(Request $request)
    {
        $data = $request->validate(['preferred' => ['required', Rule::enum(TwoFactorType::class)], 'delivery' => ['required', Rule::enum(TwoFactorDelivery::class)]]);
        TwoFactor::setPreferences($request->user(), TwoFactorType::from($data['preferred']), TwoFactorDelivery::from($data['delivery']));

        return $this->status($request->user());
    }

    /** Turns two-step verification off altogether: every way, the recovery codes and the trusted browsers. */
    public function disable(Request $request)
    {
        $this->password($request);
        TwoFactor::clear($request->user());
        $this->audit($request->user(), 'two_factor_off', 'Turned off two-factor sign-in', $request);

        return $this->status($request->user());
    }

    /** Stops trusting one browser, or all of them. */
    public function forgetDevice(Request $request, ?int $id = null)
    {
        TwoFactor::forgetDevices($request->user(), $id);

        return $this->status($request->user());
    }

    public function recoveryCodes(Request $request)
    {
        $this->password($request);
        abort_unless(TwoFactor::enabled($request->user()), 422, 'Turn on a second step first.');
        $codes = TwoFactor::newRecoveryCodes($request->user());
        $this->audit($request->user(), 'two_factor_codes', 'Made new recovery codes', $request);

        return $this->status($request->user()) + ['recovery_codes' => $codes];
    }

    /** An admin helps someone who lost their phone and their recovery codes: everything is switched off so they can sign in and set it up again. */
    public function reset(Request $request, User $user)
    {
        abort_unless($user->company_id === $request->user()->company_id, 404);
        abort_if($user->id === $request->user()->id, 422, 'Use your own account page to change your own second step.');
        abort_if($user->role === Role::Owner && ! $request->user()->hasRole(Role::Owner), 403, 'Only the owner can reset the owner.');
        TwoFactor::clear($user);
        $this->audit($request->user(), 'two_factor_reset', 'Reset two-factor sign-in for '.$user->email, $request);

        return response()->noContent();
    }

    protected function status(User $user): array
    {
        $methods = TwoFactor::methods($user);

        return [
            'enabled' => $methods->isNotEmpty(),
            'methods' => $methods->map(fn ($m) => ['type' => $m->type->value, 'label' => $m->type->label(), 'hint' => TwoFactor::hint($user, $m), 'last_used_at' => $m->last_used_at])->values(),
            'available' => TwoFactor::available($user),
            'recovery_codes_left' => TwoFactor::recoveryLeft($user),
            'preferred' => $user->two_factor_preferred?->value,
            'delivery' => $user->two_factor_delivery->value,
            'deliveries' => TwoFactorDelivery::options(),
            'frequency' => $user->two_factor_frequency->value,
            'frequencies' => TwoFactorFrequency::options(),
            'devices' => TwoFactor::devices($user),
        ];
    }

    protected function type(string $type): TwoFactorType
    {
        return TwoFactorType::tryFrom(strtoupper($type)) ?? abort(404);
    }

    /** Taking protection away or making new codes needs the password again, so a borrowed, signed-in browser cannot do it. */
    protected function password(Request $request): void
    {
        $data = $request->validate(['password' => 'required|string']);
        if (! Hash::check($data['password'], $request->user()->password)) {
            throw ValidationException::withMessages(['password' => 'That password is not right.']);
        }
    }

    protected function audit(User $user, string $action, string $text, Request $request): void
    {
        ActivityLog::create(['company_id' => $user->company_id, 'user_id' => $user->id, 'user_name' => $user->name, 'action' => $action, 'description' => $text, 'ip' => $request->ip()]);
    }
}
