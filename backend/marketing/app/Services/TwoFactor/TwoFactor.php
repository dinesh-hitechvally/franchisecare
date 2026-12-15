<?php

namespace App\Services\TwoFactor;

use App\Enums\TwoFactorDelivery;
use App\Enums\TwoFactorFrequency;
use App\Enums\TwoFactorType;
use App\Models\TwoFactorDevice;
use App\Models\TwoFactorMethod;
use App\Models\TwoFactorRecoveryCode;
use App\Models\User;
use App\Services\CompanyMailer;
use App\Services\Sms\SmsManager;
use App\Services\SmsSettings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The second step of signing in. A person may set up several ways (an authenticator app, an email code, an SMS code); any one of them
 * opens the door, and one-time recovery codes cover a lost phone. Passing the password with a way set up does not sign anyone in:
 * it starts a short-lived "challenge" that one correct code turns into a session.
 */
class TwoFactor
{
    public const CODE_MINUTES = 10;       // how long an emailed / texted code works

    public const CHALLENGE_MINUTES = 10;  // how long after the password the second step may take

    public const MAX_TRIES = 5;           // wrong codes before a code or challenge is thrown away

    public const RECOVERY_CODES = 8;

    // ------------------------------------------------------------------ what a user has

    /** @return Collection<int, TwoFactorMethod> */
    public static function methods(User $user)
    {
        return TwoFactorMethod::where('user_id', $user->id)->confirmed()->orderBy('id')->get();
    }

    /** The confirmed ways, the preferred one first. */
    public static function ordered(User $user)
    {
        return self::methods($user)->sortByDesc(fn ($m) => $m->type === $user->two_factor_preferred)->values();
    }

    public static function enabled(User $user): bool
    {
        return TwoFactorMethod::where('user_id', $user->id)->confirmed()->exists();
    }

    public static function recoveryLeft(User $user): int
    {
        return TwoFactorRecoveryCode::where('user_id', $user->id)->whereNull('used_at')->count();
    }

    /** Which ways this company's server can offer: SMS only where a real SMS service is connected (or while developing, when it is only logged). */
    public static function available(User $user): array
    {
        return [
            TwoFactorType::Totp->value => true,
            TwoFactorType::Email->value => true,
            TwoFactorType::Sms->value => $user->company && (SmsSettings::active($user->company) !== null || app()->environment('local', 'testing')),
        ];
    }

    /** A hint that tells the person which one is meant without giving it away: "j***@x.com", "••• 4567". */
    public static function hint(User $user, TwoFactorMethod $method): ?string
    {
        return match ($method->type) {
            TwoFactorType::Email => preg_replace('/^(.).*(@.*)$/', '$1***$2', $user->email),
            TwoFactorType::Sms => '••• '.substr((string) $method->phone, -4),
            default => null,
        };
    }

    // ------------------------------------------------------------------ setting a way up

    /**
     * Two groups that do not mix: an authenticator app on its own, or email and text message (either one, or both together).
     * Mixing them would let the weaker, sent code stand in for the app, so a second group is refused until the first is removed.
     */
    protected static function assertGroupAllows(User $user, TwoFactorType $type): void
    {
        $have = self::methods($user)->pluck('type');
        if ($type === TwoFactorType::Totp && $have->contains(fn ($t) => $t->isSent())) {
            throw ValidationException::withMessages(['type' => 'You use email or text message codes. Remove those first to switch to an authenticator app.']);
        }
        if ($type->isSent() && $have->contains(TwoFactorType::Totp)) {
            throw ValidationException::withMessages(['type' => 'You use an authenticator app. Remove it first to switch to email or text message codes.']);
        }
    }

    /** Starts an authenticator app: a new secret and the address a QR code carries. Nothing is on until the first code is confirmed. */
    public static function startTotp(User $user): array
    {
        self::assertGroupAllows($user, TwoFactorType::Totp);
        $secret = Totp::secret();
        self::pending($user, TwoFactorType::Totp, ['secret' => $secret, 'last_used_step' => null]);

        return ['secret' => $secret, 'uri' => Totp::uri($secret, $user->email, config('app.name', 'Marketing'))];
    }

    /** Starts an email or SMS code: sends a first code to prove it reaches the person. */
    public static function startSent(User $user, TwoFactorType $type, ?string $phone = null): void
    {
        self::assertGroupAllows($user, $type);
        $method = self::pending($user, $type, ['phone' => $type === TwoFactorType::Sms ? $phone : null]);
        self::sendCode($user, $method);
    }

    protected static function pending(User $user, TwoFactorType $type, array $values): TwoFactorMethod
    {
        $method = TwoFactorMethod::firstOrNew(['user_id' => $user->id, 'type' => $type]);
        $method->forceFill(['user_id' => $user->id] + $values + ['confirmed_at' => null])->save();

        return $method;
    }

