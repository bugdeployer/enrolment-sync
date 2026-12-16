<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Http;

use EnrolmentSync\Delivery\Http\Kernel;
use EnrolmentSync\Delivery\Http\Request;
use EnrolmentSync\Delivery\Http\Router;
use EnrolmentSync\Infrastructure\Runtime\WarningsAsExceptions;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class KernelTest extends TestCase
{
    private string $logFile;
    private string|false $previousLog;
    private int $previousReporting;

    protected function setUp(): void
    {
        // PHPUnit lowers error_reporting() during a test; the entry points run with E_ALL.
        $this->previousReporting = error_reporting(E_ALL);
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'kernellog');
        $this->previousLog = ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        error_reporting($this->previousReporting);
        ini_set('error_log', (string) $this->previousLog);
        unlink($this->logFile);
    }

    public function testAnUnexpectedExceptionBecomesASafe500WithAnOperationId(): void
    {
        $router = new Router();
        $router->add('GET', '/boom', static function (): never {
            throw new RuntimeException('SECRET-token-abc /app/secret/path');
        });

        $response = (new Kernel($router))->handle(new Request('GET', '/boom'));
        $body = json_decode($response->body, true);
        $log = (string) file_get_contents($this->logFile);

        self::assertSame(500, $response->status);
        self::assertSame('internal_error', $body['error']['code']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $body['error']['operationId']);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
        self::assertStringNotContainsStringIgnoringCase('secret', $response->body);
        self::assertStringContainsString('operation=' . $body['error']['operationId'], $log);
        self::assertStringContainsString('exception=RuntimeException', $log);
        self::assertStringNotContainsStringIgnoringCase('secret', $log);
        self::assertStringNotContainsString('#0', $log);
    }

    public function testWarningsInAHandlerBecomeASafe500(): void
    {
        (new WarningsAsExceptions())->register();
        $router = new Router();
        $router->add('GET', '/warn', static function (): never {
            $values = [];
            $values['missing'];
            throw new RuntimeException('unreachable');
        });

        try {
            $response = (new Kernel($router))->handle(new Request('GET', '/warn'));
        } finally {
            restore_error_handler();
        }

        self::assertSame(500, $response->status);
        self::assertStringContainsString('exception=ErrorException', (string) file_get_contents($this->logFile));
        self::assertStringNotContainsString('Undefined', $response->body);
    }
}
