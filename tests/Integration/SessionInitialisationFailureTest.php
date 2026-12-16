<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Infrastructure\Config\DatabaseSettings;
use EnrolmentSync\Infrastructure\Database\ConnectionFactory;
use EnrolmentSync\Infrastructure\Database\DatabaseConnectionException;
use PHPUnit\Framework\TestCase;

/**
 * A server that accepts the connection but fails the session-initialisation statement
 * with a distinctive message (tests/Fixtures/fake-postgres.php): the failure must be
 * mapped to the generic exception without disclosing the driver text.
 */
final class SessionInitialisationFailureTest extends TestCase
{
    /** @var resource|null */
    private $process = null;

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }

    public function testASessionInitialisationFailureIsMappedSafely(): void
    {
        $this->process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/fake-postgres.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        $read = [$pipes[1]];
        $write = $except = null;
        self::assertSame(1, stream_select($read, $write, $except, 10), 'the fake server must announce its port');
        $port = trim((string) fgets($pipes[1]));
        self::assertMatchesRegularExpression('/^\d+$/', $port);

        $settings = DatabaseSettings::fromEnvironment([
            'DB_HOST' => '127.0.0.1', 'DB_PORT' => $port, 'DB_NAME' => 'fake_db',
            'DB_USER' => 'fake_user', 'DB_PASSWORD' => 'fake-password-4471',
        ]);

        try {
            (new ConnectionFactory())->connect($settings, 5);
            self::fail('Session initialisation should have failed.');
        } catch (DatabaseConnectionException $e) {
            self::assertSame('XX000', $e->sqlState());
            self::assertSame('The database connection could not be established.', $e->getMessage());
            foreach (['SECRET-driver-message-8f3a', 'fake-password-4471', 'fake_user', 'fake_db'] as $leak) {
                self::assertStringNotContainsString($leak, (string) $e);
            }
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
        }
    }
}
