<?php

declare(strict_types=1);

/*
 * Child process for timeout tests: runs the real ConnectionFactory against PROBE_HOST:PROBE_PORT
 * with PROBE_TIMEOUT seconds and prints one JSON line (outcome class, elapsed seconds, the full
 * exception text). Started with a hard deadline by the parent, which is the watchdog.
 */

use EnrolmentSync\Infrastructure\Config\DatabaseSettings;
use EnrolmentSync\Infrastructure\Database\ConnectionFactory;

require __DIR__ . '/../../vendor/autoload.php';

$settings = DatabaseSettings::fromEnvironment([
    'DB_HOST' => (string) getenv('PROBE_HOST'),
    'DB_PORT' => (string) getenv('PROBE_PORT'),
    'DB_NAME' => 'stall_db',
    'DB_USER' => 'stall_user',
    'DB_PASSWORD' => 'stall-password-5521',
]);

$started = hrtime(true);
$outcome = 'connected';
$text = '';
try {
    (new ConnectionFactory())->connect($settings, (int) getenv('PROBE_TIMEOUT'));
} catch (Throwable $e) {
    $outcome = $e::class;
    $text = (string) $e;
}

fwrite(STDOUT, json_encode([
    'outcome' => $outcome,
    'elapsed' => (hrtime(true) - $started) / 1_000_000_000,
    'text' => $text,
], JSON_THROW_ON_ERROR) . "\n");
