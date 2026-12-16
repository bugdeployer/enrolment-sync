<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Database;

use EnrolmentSync\Infrastructure\Config\DatabaseSettings;
use EnrolmentSync\Infrastructure\Database\ConnectionFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Timeout parameters are validated before any connection is attempted. */
final class ConnectionFactoryArgumentsTest extends TestCase
{
    #[DataProvider('invalidTimeouts')]
    public function testRejectsInvalidTimeouts(int $connectTimeout, ?int $statementTimeout): void
    {
        $settings = DatabaseSettings::fromEnvironment(
            ['DB_HOST' => 'unused.invalid', 'DB_PORT' => '5432', 'DB_NAME' => 'n', 'DB_USER' => 'u', 'DB_PASSWORD' => 'p']
        );

        $this->expectException(InvalidArgumentException::class);

        (new ConnectionFactory())->connect($settings, $connectTimeout, $statementTimeout);
    }

    /** @return iterable<string, array{int, ?int}> */
    public static function invalidTimeouts(): iterable
    {
        yield 'zero connect timeout' => [0, null];
        yield 'negative connect timeout' => [-1, null];
        yield 'too large connect timeout' => [61, null];
        yield 'zero statement timeout' => [5, 0];
        yield 'negative statement timeout' => [5, -5];
        yield 'too large statement timeout' => [5, 3_600_001];
    }
}
