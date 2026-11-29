<?php

namespace App\Enums;

/** The ways a person can prove it is them after their password. */
enum TwoFactorType: string
{
    case Totp = 'TOTP';   // an authenticator app: Google Authenticator, Microsoft Authenticator, Authy, 1Password, Bitwarden…
    case Email = 'EMAIL'; // a code sent to the sign-in email
    case Sms = 'SMS';     // a code sent to a mobile number

    public function label(): string
    {
        return match ($this) {
            self::Totp => 'Authenticator app',
            self::Email => 'Email code',
            self::Sms => 'Text message (SMS) code',
        };
    }

    /** Does the person ask for a code to be sent (email, SMS), or do they read it from their own app? */
    public function isSent(): bool
    {
        return $this !== self::Totp;
    }
}
