<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Http;

use EnrolmentSync\Delivery\Http\Response;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function testJsonResponsesCarryTheSecurityHeaders(): void
    {
        $response = Response::json(200, ['status' => 'ok']);

        self::assertSame(200, $response->status);
        self::assertSame('{"status":"ok"}', $response->body);
        self::assertSame('application/json; charset=utf-8', $response->headers['Content-Type']);
        self::assertSame('no-store', $response->headers['Cache-Control']);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
        self::assertSame('no-referrer', $response->headers['Referrer-Policy']);
    }

    public function testErrorEnvelopeShapeAndExtraFields(): void
    {
        $response = Response::error(503, 'database_unavailable', 'Try later.', ['retryable' => true]);

        self::assertSame(
            ['error' => ['code' => 'database_unavailable', 'message' => 'Try later.', 'retryable' => true]],
            json_decode($response->body, true)
        );
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
    }

    public function testExtraHeadersAreAddedWithoutDroppingTheSecurityHeaders(): void
    {
        $response = Response::error(405, 'method_not_allowed', 'No.', [], ['Allow' => 'GET']);

        self::assertSame('GET', $response->headers['Allow']);
        self::assertSame('no-store', $response->headers['Cache-Control']);
    }
}
