<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * Base class for tests that need the disposable PostgreSQL. Every test starts from a
 * freshly reset public schema, so results do not depend on earlier runs even when the
 * database server stays up between invocations.
 */
abstract class IntegrationTestCase extends TestCase
{
    protected TestDatabaseConfig $config;
    protected TestDatabase $database;

    protected function setUp(): void
    {
        $this->config = TestDatabaseConfig::fromEnvironment(getenv());
        $this->database = TestDatabase::open($this->config);
        $this->database->reset();
    }
}
