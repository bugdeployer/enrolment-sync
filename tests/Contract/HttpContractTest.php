<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Contract;

use EnrolmentSync\Tests\Support\FixtureProcess;
use EnrolmentSync\Tests\Support\HttpServer;
use EnrolmentSync\Tests\Support\TestDatabaseConfig;
use PHPUnit\Framework\TestCase;

/**
 * The HTTP API on the wire: a real single-worker `php -S` process serving public/index.php,
 * pointed at the disposable test database. Concurrency across workers is not tested here.
 */
final class HttpContractTest extends TestCase
{
    private ?HttpServer $server = null;
    /** @var list<string> */
    private array $temporary = [];

    protected function tearDown(): void
    {
        $this->server?->stop();
        foreach ($this->temporary as $path) {
            $this->remove($path);
        }
    }

    private function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function databaseEnvironment(array $overrides = []): array
    {
        $config = TestDatabaseConfig::fromEnvironment(getenv());

        return $overrides + [
            'DB_HOST' => $config->host, 'DB_PORT' => $config->port, 'DB_NAME' => $config->name,
            'DB_USER' => $config->user, 'DB_PASSWORD' => $config->password,
        ];
    }

    /** @param array<string, string> $environment */
    private function serve(array $environment, ?string $root = null): HttpServer
    {
        return $this->server = HttpServer::start($root ?? dirname(__DIR__, 2), $environment);
    }

    /** @param array<string, string> $headers */
    private function assertSecurityHeaders(array $headers): void
    {
        self::assertSame('application/json; charset=utf-8', $headers['content-type']);
        self::assertSame('no-store', $headers['cache-control']);
        self::assertSame('nosniff', $headers['x-content-type-options']);
        self::assertSame('no-referrer', $headers['referrer-policy']);
    }

    public function testHealthIs200WithJsonAndSecurityHeaders(): void
    {
        $response = $this->serve($this->databaseEnvironment())->request('GET', '/api/health');

        self::assertSame(200, $response->status);
        self::assertSame(['status' => 'ok', 'checks' => ['database' => 'ok']], $response->json());
        $this->assertSecurityHeaders($response->headers);
    }

    public function testHealthIs503WhenTheDatabaseIsUnavailableWithoutDisclosure(): void
    {
        $server = $this->serve($this->databaseEnvironment(['DB_PASSWORD' => 'wrong-password-value-91']));

        $response = $server->request('GET', '/api/health');

        self::assertSame(503, $response->status);
        self::assertSame('database_unavailable', $response->json()['error']['code']);
        self::assertTrue($response->json()['error']['retryable']);
        $this->assertSecurityHeaders($response->headers);
        self::assertStringNotContainsString('wrong-password-value-91', $response->body . $server->log());
    }

    public function testHealthIs503WithinTheReadinessTimeoutWhenTheDatabaseAcceptsAndStalls(): void
    {
        $stall = FixtureProcess::start('stalling-server.php', ['12']);
        try {
            $server = $this->serve([
                'DB_HOST' => '127.0.0.1', 'DB_PORT' => $stall->port(), 'DB_NAME' => 'stall_db',
                'DB_USER' => 'stall_user', 'DB_PASSWORD' => 'stall-password-5521',
            ]);

            $started = microtime(true);
            $response = $server->request('GET', '/api/health');
            $elapsed = microtime(true) - $started;

            self::assertContains('ACCEPTED', $stall->lines(), 'the connection must actually have reached the stalled server');
            self::assertSame(503, $response->status);
            self::assertSame('database_unavailable', $response->json()['error']['code']);
            // Request duration here is dominated by the 2 second readiness connect timeout; it is not a general
            // guarantee for every network failure.
            self::assertGreaterThan(1.5, $elapsed);
            self::assertLessThan(4.5, $elapsed);
            self::assertStringNotContainsString('stall-password-5521', $response->body . $server->log());
            self::assertStringNotContainsString('stall_user', $response->body);
        } finally {
            $stall->stop();
        }
    }

    public function testHealthIsASafe500WhenConfigurationIsMissing(): void
    {
        $server = $this->serve([]);

        $response = $server->request('GET', '/api/health');

        self::assertSame(500, $response->status);
        self::assertSame('internal_error', $response->json()['error']['code']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $response->json()['error']['operationId']);
        self::assertStringNotContainsString('DB_', $response->body);
        self::assertStringContainsString('exception=EnrolmentSync\Infrastructure\Config\ConfigurationException', $server->log());
        $this->assertSecurityHeaders($response->headers);
    }

    public function testUnknownRoutesAreJson404s(): void
    {
        $server = $this->serve($this->databaseEnvironment());

        foreach (['/', '/nope', '/api/health/'] as $path) {
            $response = $server->request('GET', $path);

            self::assertSame(404, $response->status, $path);
            self::assertSame('not_found', $response->json()['error']['code']);
            $this->assertSecurityHeaders($response->headers);
        }
    }

    public function testUnsupportedMethodsAre405WithAnAllowHeader(): void
    {
        $server = $this->serve($this->databaseEnvironment());

        foreach (['POST', 'PUT', 'DELETE', 'OPTIONS'] as $method) {
            $response = $server->request($method, '/api/health');

            self::assertSame(405, $response->status, $method);
            self::assertSame('GET', $response->headers['allow']);
            self::assertSame('method_not_allowed', $response->json()['error']['code']);
        }
    }

    public function testAFailureDuringHttpBootstrapIsASafe500(): void
    {
        $tree = sys_get_temp_dir() . '/http-bootstrap-' . bin2hex(random_bytes(6));
        $this->temporary[] = $tree;
        mkdir($tree . '/public', 0777, true);
        mkdir($tree . '/vendor');
        copy(dirname(__DIR__, 2) . '/public/index.php', $tree . '/public/index.php');
        file_put_contents($tree . '/vendor/autoload.php', "<?php\nthrow new RuntimeException('SECRET-bootstrap-token /app/secret/path');\n");

        $server = $this->serve([], $tree);
        $response = $server->request('GET', '/api/health');

        self::assertSame(500, $response->status);
        self::assertSame('internal_error', $response->json()['error']['code']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $response->json()['error']['operationId']);
        $this->assertSecurityHeaders($response->headers);
        self::assertStringNotContainsStringIgnoringCase('secret', $response->body . $server->log());
        self::assertStringContainsString('phase=bootstrap exception=RuntimeException', $server->log());
    }
}
