<?php

declare(strict_types=1);

use FranchiseCare\Test\Clock\FrozenClock;
use FranchiseCare\Test\Clock\SystemClock;
use FranchiseCare\Test\Greeter;
use Psr\Clock\ClockInterface;

require __DIR__ . '/../vendor/autoload.php';

$failures = 0;

$assert = static function (string $label, mixed $expected, mixed $actual) use (&$failures): void {
    $ok = $expected === $actual;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'PASS' : 'FAIL'), ' ', $label, $ok ? '' : sprintf(
        " (expected %s, got %s)",
        var_export($expected, true),
        var_export($actual, true),
    ), "\n";
};

$at = static fn(string $time): Greeter => new Greeter(
    new FrozenClock(new DateTimeImmutable("2026-12-02 $time")),
);

$assert('morning', 'Good morning, World!', $at('09:00')->greet());
$assert('afternoon', 'Good afternoon, Dinesh!', $at('13:30')->greet('Dinesh'));
$assert('evening', 'Good evening, World!', $at('19:00')->greet('  '));

$frozen = new FrozenClock(new DateTimeImmutable('2026-12-02 11:59:00'));
$frozen->advance(new DateInterval('PT2M'));
$assert('advance', '12:01', $frozen->now()->format('H:i'));

$assert('system clock is PSR-20', true, new SystemClock() instanceof ClockInterface);
$assert('system clock moves', true, (new SystemClock())->now() <= new DateTimeImmutable());

exit($failures === 0 ? 0 : 1);
