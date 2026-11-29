<?php

namespace App\Enums;

/** Where the code is sent the moment the password is accepted. An authenticator app needs nothing sent: the person reads the code from it. */
enum TwoFactorDelivery: string
{
    case Preferred = 'PREFERRED'; // only to the way the person prefers (if that way is email or SMS)
    case All = 'ALL';             // to every email / SMS way they have set up, at once

    public function label(): string
    {
        return match ($this) {
            self::Preferred => 'Only my preferred way',
            self::All => 'Every way I have set up (email and text message at once)',
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $d) => ['value' => $d->value, 'label' => $d->label()], self::cases());
    }
}
