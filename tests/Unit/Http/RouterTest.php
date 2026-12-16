<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Http;

use EnrolmentSync\Delivery\Http\Request;
use EnrolmentSync\Delivery\Http\Response;
use EnrolmentSync\Delivery\Http\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private function router(): Router
    {
        $router = new Router();
        $router->add('GET', '/api/health', static fn (Request $r): Response => Response::json(200, ['ok' => true]));

        return $router;
    }

    public function testDispatchesAMatchingRoute(): void
    {
        self::assertSame(200, $this->router()->dispatch(new Request('GET', '/api/health'))->status);
    }

    public function testUnknownPathsAreJson404s(): void
    {
        foreach (['/', '/nope', '/api/health/', '/API/health'] as $path) {
            $response = $this->router()->dispatch(new Request('GET', $path));

            self::assertSame(404, $response->status, $path);
            self::assertSame('not_found', json_decode($response->body, true)['error']['code']);
        }
    }

    public function testUnsupportedMethodsAre405WithAnAllowHeader(): void
    {
        foreach (['POST', 'PUT', 'DELETE', 'HEAD', 'OPTIONS'] as $method) {
            $response = $this->router()->dispatch(new Request($method, '/api/health'));

            self::assertSame(405, $response->status, $method);
            self::assertSame('GET', $response->headers['Allow']);
            self::assertSame('method_not_allowed', json_decode($response->body, true)['error']['code']);
        }
    }

    public function testAllowListsEveryRegisteredMethodForThePath(): void
    {
        $router = $this->router();
        $router->add('POST', '/api/health', static fn (Request $r): Response => Response::json(200, []));

        self::assertSame('GET, POST', $router->dispatch(new Request('DELETE', '/api/health'))->headers['Allow']);
    }
}
