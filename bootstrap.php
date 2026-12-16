<?php

declare(strict_types=1);

use EnrolmentSync\Delivery\Http\HealthController;
use EnrolmentSync\Delivery\Http\Kernel;
use EnrolmentSync\Delivery\Http\Router;
use EnrolmentSync\Infrastructure\Database\DatabaseReadinessProbe;
use EnrolmentSync\Infrastructure\Runtime\WarningsAsExceptions;

// Composition root: explicit construction, no global registry.

// Surface warnings and notices as exceptions so the Kernel can turn them into a
// safe 500 instead of letting them reach the response body.
(new WarningsAsExceptions())->register();

$router = new Router();
$router->add('GET', '/api/health', new HealthController(new DatabaseReadinessProbe(getenv())));

return new Kernel($router);
