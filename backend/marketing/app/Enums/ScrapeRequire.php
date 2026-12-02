<?php

namespace App\Enums;

/** What every scraped person must come with to be accepted. */
enum ScrapeRequire: string
{
    case Email = 'EMAIL';   // an email address (a phone number is kept too when it comes)
    case Phone = 'PHONE';   // a phone number (an email address is kept too when it comes)
    case Both = 'BOTH';     // an email address and a phone number
    case Either = 'EITHER'; // an email address or a phone number: one of them is enough

    public function needsEmail(): bool
    {
        return $this === self::Email || $this === self::Both;
    }

    public function needsPhone(): bool
    {
        return $this === self::Phone || $this === self::Both;
    }
}
