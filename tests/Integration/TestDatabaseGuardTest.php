<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Infrastructure\Database\ConnectionFactory;
use EnrolmentSync\Tests\Support\IntegrationTestCase;
use EnrolmentSync\Tests\Support\ScratchDatabases;
use EnrolmentSync\Tests\Support\ScratchRoles;
use EnrolmentSync\Tests\Support\TestDatabase;
use EnrolmentSync\Tests\Support\TestDatabaseConfig;
use EnrolmentSync\Tests\Support\TestDatabaseGuard;
use EnrolmentSync\Tests\Support\TestDatabaseRefused;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The guard must refuse everything that is not verifiably the disposable test database.
 * All negative cases run only inside the disposable test server, using scratch databases.
 */
final class TestDatabaseGuardTest extends IntegrationTestCase
{
    private ScratchDatabases $scratch;
    private TestDatabase $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // The scratch helper administers other databases only through this verified connection.
        $this->admin = TestDatabase::open($this->config);
        $this->scratch = new ScratchDatabases($this->admin, $this->config);
    }

    protected function tearDown(): void
    {
        $this->scratch->dropAll();
    }

    private function raw(?TestDatabaseConfig $config = null): PDO
    {
        return (new ConnectionFactory())->connect(($config ?? $this->config)->toSettings(), 5, 30000);
    }

    private function createSentinel(PDO $pdo, int $value): void
    {
        $pdo->exec('CREATE TABLE guard_sentinel (id int)');
        $pdo->exec('INSERT INTO guard_sentinel VALUES (' . $value . ')');
    }

    /** The sentinel table exists and still holds exactly its one row, with its original value. */
    private function assertSentinelIntact(PDO $pdo, int $value): void
    {
        self::assertTrue(
            (bool) $pdo->query("SELECT to_regclass('public.guard_sentinel') IS NOT NULL")->fetchColumn(),
            'the sentinel table must still exist'
        );
        self::assertSame(
            [$value],
            array_map('intval', $pdo->query('SELECT id FROM guard_sentinel')->fetchAll(PDO::FETCH_COLUMN)),
            'the sentinel row must be unchanged'
        );
    }

    private function databaseExists(string $name): bool
    {
        $statement = $this->database->pdo()->prepare('SELECT count(*) FROM pg_database WHERE datname = :name');
        $statement->execute(['name' => $name]);

        return (int) $statement->fetchColumn() === 1;
    }

    // --- configuration -------------------------------------------------------------------

    /** @param array<string, string> $environment */
    #[DataProvider('incompleteConfigurations')]
    public function testMissingOrEmptyConfigurationIsRefused(array $environment): void
    {
        $this->expectException(TestDatabaseRefused::class);

        TestDatabaseConfig::fromEnvironment($environment);
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function incompleteConfigurations(): iterable
    {
        $complete = [
            'TEST_DB_HOST' => 'h', 'TEST_DB_PORT' => '5432', 'TEST_DB_NAME' => 'n',
            'TEST_DB_USER' => 'u', 'TEST_DB_PASSWORD' => 'p',
        ];
        foreach (array_keys($complete) as $variable) {
            $missing = $complete;
            unset($missing[$variable]);
            $empty = [$variable => ''] + $complete;

            yield $variable . ' missing' => [$missing];
            yield $variable . ' empty' => [$empty];
        }
        yield 'application DB_* settings are never a fallback' => [[
            'DB_HOST' => 'h', 'DB_PORT' => '5432', 'DB_NAME' => 'n', 'DB_USER' => 'u', 'DB_PASSWORD' => 'p',
        ]];
    }

    // --- the accepted case ---------------------------------------------------------------

    public function testTheMarkedTestDatabaseIsAccepted(): void
    {
        $database = TestDatabase::open($this->config);
        $database->reset();

        self::assertSame(
            ['current' => $this->config->user, 'session' => $this->config->user],
            ScratchRoles::identities($database->pdo()),
            'the accepted connection has the expected identities'
        );
    }

    // --- refusals ------------------------------------------------------------------------

    public function testWrongConnectedDatabaseIdentityIsRefused(): void
    {
        $this->expectException(TestDatabaseRefused::class);
        $this->expectExceptionMessage('Connected to an unexpected database.');

        TestDatabase::adopt($this->raw(), $this->config->withName('some_other_database'));
    }

    public function testWrongConnectedUserIsRefused(): void
    {
        $this->expectException(TestDatabaseRefused::class);
        $this->expectExceptionMessage('The current database user is unexpected.');

        TestDatabase::adopt($this->raw(), $this->config->withUser('some_other_user'));
    }

    public function testAMissingMarkerIsRefused(): void
    {
        $this->expectException(TestDatabaseRefused::class);
        $this->expectExceptionMessage('no persisted test marker');

        TestDatabase::open($this->scratch->unmarked());
    }

    public function testAnIncorrectMarkerIsRefused(): void
    {
        $this->expectException(TestDatabaseRefused::class);
        $this->expectExceptionMessage('incorrect');

        TestDatabase::open($this->scratch->wrongMarker());
    }

    public function testAnAmbiguousMarkerIsRefused(): void
    {
        $this->expectException(TestDatabaseRefused::class);
        $this->expectExceptionMessage('ambiguous');

        TestDatabase::open($this->scratch->ambiguousMarker());
    }

    public function testASessionMarkerCannotMakeAnUnmarkedDatabaseAcceptable(): void
    {
        $unmarked = $this->scratch->unmarked();
        $pdo = $this->raw($unmarked);
        $this->createSentinel($pdo, 7);
        // The attack: make the session claim the expected marker.
        $pdo->exec(sprintf("SET %s = '%s'", TestDatabaseGuard::MARKER_KEY, TestDatabaseGuard::MARKER_VALUE));

        try {
            TestDatabase::adopt($pdo, $unmarked);
            self::fail('The guard must not be satisfied by a session-level marker.');
        } catch (TestDatabaseRefused $e) {
            self::assertStringContainsString('no persisted test marker', $e->getMessage());
        }

        $this->assertSentinelIntact($this->raw($unmarked), 7);
    }

    public function testAConflictingSessionMarkerIsRefused(): void
    {
        $pdo = $this->raw();
        $pdo->exec(sprintf("SET %s = 'conflicting'", TestDatabaseGuard::MARKER_KEY));

        $this->expectException(TestDatabaseRefused::class);
        $this->expectExceptionMessage('session test marker differs');

        TestDatabase::adopt($pdo, $this->config);
    }

    public function testAVerificationErrorFailsClosed(): void
    {
        $victim = $this->raw();
        $victimPid = (int) $victim->query('SELECT pg_backend_pid()')->fetchColumn();
        // Precondition: the victim's backend really was terminated, so refusal below is caused by the failed query.
        self::assertTrue((bool) $this->database->pdo()->query('SELECT pg_terminate_backend(' . $victimPid . ')')->fetchColumn());
        usleep(200_000);

        $this->expectException(TestDatabaseRefused::class);
        $this->expectExceptionMessage('could not be verified');

        TestDatabase::adopt($victim, $this->config);
    }

    // --- destructive operations are re-verified and refused without effect -----------------

    public function testResetIsRefusedWhenTheMarkerChangesAfterAdoptionAndLeavesDataIntact(): void
    {
        $database = TestDatabase::adopt($this->raw(), $this->config);
        $this->createSentinel($database->pdo(), 7);
        // After adoption the same connection's session marker is tampered with.
        $database->pdo()->exec(sprintf("SET %s = 'tampered'", TestDatabaseGuard::MARKER_KEY));

        try {
            $database->reset();
            self::fail('Reset must be refused after re-verification fails.');
        } catch (TestDatabaseRefused $e) {
            self::assertSame('The session test marker differs from the persisted marker.', $e->getMessage());
        }

        $this->assertSentinelIntact($this->database->pdo(), 7);
    }

    public function testResetRemovesObjectsFromTheVerifiedTestDatabase(): void
    {
        $this->database->pdo()->exec('CREATE TABLE guard_sentinel (id int)');

        $this->database->reset();

        self::assertFalse((bool) $this->database->pdo()->query("SELECT to_regclass('public.guard_sentinel') IS NOT NULL")->fetchColumn());
    }

    // --- scratch database administration goes through a verified connection ---------------

    public function testScratchAdministrationIsRefusedOnceTheMaintenanceConnectionNoLongerVerifies(): void
    {
        $unmarked = $this->scratch->unmarked();
        $this->createSentinel($this->raw($unmarked), 7);
        $this->admin->pdo()->exec(sprintf("SET %s = 'tampered'", TestDatabaseGuard::MARKER_KEY));

        try {
            // Destructive cleanup is refused ...
            try {
                $this->scratch->dropAll();
                self::fail('Cleanup must be refused on a connection that no longer verifies.');
            } catch (TestDatabaseRefused) {
                // expected
            }
            // ... and so is creating another database; nothing is recorded for it.
            try {
                $this->scratch->unmarked();
                self::fail('Creation must be refused on a connection that no longer verifies.');
            } catch (TestDatabaseRefused) {
                // expected
            }

            // The scratch database and its sentinel row survived the refused cleanup.
            self::assertSame([$unmarked->name], $this->scratch->names());
            self::assertTrue($this->databaseExists($unmarked->name));
            $this->assertSentinelIntact($this->raw($unmarked), 7);
        } finally {
            $this->admin->pdo()->exec('RESET ' . TestDatabaseGuard::MARKER_KEY);
        }

        // Once the connection verifies again, cleanup succeeds through it.
        $this->scratch->dropAll();

        self::assertSame([], $this->scratch->names());
        self::assertFalse($this->databaseExists($unmarked->name));
    }

    public function testCleanupDropsOnlyDatabasesTheHelperCreated(): void
    {
        $foreign = 'guard_scratch_foreign_' . bin2hex(random_bytes(4));
        $this->admin->administer('CREATE DATABASE "' . $foreign . '"');
        $this->scratch->unmarked();

        try {
            $this->scratch->dropAll();

            self::assertTrue($this->databaseExists($foreign), 'a database the helper did not create is never dropped');
        } finally {
            $this->admin->administer('DROP DATABASE IF EXISTS "' . $foreign . '" WITH (FORCE)');
        }
    }

    public function testNormalCleanupRemovesTheScratchDatabases(): void
    {
        $names = [$this->scratch->unmarked()->name, $this->scratch->wrongMarker()->name, $this->scratch->ambiguousMarker()->name];
        foreach ($names as $name) {
            self::assertTrue($this->databaseExists($name));
        }

        $this->scratch->dropAll();

        foreach ($names as $name) {
            self::assertFalse($this->databaseExists($name));
        }
    }
}
