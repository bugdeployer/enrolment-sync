<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Contract;

use PHPUnit\Framework\TestCase;

/**
 * Properties of the Compose `test` runner that keep application secrets out of reach.
 * They only apply inside the runner, where DB_* is deliberately set to the TEST_DB_* values.
 */
final class TestRunnerIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        if (getenv('TEST_DB_HOST') === false || getenv('DB_HOST') !== getenv('TEST_DB_HOST')) {
            self::markTestSkipped('Not running inside the isolated Compose test runner.');
        }
    }

    public function testTheRunnerHoldsOnlyTestDatabaseCredentials(): void
    {
        foreach (['HOST', 'PORT', 'NAME', 'USER', 'PASSWORD'] as $part) {
            self::assertSame(getenv('TEST_DB_' . $part), getenv('DB_' . $part), 'DB_' . $part);
        }
    }

    public function testNoLocalSecretFilesAreVisibleInTheProjectRoot(): void
    {
        $root = dirname(__DIR__, 2);

        self::assertSame([], glob($root . '/.env*') ?: [], 'no .env file may be mounted into the runner');
        self::assertFileDoesNotExist($root . '/docker-compose.yml');
        self::assertDirectoryDoesNotExist($root . '/.git');
    }
}
