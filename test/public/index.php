<?php

declare(strict_types=1);

use FranchiseCare\Test\Clock\SystemClock;
use FranchiseCare\Test\Greeter;

require __DIR__ . '/../vendor/autoload.php';

$greeter = new Greeter(new SystemClock());

header('Content-Type: text/plain; charset=utf-8');
echo $greeter->greet($_GET['name'] ?? null), "\n";