    /** Proves the first code, which turns the way on. Returns the recovery codes when this was the first way (shown once), otherwise null. */
    public static function confirm(User $user, TwoFactorType $type, string $code): ?array
    {
        $method = TwoFactorMethod::where('user_id', $user->id)->where('type', $type)->first();
        if (! $method || ! self::check($user, $method, $code)) {
            throw ValidationException::withMessages(['code' => 'That code is not right. Check it and try again.']);
        }
        $first = ! self::enabled($user);
        $method->forceFill(['confirmed_at' => now()])->save();
        if ($user->two_factor_preferred === null) {
            $user->forceFill(['two_factor_preferred' => $type])->save();
        }

        return $first ? self::newRecoveryCodes($user) : null;
    }

    public static function disable(User $user, TwoFactorType $type): void
    {
        TwoFactorMethod::where('user_id', $user->id)->where('type', $type)->delete();
        if (! self::enabled($user)) {
            self::clear($user);
        } elseif ($user->two_factor_preferred === $type) {
            $user->forceFill(['two_factor_preferred' => self::methods($user)->first()?->type])->save();
        }
    }

    /** Switches everything off: every way, every recovery code and every trusted browser (an admin helping someone who is locked out, or the last way removed). */
    public static function clear(User $user): void
    {
        TwoFactorMethod::where('user_id', $user->id)->delete();
        TwoFactorRecoveryCode::where('user_id', $user->id)->delete();
        self::forgetDevices($user);
        $user->forceFill(['two_factor_preferred' => null, 'two_factor_delivery' => TwoFactorDelivery::Preferred, 'two_factor_frequency' => TwoFactorFrequency::Always])->save();
    }

    // ------------------------------------------------------------------ codes

    /** Sends a fresh code by email or SMS. Throws a readable message when it cannot be sent. */
    public static function sendCode(User $user, TwoFactorMethod $method): void
    {
        $code = (string) random_int(100000, 999999);
        Cache::put(self::codeKey($user, $method->type), ['hash' => self::hash($code), 'tries' => 0], now()->addMinutes(self::CODE_MINUTES));

        $app = config('app.name', 'Marketing');
        $text = "Your $app sign-in code is $code. It works for ".self::CODE_MINUTES.' minutes. If you did not ask for it, ignore this message.';
        try {
            if ($method->type === TwoFactorType::Sms) {
                app(SmsManager::class)->forCompany($user->company)->send((string) $method->phone, $text);
            } else {
                CompanyMailer::for($user->company)->html('<p>'.e($text).'</p>', fn ($m) => $m->to($user->email)->subject("$app sign-in code"));
            }
        } catch (Throwable $e) {
            report($e);
            Cache::forget(self::codeKey($user, $method->type));
            throw ValidationException::withMessages(['method' => 'The code could not be sent right now. Try another way, or try again in a few minutes.']);
        }
    }

    /** Sends the sign-in code to where the person chose, the moment the password is accepted. Returns the ways it went to (an authenticator app needs nothing sent). */
    public static function autoSend(User $user): array
    {
        $ways = self::ordered($user)->filter(fn ($m) => $m->type->isSent());
        if ($user->two_factor_delivery !== TwoFactorDelivery::All) {
            $ways = $ways->filter(fn ($m) => $m->type === $user->two_factor_preferred);
        }
        $sent = [];
        foreach ($ways as $way) {
            try {
                self::sendCode($user, $way);
                $sent[] = $way->type->value;
            } catch (ValidationException) {
                // could not be sent: the person can press "Send code" or choose another way
            }
        }

        return $sent;
    }

    /** Chooses which way is shown first at sign-in, and whether the code goes only there or to every email / SMS way. */
    public static function setPreferences(User $user, TwoFactorType $preferred, TwoFactorDelivery $delivery): void
    {
        if (! self::methods($user)->contains('type', $preferred)) {
            throw ValidationException::withMessages(['preferred' => 'Set that way up first.']);
        }
        $user->forceFill(['two_factor_preferred' => $preferred, 'two_factor_delivery' => $delivery])->save();
    }

    /** Is this code right for this way? A wrong code counts against it; after MAX_TRIES a sent code is thrown away. */
    public static function check(User $user, TwoFactorMethod $method, string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code);

        if ($method->type === TwoFactorType::Totp) {
            $step = Totp::verify((string) $method->secret, $code, $method->last_used_step);
            if ($step === null) {
                return false;
            }
            $method->forceFill(['last_used_step' => $step, 'last_used_at' => now()])->save();

            return true;
        }

        $key = self::codeKey($user, $method->type);
        $sent = Cache::get($key);
        if (! $sent) {
            return false;
        }
        if (hash_equals($sent['hash'], self::hash($code))) {
            Cache::forget($key); // one code, one use
            $method->forceFill(['last_used_at' => now()])->save();

            return true;
        }
        $sent['tries']++;
        $sent['tries'] >= self::MAX_TRIES ? Cache::forget($key) : Cache::put($key, $sent, now()->addMinutes(self::CODE_MINUTES));

