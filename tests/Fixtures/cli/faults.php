<?php

declare(strict_types=1);

/*
 * Runs the real CLI Application with injected faulty commands, set up the way bin/sync sets
 * it up, so tests can observe how the error boundary treats warnings, notices, deprecations
 * and exceptions. Usage: php faults.php <command> [args...]
 */

use EnrolmentSync\Delivery\Cli\Application;
use EnrolmentSync\Delivery\Cli\Output;
use EnrolmentSync\Infrastructure\Runtime\WarningsAsExceptions;

require __DIR__ . '/../../../vendor/autoload.php';

error_reporting(E_ALL);
ini_set('display_errors', 'stderr');
(new WarningsAsExceptions())->register();

$commands = [
    'warning' => static function (array $arguments, Output $output): int {
        $values = [];

        return (int) $values['missing'];
    },
    'notice' => static function (array $arguments, Output $output): int {
        trigger_error('SECRET-notice', E_USER_NOTICE);

        return 0;
    },
    'deprecated' => static function (array $arguments, Output $output): int {
        trigger_error('SECRET-deprecated', E_USER_DEPRECATED);

        return 0;
    },
    'throw' => static function (array $arguments, Output $output): int {
        throw new RuntimeException('SECRET-token-abc /app/secret/path');
    },
    'typeerror' => static function (array $arguments, Output $output): int {
        return strlen([]);
    },
    'suppressed' => static function (array $arguments, Output $output): int {
        $values = [];
        $ignored = @$values['missing'];
        $output->out('{"rows":[]}');

        return 0;
    },
    'ok' => static function (array $arguments, Output $output): int {
        $output->out('{"rows":[]}');

        return 0;
    },
];

exit((new Application(new Output(STDOUT, STDERR), $commands))->run($argv));
