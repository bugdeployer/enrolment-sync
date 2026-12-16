<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

/**
 * Creates throwaway databases on the disposable test server, only to test the guard's
 * refusals.
 *
 * Every administrative statement (CREATE, ALTER and DROP) runs through the verified
 * connection to the marked test database that is passed in, which re-verifies database
 * identity, user and markers immediately before each statement. Database names are
 * generated here, and cleanup only ever drops databases this helper created itself.
 */
final class ScratchDatabases
{
    private const PREFIX = 'guard_scratch_';

    /** @var list<string> */
    private array $created = [];

    public function __construct(private readonly TestDatabase $admin, private readonly TestDatabaseConfig $config)
    {
    }

    /** @return list<string> names of the scratch databases that currently exist because of this helper */
    public function names(): array
    {
        return $this->created;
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
        $this->admin->administer(sprintf(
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
        $this->admin->administer(sprintf(
            "ALTER DATABASE %s SET %s = '%s'",
            $this->quote($target->name),
            TestDatabaseGuard::MARKER_KEY,
            TestDatabaseGuard::MARKER_VALUE
        ));
        $this->admin->administer(sprintf(
            "ALTER ROLE %s IN DATABASE %s SET %s = 'conflicting-marker'",
            $this->quote($this->config->user),
            $this->quote($target->name),
            TestDatabaseGuard::MARKER_KEY
        ));

        return $target;
    }

    /**
     * Drops the scratch databases this helper created. A database stays in the list until
     * its DROP has succeeded, so a refused cleanup can be retried.
     *
     * @throws TestDatabaseRefused when the maintenance connection no longer verifies
     */
    public function dropAll(): void
    {
        foreach ($this->created as $index => $name) {
            if (!str_starts_with($name, self::PREFIX)) {
                throw new TestDatabaseRefused('Refusing to drop a database that is not a scratch database.');
            }
            $this->admin->administer('DROP DATABASE IF EXISTS ' . $this->quote($name) . ' WITH (FORCE)');
            unset($this->created[$index]);
        }
        $this->created = array_values($this->created);
    }

    private function create(): TestDatabaseConfig
    {
        $name = self::PREFIX . bin2hex(random_bytes(6));
        $this->admin->administer('CREATE DATABASE ' . $this->quote($name));
        $this->created[] = $name;

        return $this->config->withName($name);
    }

    private function quote(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
