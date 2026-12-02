<?php

namespace App\Enums;

/** How often the crawler goes through the domains by itself. */
enum ScrapeSchedule: string
{
    case Off = 'OFF';   // only when someone presses "Search now"
    case Daily = 'DAILY';
    case Weekly = 'WEEKLY';
    case Monthly = 'MONTHLY';

    /** Days between two automatic runs of the same domain. 0 = never by itself. */
    public function days(): int
    {
        return match ($this) {
            self::Off => 0,
            self::Daily => 1,
            self::Weekly => 7,
            self::Monthly => 30,
        };
    }
}
