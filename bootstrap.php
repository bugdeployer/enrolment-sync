<?php

declare(strict_types=1);

use EnrolmentSync\Delivery\Http\HealthController;
use EnrolmentSync\Delivery\Http\Kernel;
use EnrolmentSync\Delivery\Http\Router;
use EnrolmentSync\Infrastructure\Database\DatabaseReadinessProbe;

// Composition root: explicit construction, no global registry.

// Surface warnings and notices as exceptions so the Kernel can turn them into a
// safe 500 instead of letting them reach the response body.
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

$router = new Router();
$router->add('GET', '/api/health', new HealthController(new DatabaseReadinessProbe(getenv())));

return new Kernel($router);
