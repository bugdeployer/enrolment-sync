<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Infrastructure\Config\DatabaseSettings;
use EnrolmentSync\Infrastructure\Database\ConnectionFactory;
use EnrolmentSync\Infrastructure\Database\DatabaseConnectionException;
use EnrolmentSync\Tests\Support\IntegrationTestCase;
use PDO;
use PDOException;

final class ConnectionFactoryTest extends IntegrationTestCase
{
    private function factory(): ConnectionFactory
    {
        return new ConnectionFactory();
    }

    /** @param array<string, string> $overrides */
    private function settings(array $overrides = []): DatabaseSettings
    {
        return DatabaseSettings::fromEnvironment($overrides + [
            'DB_HOST' => $this->config->host,
            'DB_PORT' => $this->config->port,
            'DB_NAME' => $this->config->name,
            'DB_USER' => $this->config->user,
            'DB_PASSWORD' => $this->config->password,
        ]);
    }

    public function testSessionsAreUtc(): void
    {
        $pdo = $this->factory()->connect($this->settings());

        self::assertSame('UTC', $pdo->query('SHOW TIME ZONE')->fetchColumn());
        self::assertSame(
            '2025-12-31 11:00:00+00',
            $pdo->query("SELECT '2026-01-01 00:00:00+13'::timestamptz::text")->fetchColumn()
        );
    }

    public function testConnectionsUseExceptionsAndAreNotPersistent(): void
    {
        $pdo = $this->factory()->connect($this->settings());

        self::assertSame(PDO::ERRMODE_EXCEPTION, $pdo->getAttribute(PDO::ATTR_ERRMODE));
        self::assertFalse((bool) $pdo->getAttribute(PDO::ATTR_PERSISTENT));
        $this->expectException(PDOException::class);

        $pdo->query('SELECT * FROM table_that_does_not_exist');
    }

    public function testEachCallOpensAnIndependentBackendConnection(): void
    {
        $first = $this->factory()->connect($this->settings());
        $second = $this->factory()->connect($this->settings());

        self::assertNotSame(
            $first->query('SELECT pg_backend_pid()')->fetchColumn(),
            $second->query('SELECT pg_backend_pid()')->fetchColumn()
        );
    }

    public function testTransactionsAreIsolatedBetweenConnections(): void
    {
        $writer = $this->factory()->connect($this->settings());
        $reader = $this->factory()->connect($this->settings());

        $writer->beginTransaction();
        $writer->exec('CREATE TABLE isolation_probe (id int)');
        $writer->exec('INSERT INTO isolation_probe VALUES (1)');
        self::assertNull($reader->query("SELECT to_regclass('public.isolation_probe')")->fetchColumn() ?: null, 'uncommitted work is invisible');

        $writer->commit();

        self::assertSame(1, (int) $reader->query('SELECT count(*) FROM isolation_probe')->fetchColumn());
    }

    public function testAStatementTimeoutIsAppliedWhenRequested(): void
    {
        $pdo = $this->factory()->connect($this->settings(), 5, 150);
        $started = microtime(true);

        try {
            $pdo->query('SELECT pg_sleep(5)');
            self::fail('The statement should have been cancelled.');
        } catch (PDOException $e) {
            self::assertSame('57014', $e->errorInfo[0]);
        }

        self::assertLessThan(3.0, microtime(true) - $started);
        self::assertSame('0', $this->factory()->connect($this->settings())->query('SHOW statement_timeout')->fetchColumn());
    }

    public function testAWrongPasswordIsAGenericFailureWithoutDisclosure(): void
    {
        try {
            $this->factory()->connect($this->settings(['DB_PASSWORD' => 'wrong-password-value-91']));
            self::fail('The connection should have been refused.');
        } catch (DatabaseConnectionException $e) {
            // PDO maps libpq connection failures (including authentication) to a generic SQLSTATE.
            self::assertMatchesRegularExpression('/^[0-9A-Z]{5}$/', (string) $e->sqlState());
            $this->assertNoDisclosure($e);
        }
    }

    public function testAClosedPortIsAGenericFailureWithoutDisclosure(): void
    {
        try {
            $this->factory()->connect($this->settings(['DB_HOST' => '127.0.0.1', 'DB_PORT' => '1']), 2);
            self::fail('The connection should have failed.');
        } catch (DatabaseConnectionException $e) {
            $this->assertNoDisclosure($e);
        }
    }

    public function testAnUnknownHostIsAGenericFailureWithoutDisclosure(): void
    {
        try {
            $this->factory()->connect($this->settings(['DB_HOST' => 'no-such-host.invalid']), 2);
            self::fail('The connection should have failed.');
        } catch (DatabaseConnectionException $e) {
            $this->assertNoDisclosure($e);
        }
    }

    public function testAnUnreachableAddressIsAGenericFailureWithoutDisclosure(): void
    {
        // This is safe-failure coverage only. Inside a container network the failure can be immediate
        // (no route), so it says nothing about timeout enforcement; that is ConnectTimeoutEnforcementTest.
        try {
            $this->factory()->connect($this->settings(['DB_HOST' => '10.255.255.1']), 2);
            self::fail('The connection should have failed.');
        } catch (DatabaseConnectionException $e) {
            $this->assertNoDisclosure($e);
        }
    }

    private function assertNoDisclosure(DatabaseConnectionException $e): void
    {
        $text = (string) $e;

        self::assertSame('The database connection could not be established.', $e->getMessage());
        self::assertNull($e->getPrevious(), 'the driver exception is not chained');
        foreach (['wrong-password-value-91', $this->config->password, 'password=', 'host=', 'pgsql:', 'no-such-host'] as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
    }
}
