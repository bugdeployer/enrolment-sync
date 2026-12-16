<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Contract;

use EnrolmentSync\Infrastructure\Database\DatabaseConnectionException;
use EnrolmentSync\Tests\Support\CliRunner;
use EnrolmentSync\Tests\Support\FixtureProcess;
use PHPUnit\Framework\TestCase;

/**
 * Establishes that the requested connect timeout really ends a connection attempt that the server
 * accepted and then stalled. An unreachable address is not evidence of this: inside a container
 * network it can fail at once, whether or not a timeout is configured.
 *
 * The real ConnectionFactory runs in a child process (the watchdog is CliRunner's hard deadline,
 * and the stalling server has its own finite lifetime of 12 seconds, well below it). With the
 * 2-second timeout the attempt must end in roughly two seconds. Without an effective timeout, or
 * with a materially longer one, the client keeps waiting until the fixture closes at about 12
 * seconds, which fails the upper bound. The bounds are deliberately wide and exact durations are
 * not asserted.
 *
 * This test found a real defect: the DSN `connect_timeout` parameter is ignored by pdo_pgsql
 * (the attempt ran about 12 seconds), so the factory now applies PDO::ATTR_TIMEOUT instead.
 */
final class ConnectTimeoutEnforcementTest extends TestCase
{
    private ?FixtureProcess $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
    }

    public function testTheRequestedConnectTimeoutEndsAStalledConnectionAttempt(): void
    {
        $this->server = FixtureProcess::start('stalling-server.php', ['12']);
        $port = $this->server->port();

        $result = (new CliRunner(dirname(__DIR__, 2), 25))->run(
            [PHP_BINARY, 'tests/Fixtures/connect-probe.php'],
            ['PROBE_HOST' => '127.0.0.1', 'PROBE_PORT' => $port, 'PROBE_TIMEOUT' => '2']
        );
        $probe = json_decode($result->stdout, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $result->exitCode, 'the probe process itself must finish normally');
        self::assertContains('ACCEPTED', $this->server->lines(), 'the connection must actually have reached the stalled server');
        self::assertSame(DatabaseConnectionException::class, $probe['outcome']);
        self::assertGreaterThan(1.5, $probe['elapsed'], 'the attempt waited on the stalled server instead of failing at once');
        self::assertLessThan(6.0, $probe['elapsed'], 'the configured 2 second timeout must end the attempt');
        foreach (['stall-password-5521', 'stall_user', 'stall_db', 'pgsql:', 'password='] as $secret) {
            self::assertStringNotContainsString($secret, $probe['text']);
        }
    }
}
