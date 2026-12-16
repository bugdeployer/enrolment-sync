<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Bootstrap\Composition;
use EnrolmentSync\Delivery\Http\Request;
use EnrolmentSync\Infrastructure\Config\ConfigurationException;
use EnrolmentSync\Infrastructure\Database\ConnectionFactory;
use EnrolmentSync\Infrastructure\Database\DatabaseReadinessProbe;
use EnrolmentSync\Tests\Support\IntegrationTestCase;

/** The readiness contract: healthy 200, unavailable 503, missing configuration 500. */
final class HealthReadinessTest extends IntegrationTestCase
{
    private string $logFile;
    private string|false $previousLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'healthlog');
        $this->previousLog = ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->previousLog);
        unlink($this->logFile);
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function environment(array $overrides = []): array
    {
        return $overrides + [
            'DB_HOST' => $this->config->host,
            'DB_PORT' => $this->config->port,
            'DB_NAME' => $this->config->name,
            'DB_USER' => $this->config->user,
            'DB_PASSWORD' => $this->config->password,
        ];
    }

    public function testTheProbeIsReadyAgainstAHealthyDatabase(): void
    {
        self::assertTrue((new DatabaseReadinessProbe(new ConnectionFactory(), $this->environment()))->isReady());
    }

    public function testTheProbeIsNotReadyForBadCredentialsOrAnUnreachableServer(): void
    {
        foreach ([['DB_PASSWORD' => 'wrong-password-value-91'], ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '1']] as $overrides) {
            self::assertFalse((new DatabaseReadinessProbe(new ConnectionFactory(), $this->environment($overrides)))->isReady());
        }
    }

    public function testTheProbeRejectsMissingConfiguration(): void
    {
        $this->expectException(ConfigurationException::class);

        (new DatabaseReadinessProbe(new ConnectionFactory(), []))->isReady();
    }

    public function testHealthEndpointIs200WhenHealthy(): void
    {
        $response = (new Composition($this->environment()))->httpKernel()->handle(new Request('GET', '/api/health'));

        self::assertSame(200, $response->status);
        self::assertSame(['status' => 'ok', 'checks' => ['database' => 'ok']], json_decode($response->body, true));
    }

    public function testHealthEndpointIs503WhenTheDatabaseIsUnavailableAndDisclosesNothing(): void
    {
        $response = (new Composition($this->environment(['DB_PASSWORD' => 'wrong-password-value-91', 'DB_HOST' => $this->config->host])))
            ->httpKernel()->handle(new Request('GET', '/api/health'));

        self::assertSame(503, $response->status);
        self::assertSame('database_unavailable', json_decode($response->body, true)['error']['code']);
        self::assertTrue(json_decode($response->body, true)['error']['retryable']);
        foreach (['wrong-password-value-91', $this->config->host, $this->config->user, 'FATAL', 'password'] as $leak) {
            self::assertStringNotContainsString($leak, $response->body);
        }
    }

    public function testHealthEndpointIsASafe500WhenConfigurationIsMissing(): void
    {
        $response = (new Composition([]))->httpKernel()->handle(new Request('GET', '/api/health'));

        self::assertSame(500, $response->status);
        self::assertSame('internal_error', json_decode($response->body, true)['error']['code']);
        self::assertStringNotContainsString('DB_', $response->body);
    }
}
