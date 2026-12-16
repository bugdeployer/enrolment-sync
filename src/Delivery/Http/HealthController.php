<?php

declare(strict_types=1);

namespace EnrolmentSync\Delivery\Http;

use EnrolmentSync\Infrastructure\Database\ReadinessProbe;

final class HealthController
{
    public function __construct(private readonly ReadinessProbe $probe)
    {
    }

    public function __invoke(Request $request): Response
    {
        if (!$this->probe->isReady()) {
            return Response::error(
                503,
                'database_unavailable',
                'The service is not ready. Try again shortly.',
                ['retryable' => true]
            );
        }

        return Response::json(200, ['status' => 'ok', 'checks' => ['database' => 'ok']]);
    }
}
