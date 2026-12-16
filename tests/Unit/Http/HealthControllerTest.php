<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Http;

use EnrolmentSync\Delivery\Http\HealthController;
use EnrolmentSync\Delivery\Http\Request;
use EnrolmentSync\Infrastructure\Database\ReadinessProbe;
use PHPUnit\Framework\TestCase;

final class HealthControllerTest extends TestCase
{
    private function probe(bool $ready): ReadinessProbe
    {
        return new class ($ready) implements ReadinessProbe {
            public function __construct(private readonly bool $ready)
            {
            }

            public function isReady(): bool
            {
                return $this->ready;
            }
        };
    }

    public function testReadyIs200WithAStatusBody(): void
    {
        $response = (new HealthController($this->probe(true)))(new Request('GET', '/api/health'));

        self::assertSame(200, $response->status);
        self::assertSame(['status' => 'ok', 'checks' => ['database' => 'ok']], json_decode($response->body, true));
    }

    public function testNotReadyIsARetryable503EnvelopeWithoutDetails(): void
    {
        $response = (new HealthController($this->probe(false)))(new Request('GET', '/api/health'));

        self::assertSame(503, $response->status);
        self::assertSame(
            ['error' => ['code' => 'database_unavailable', 'message' => 'The service is not ready. Try again shortly.', 'retryable' => true]],
            json_decode($response->body, true)
        );
        self::assertSame('no-store', $response->headers['Cache-Control']);
    }
}
