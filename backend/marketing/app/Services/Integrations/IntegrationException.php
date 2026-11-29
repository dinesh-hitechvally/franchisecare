<?php

namespace App\Services\Integrations;

use RuntimeException;

/** A problem talking to a platform, worded for the person who has to fix it (shown as is in the app). */
class IntegrationException extends RuntimeException
{
    /** Is this likely to pass by itself (the platform is busy or unreachable)? A sync then waits and tries again instead of failing. */
    public bool $temporary = false;

    public static function temporary(string $message): static
    {
        $e = new static($message);
        $e->temporary = true;

        return $e;
    }
}
