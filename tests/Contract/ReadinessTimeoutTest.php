<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Contract;

use EnrolmentSync\Tests\Support\CliRunner;
use EnrolmentSync\Tests\Support\FixtureProcess;
use PHPUnit\Framework\TestCase;

/**
 * The approved readiness configuration: a 2 second connect timeout and a 2 second statement
 * timeout. These are different mechanisms and neither is a wall-clock guarantee:
 *  - connect_timeout bounds establishing the connection (verified against a server that accepts and stalls);
 *  - statement_timeout bounds one statement on a live connection (verified by observing the session
 *    initialisation the probe sends; genuine PostgreSQL enforcement of the setting is covered in
 *    ConnectionFactoryTest);
 *  - a transport that stalls after the connection is established, or the total HTTP request time,
 *    is not bounded by either and is not claimed here.
 * The probe runs in a child process; CliRunner's deadline and the fixtures' finite lifetimes are the watchdogs.
 */
final class ReadinessTimeoutTest extends TestCase
{
    private ?FixtureProcess $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    /**
     * @return array{ready: bool, elapsed: float}
     */
    private function probe(string $port): array
    {
        $result = (new CliRunner(dirname(__DIR__, 2), 25))->run(
            [PHP_BINARY, 'tests/Fixtures/readiness-probe.php'],
            ['DB_HOST' => '127.0.0.1', 'DB_PORT' => $port, 'DB_NAME' => 'stall_db', 'DB_USER' => 'stall_user', 'DB_PASSWORD' => 'stall-password-5521']
        );
        self::assertSame(0, $result->exitCode, 'the probe process itself must finish normally');
        self::assertSame('', $result->stderr);
        foreach (['stall-password-5521', 'stall_user', 'stall_db', 'SECRET-driver-message-8f3a'] as $secret) {
            self::assertStringNotContainsString($secret, $result->stdout);
        }

        return json_decode($result->stdout, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testReadinessUsesATwoSecondConnectTimeout(): void
    {
        $this->server = FixtureProcess::start('stalling-server.php', ['12']);

        $probe = $this->probe($this->server->port());

        self::assertContains('ACCEPTED', $this->server->lines(), 'the connection must actually have reached the stalled server');
        self::assertFalse($probe['ready']);
        self::assertGreaterThan(1.5, $probe['elapsed'], 'the probe waited on the stalled server instead of failing at once');
        // The factory's own default is 5 seconds; a materially larger value would also fail this bound.
        self::assertLessThan(4.0, $probe['elapsed'], 'readiness must use its own 2 second connect timeout');
    }

    public function testReadinessInitialisesTheSessionWithATwoSecondStatementTimeout(): void
    {
        $this->server = FixtureProcess::start('recording-postgres.php');

        $probe = $this->probe($this->server->port());
        $queries = array_values(array_filter($this->server->lines(), static fn (string $line): bool => str_starts_with($line, 'QUERY: ')));

        self::assertSame(["QUERY: SET TIME ZONE 'UTC'; SET statement_timeout = 2000"], $queries);
        self::assertFalse($probe['ready'], 'the fixture rejects the prepared SELECT, which must be a safe "not ready"');
    }
}
