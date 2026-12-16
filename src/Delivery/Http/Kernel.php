<?php

declare(strict_types=1);

namespace EnrolmentSync\Delivery\Http;

use Throwable;

/**
 * Single top-level error boundary for the HTTP entry point. Unexpected failures
 * become a generic 500 envelope; only an operation id and the exception class
 * are logged, never messages, stack traces, SQL or request data.
 */
final class Kernel
{
    public function __construct(private readonly Router $router)
    {
    }

    public function handle(Request $request): Response
    {
        try {
            return $this->router->dispatch($request);
        } catch (Throwable $e) {
            $operationId = bin2hex(random_bytes(8));
            error_log(sprintf('operation=%s code=internal_error exception=%s', $operationId, $e::class));

            return Response::error(
                500,
                'internal_error',
                'An unexpected error occurred.',
                ['operationId' => $operationId]
            );
        }
    }
}
