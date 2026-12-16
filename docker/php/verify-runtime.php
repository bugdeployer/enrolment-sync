<?php

declare(strict_types=1);

/*
 * Runtime verification for Task 01. Reports versions, extension presence,
 * configuration presence and database connectivity only. It never prints
 * credential values, connection strings or driver error messages.
 */

exit((static function (): int {
    $failures = 0;
    $report = static function (bool $ok, string $label, string $detail = '') use (&$failures): void {
        if (!$ok) {
            $failures++;
        }
        fwrite(STDOUT, sprintf("[%s] %s%s\n", $ok ? 'ok' : 'FAIL', $label, $detail === '' ? '' : ': ' . $detail));
    };

    $report(version_compare(PHP_VERSION, '8.4.0', '>='), 'php version', PHP_VERSION);

    foreach (['pdo_pgsql', 'intl', 'mbstring'] as $extension) {
        $report(extension_loaded($extension), 'extension ' . $extension);
    }

    $report(ini_get('memory_limit') === '128M', 'memory_limit', (string) ini_get('memory_limit'));
    $report(ini_get('display_errors') === 'stderr', 'display_errors', (string) ini_get('display_errors'));

    // Required configuration: a missing or empty value is a failure, and no
    // database connection is attempted with incomplete configuration.
    $config = [];
    foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'STORAGE_PATH'] as $name) {
        $value = getenv($name);
        $present = $value !== false && $value !== '';
        $report($present, 'config ' . $name, $present ? 'present' : 'missing or empty');
        if ($present) {
            $config[$name] = $value;
        }
    }

    if (isset($config['STORAGE_PATH'])) {
        $storage = $config['STORAGE_PATH'];
        $mode = is_dir($storage) ? substr(sprintf('%o', (int) fileperms($storage)), -4) : 'n/a';
        $report(is_dir($storage) && is_writable($storage), 'storage directory writable', 'mode ' . $mode);
    }

    if (count($config) < 6) {
        $report(false, 'database connection', 'skipped, configuration incomplete');

        return 1;
    }

    try {
        $pdo = new PDO(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s;connect_timeout=5',
                $config['DB_HOST'],
                $config['DB_PORT'],
                $config['DB_NAME']
            ),
            $config['DB_USER'],
            $config['DB_PASSWORD'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $major = intdiv((int) $pdo->query('SHOW server_version_num')->fetchColumn(), 10000);
        $report($major === 16, 'postgresql major version', (string) $major);
    } catch (PDOException $e) {
        // Connection failures carry a driver code (not a SQLSTATE) and a message that can
        // contain host and user names. Report a SQLSTATE only if PDO supplied a real
        // five-character one in errorInfo; otherwise stay generic.
        $sqlstate = is_array($e->errorInfo) ? (string) ($e->errorInfo[0] ?? '') : '';
        $detail = preg_match('/^[0-9A-Z]{5}$/', $sqlstate) === 1
            ? 'failed, SQLSTATE ' . $sqlstate
            : 'failed, could not connect or authenticate (details withheld)';
        $report(false, 'database connection', $detail);
    }

    return $failures === 0 ? 0 : 1;
})());
