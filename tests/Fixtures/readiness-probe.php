<?php

declare(strict_types=1);

/*
 * Child process: runs the real DatabaseReadinessProbe with the DB_* environment it was started
 * with and prints one JSON line (ready, elapsed seconds). The parent is the watchdog.
 */

use EnrolmentSync\Infrastructure\Database\ConnectionFactory;
use EnrolmentSync\Infrastructure\Database\DatabaseReadinessProbe;

require __DIR__ . '/../../vendor/autoload.php';

$started = hrtime(true);
$ready = (new DatabaseReadinessProbe(new ConnectionFactory(), getenv()))->isReady();

fwrite(STDOUT, json_encode([
    'ready' => $ready,
    'elapsed' => (hrtime(true) - $started) / 1_000_000_000,
], JSON_THROW_ON_ERROR) . "\n");
