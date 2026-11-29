<?php

namespace App\Enums;

/** How often someone is asked for a code on a browser they have already proven themselves on. */
enum TwoFactorFrequency: string
{
    case Always = 'ALWAYS';   // every sign-in
    case Daily = 'DAILY';
    case Weekly = 'WEEKLY';
    case Monthly = 'MONTHLY';

    /** How many days a browser stays trusted after a code was entered on it. 0 = never trusted. */
    public function days(): int
    {
        return match ($this) {
            self::Always => 0,
            self::Daily => 1,
            self::Weekly => 7,
            self::Monthly => 30,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Always => 'Every time I sign in',
            self::Daily => 'Once a day on a browser I trust',
            self::Weekly => 'Once a week on a browser I trust',
            self::Monthly => 'Once a month on a browser I trust',
        };
    }

    /** @return list<array{value: string, label: string, days: int}> */
    public static function options(): array
    {
        return array_map(fn (self $f) => ['value' => $f->value, 'label' => $f->label(), 'days' => $f->days()], self::cases());
    }
}
