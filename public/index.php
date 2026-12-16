<?php

declare(strict_types=1);

use EnrolmentSync\Bootstrap\Composition;
use EnrolmentSync\Delivery\Http\Request;
use EnrolmentSync\Delivery\Http\ResponseEmitter;
use EnrolmentSync\Infrastructure\Runtime\WarningsAsExceptions;

try {
    require __DIR__ . '/../vendor/autoload.php';

    // Surface warnings and notices as exceptions so the Kernel can turn them into a
    // safe 500 instead of letting them reach the response body.
    (new WarningsAsExceptions())->register();

    $kernel = (new Composition(getenv()))->httpKernel();
    (new ResponseEmitter())->emit($kernel->handle(Request::fromServer($_SERVER)));
} catch (Throwable $e) {
    // Failure before or outside the Kernel (autoloading, composition, emitting). The
    // application classes may be unavailable, so this envelope is written by hand. Only
    // the exception class is logged; messages can contain paths or secrets.
    $operationId = 'unavailable';
    try {
        $operationId = bin2hex(random_bytes(8));
    } catch (Throwable) {
        // keep the placeholder
    }
    error_log(sprintf('operation=%s code=internal_error phase=bootstrap exception=%s', $operationId, $e::class));

    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
    }
    echo json_encode(
        ['error' => ['code' => 'internal_error', 'message' => 'An unexpected error occurred.', 'operationId' => $operationId]],
        JSON_UNESCAPED_SLASHES
    );
}
