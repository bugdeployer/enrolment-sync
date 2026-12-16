<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Infrastructure\Database\ConnectionFactory;
use PDO;

/**
 * Creates throwaway databases on the disposable test server, only to test the guard's
 * refusals. It first requires the configured test database to pass the guard, so it
 * can never act on a server that is not the disposable one, and it only ever drops
 * databases it created itself.
 */
final class ScratchDatabases
{
    private const PREFIX = 'guard_scratch_';

    /** @var list<string> */
    private array $created = [];
    private PDO $maintenance;

    public function __construct(private readonly TestDatabaseConfig $config)
    {
        TestDatabase::open($config);
        $this->maintenance = (new ConnectionFactory())->connect($config->withName('postgres')->toSettings(), 5, 30000);
    }

    /** A database with no marker at all. */
    public function unmarked(): TestDatabaseConfig
    {
        return $this->create();
    }

    /** A database whose persisted marker has the wrong value. */
    public function wrongMarker(): TestDatabaseConfig
    {
        $target = $this->create();
        $this->maintenance->exec(sprintf(
            "ALTER DATABASE %s SET %s = 'wrong-marker'",
            $this->quote($target->name),
            TestDatabaseGuard::MARKER_KEY
        ));

        return $target;
    }

    /** A correct database-level marker plus a conflicting role-in-database marker. */
    public function ambiguousMarker(): TestDatabaseConfig
    {
        $target = $this->create();
        $this->maintenance->exec(sprintf(
            "ALTER DATABASE %s SET %s = '%s'",
            $this->quote($target->name),
            TestDatabaseGuard::MARKER_KEY,
            TestDatabaseGuard::MARKER_VALUE
        ));
        $this->maintenance->exec(sprintf(
            "ALTER ROLE %s IN DATABASE %s SET %s = 'conflicting-marker'",
            $this->quote($this->config->user),
            $this->quote($target->name),
            TestDatabaseGuard::MARKER_KEY
        ));

        return $target;
    }

    public function dropAll(): void
    {
        foreach ($this->created as $name) {
            $this->maintenance->exec('DROP DATABASE IF EXISTS ' . $this->quote($name) . ' WITH (FORCE)');
        }
        $this->created = [];
    }

    private function create(): TestDatabaseConfig
    {
        $name = self::PREFIX . bin2hex(random_bytes(6));
        $this->maintenance->exec('CREATE DATABASE ' . $this->quote($name));
        $this->created[] = $name;

        return $this->config->withName($name);
    }

    private function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
