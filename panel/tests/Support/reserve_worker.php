<?php

// Run by ContainerConcurrencyTest: one process that tries to take a place in an account's plan.
// Arguments: database, account, name, port, when to start.

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use NimVor\Database\Connection;
use NimVor\Services\ContainerQuota;
use NimVor\Services\PlanLimits;
use NimVor\Support\UserFacingException;

[, $path, $owner, $name, $port, $at] = $argv;
$db = Connection::sqlite($path);
$quota = new ContainerQuota($db, new PlanLimits($db));
while (microtime(true) < (float) $at) {
    usleep(500);
}
try {
    $quota->reserve(1, (int) $owner, 'wordpress', '', $name, 2, [(int) $port]);
    echo 'ok';
} catch (UserFacingException $e) {
    echo 'refused: ' . $e->getMessage();
}
