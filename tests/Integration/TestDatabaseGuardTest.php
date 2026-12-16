<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Infrastructure\Database\ConnectionFactory;
use EnrolmentSync\Tests\Support\IntegrationTestCase;
use EnrolmentSync\Tests\Support\ScratchDatabases;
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

    protected function setUp(): void
    {
        parent::setUp();
        $this->scratch = new ScratchDatabases($this->config);
    }

    protected function tearDown(): void
    {
        $this->scratch->dropAll();
    }

    private function raw(?TestDatabaseConfig $config = null): PDO
    {
        return (new ConnectionFactory())->connect(($config ?? $this->config)->toSettings(), 5, 30000);
    }

    private function sentinelExists(PDO $pdo): bool
    {
        return (bool) $pdo->query("SELECT to_regclass('public.guard_sentinel') IS NOT NULL")->fetchColumn();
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

        $this->addToAssertionCount(1);
    }

    // --- refusals ------------------------------------------------------------------------

    public function testWrongConnectedDatabaseIdentityIsRefused(): void
    {
        $this->expectException(TestDatabaseRefused::class);

        TestDatabase::adopt($this->raw(), $this->config->withName('some_other_database'));
    }

    public function testWrongConnectedUserIsRefused(): void
    {
        $this->expectException(TestDatabaseRefused::class);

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
        $pdo->exec('CREATE TABLE guard_sentinel (id int)');
        $pdo->exec('INSERT INTO guard_sentinel VALUES (1)');
        // The attack: make the session claim the expected marker.
        $pdo->exec(sprintf("SET %s = '%s'", TestDatabaseGuard::MARKER_KEY, TestDatabaseGuard::MARKER_VALUE));

        try {
            TestDatabase::adopt($pdo, $unmarked);
            self::fail('The guard must not be satisfied by a session-level marker.');
        } catch (TestDatabaseRefused $e) {
            self::assertStringContainsString('no persisted test marker', $e->getMessage());
        }

        self::assertTrue($this->sentinelExists($this->raw($unmarked)), 'sentinel data must be intact');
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
        $this->database->pdo()->exec('SELECT pg_terminate_backend(' . $victimPid . ')');
        usleep(200_000);

        $this->expectException(TestDatabaseRefused::class);
        $this->expectExceptionMessage('could not be verified');

        TestDatabase::adopt($victim, $this->config);
    }

    // --- destructive operations are re-verified and refused without effect -----------------

    public function testResetIsRefusedWhenTheMarkerChangesAfterAdoptionAndLeavesDataIntact(): void
    {
        $database = TestDatabase::adopt($this->raw(), $this->config);
        $database->pdo()->exec('CREATE TABLE guard_sentinel (id int)');
        $database->pdo()->exec('INSERT INTO guard_sentinel VALUES (1)');
        // After adoption the same connection's session marker is tampered with.
        $database->pdo()->exec(sprintf("SET %s = 'tampered'", TestDatabaseGuard::MARKER_KEY));

        try {
            $database->reset();
            self::fail('Reset must be refused after re-verification fails.');
        } catch (TestDatabaseRefused) {
            // expected
        }

        $other = $this->database->pdo();
        self::assertTrue($this->sentinelExists($other));
        self::assertSame(1, (int) $other->query('SELECT count(*) FROM guard_sentinel')->fetchColumn());
    }

    public function testResetRemovesObjectsFromTheVerifiedTestDatabase(): void
    {
        $this->database->pdo()->exec('CREATE TABLE guard_sentinel (id int)');

        $this->database->reset();

        self::assertFalse($this->sentinelExists($this->database->pdo()));
    }
}