        return false;
    }

    protected static function codeKey(User $user, TwoFactorType $type): string
    {
        return 'two-factor:code:'.$user->id.':'.$type->value;
    }

    protected static function hash(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    // ------------------------------------------------------------------ recovery codes

    /** Replaces all recovery codes with new ones and returns them: this is the only time they can be seen. */
    public static function newRecoveryCodes(User $user): array
    {
        TwoFactorRecoveryCode::where('user_id', $user->id)->delete();
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $codes[] = Str::lower(Str::random(5).'-'.Str::random(5));
            (new TwoFactorRecoveryCode())->forceFill(['user_id' => $user->id, 'code_hash' => self::hash(end($codes))])->save();
        }

        return $codes;
    }

    /** Uses a recovery code up. */
    public static function useRecoveryCode(User $user, string $code): bool
    {
        $row = TwoFactorRecoveryCode::where('user_id', $user->id)->whereNull('used_at')->where('code_hash', self::hash(Str::lower(trim($code))))->first();
        $row?->forceFill(['used_at' => now()])->save();

        return $row !== null;
    }

    // ------------------------------------------------------------------ trusted browsers (how often a code is asked for)

    /** Is this token a browser of the user's that entered a code recently enough, going by how often they chose to be asked? */
    public static function trusted(User $user, ?string $token): bool
    {
        $days = $user->two_factor_frequency->days();
        if ($days === 0 || blank($token)) {
            return false;
        }
        $device = TwoFactorDevice::where('user_id', $user->id)->where('token_hash', hash('sha256', $token))->first();
        if (! $device || $device->verified_at->copy()->addDays($days)->isPast()) {
            return false;
        }
        $device->forceFill(['last_used_at' => now()])->save();

        return true;
    }

    /** Trusts the browser that just entered a code. Returns its token (kept by the browser, never stored here), or null when every sign-in asks for a code. */
    public static function trust(User $user, ?string $userAgent): ?string
    {
        $days = $user->two_factor_frequency->days();
        if ($days === 0) {
            return null;
        }
        TwoFactorDevice::where('user_id', $user->id)->where('verified_at', '<', now()->subDays($days))->delete(); // the ones that ran out
        $token = Str::random(60);
        (new TwoFactorDevice())->forceFill(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'name' => self::deviceName($userAgent), 'verified_at' => now()])->save();

        return $token;
    }

    /** The browsers currently trusted: those whose time has not run out. */
    public static function devices(User $user)
    {
        $days = $user->two_factor_frequency->days();

        return TwoFactorDevice::where('user_id', $user->id)->where('verified_at', '>=', now()->subDays(max($days, 0)))->orderByDesc('verified_at')->get()
            ->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'verified_at' => $d->verified_at, 'last_used_at' => $d->last_used_at, 'expires_at' => $d->verified_at->copy()->addDays($days)]);
    }

    public static function forgetDevices(User $user, ?int $id = null): void
    {
        TwoFactorDevice::where('user_id', $user->id)->when($id, fn ($q) => $q->whereKey($id))->delete();
    }

    /** Changes how often a code is asked for. A shorter time takes effect at once for browsers already trusted (their time is counted from when they entered a code). */
    public static function setFrequency(User $user, TwoFactorFrequency $frequency): void
    {
        $user->forceFill(['two_factor_frequency' => $frequency])->save();
        if ($frequency === TwoFactorFrequency::Always) {
            self::forgetDevices($user);
        }
    }

    /** "Chrome on Windows": enough to recognise a browser in the list. */
    public static function deviceName(?string $userAgent): string
    {
        $ua = (string) $userAgent;
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Firefox/') || str_contains($ua, 'FxiOS') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'A browser',
        };
        $system = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Mac OS X') || str_contains($ua, 'Macintosh') => 'Mac',
            str_contains($ua, 'CrOS') => 'ChromeOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => null,
        };

        return $system ? "$browser on $system" : $browser;
    }

    // ------------------------------------------------------------------ the sign-in challenge

    /** Starts the second step after a correct password. The returned token is all the browser holds until a code is proven. */
    public static function challenge(User $user): string
    {
        $token = Str::random(48);
        Cache::put(self::challengeKey($token), ['user' => $user->id, 'tries' => 0], now()->addMinutes(self::CHALLENGE_MINUTES));

        return $token;
    }

    /** The user a challenge belongs to, or a validation error when it is unknown or has run out. */
    public static function resolve(string $token): User
    {
        $data = Cache::get(self::challengeKey($token));
        $user = $data ? User::find($data['user']) : null;
        if (! $user) {
            throw ValidationException::withMessages(['challenge' => 'This sign-in has expired. Enter your email and password again.']);
        }

        return $user;
    }

    /** Counts a wrong code against the challenge; too many and it is gone, so the password must be entered again. */
    public static function failed(string $token): void
    {
        $data = Cache::get(self::challengeKey($token));
        if (! $data) {
            return;
        }
        $data['tries']++;
        $data['tries'] >= self::MAX_TRIES * 2 ? Cache::forget(self::challengeKey($token)) : Cache::put(self::challengeKey($token), $data, now()->addMinutes(self::CHALLENGE_MINUTES));
    }

    public static function finish(string $token): void
    {
        Cache::forget(self::challengeKey($token));
    }

    protected static function challengeKey(string $token): string
    {
        return 'two-factor:challenge:'.hash('sha256', $token);
    }
}
