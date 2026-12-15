<?php

declare(strict_types=1);

namespace FranchiseCare\Test;

use Psr\Clock\ClockInterface;

final class Greeter
{
    public function __construct(
        private readonly ClockInterface $clock,
        private readonly string $defaultName = 'World',
    ) {}

    public function greet(?string $name = null): string
    {
        $name = trim($name ?? '');
        $hour = (int) $this->clock->now()->format('G');

        $salutation = match (true) {
            $hour < 12 => 'Good morning',
            $hour < 18 => 'Good afternoon',
            default => 'Good evening',
        };

        return sprintf('%s, %s!', $salutation, $name !== '' ? $name : $this->defaultName);
    }
}
