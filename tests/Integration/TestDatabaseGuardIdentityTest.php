<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Integration;

use EnrolmentSync\Tests\Support\IntegrationTestCase;
use EnrolmentSync\Tests\Support\ScratchRoles;
use EnrolmentSync\Tests\Support\TestDatabase;
use EnrolmentSync\Tests\Support\TestDatabaseConfig;
use EnrolmentSync\Tests\Support\TestDatabaseRefused;
use PDO;

/**
 * current_user and session_user are verified independently. The connections here are built with
 * temporary roles so that exactly one identity (or both) is wrong, and each test first
 * establishes the actual identities, then checks that refusal names the intended identity.
 *
 *  - current wrong, session right: connect as the test user, then SET ROLE to a scratch role.
 *  - current right, session wrong: connect as a scratch role that is a member of the test
 *    user, then SET ROLE to the test user.
 *  - both wrong: connect as a scratch role.
 */
final class TestDatabaseGuardIdentityTest extends IntegrationTestCase
{
    private TestDatabase $admin;
    private ScratchRoles $roles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = TestDatabase::open($this->config);
        $this->roles = new ScratchRoles($this->admin, $this->config);
    }

    protected function tearDown(): void
    {
        // Runs after assertion failures too: sessions of scratch roles are terminated and the roles dropped.
        $this->roles->dropAll();
    }

    /** @return array{TestDatabaseConfig, string} role configuration and role name */
    private function role(bool $memberOfTestUser): array
    {
        $role = $this->roles->create($memberOfTestUser);

        return [$role, $role->user];
    }

    private function createSentinel(PDO $pdo, int $value): void
    {
        $pdo->exec('CREATE TABLE identity_sentinel (id int)');
        $pdo->exec('INSERT INTO identity_sentinel VALUES (' . $value . ')');
    }

    private function assertSentinelIntact(int $value): void
    {
        $pdo = $this->database->pdo();
        self::assertTrue((bool) $pdo->query("SELECT to_regclass('public.identity_sentinel') IS NOT NULL")->fetchColumn());
        self::assertSame([$value], array_map('intval', $pdo->query('SELECT id FROM identity_sentinel')->fetchAll(PDO::FETCH_COLUMN)));
    }

    // --- accepted -------------------------------------------------------------------------

    public function testCorrectCurrentAndSessionUserAreAccepted(): void
    {
        $pdo = $this->roles->connect($this->config);
        self::assertSame(['current' => $this->config->user, 'session' => $this->config->user], ScratchRoles::identities($pdo));

        $database = TestDatabase::adopt($pdo, $this->config);

        self::assertInstanceOf(TestDatabase::class, $database);
    }

    // --- refused, one identity at a time ----------------------------------------------------

    public function testWrongCurrentUserWithCorrectSessionUserIsRefused(): void
    {
        [, $role] = $this->role(false);
        $pdo = $this->roles->connect($this->config);
        $pdo->exec('SET ROLE ' . '"' . $role . '"');
        self::assertSame(['current' => $role, 'session' => $this->config->user], ScratchRoles::identities($pdo), 'precondition');

        $this->expectException(TestDatabaseRefused::class);
        $this->expectExceptionMessage('The current database user is unexpected.');

        TestDatabase::adopt($pdo, $this->config);
    }

    public function testCorrectCurrentUserWithWrongSessionUserIsRefused(): void
    {
        [$roleConfig] = $this->role(true);
        $pdo = $this->roles->connect($roleConfig);
        $pdo->exec('SET ROLE "' . $this->config->user . '"');
        self::assertSame(['current' => $this->config->user, 'session' => $roleConfig->user], ScratchRoles::identities($pdo), 'precondition');

        $this->expectException(TestDatabaseRefused::class);
        $this->expectExceptionMessage('The session database user is unexpected.');

        TestDatabase::adopt($pdo, $this->config);
    }

    public function testBothIdentitiesWrongIsRefused(): void
    {
        [$roleConfig] = $this->role(false);
        $pdo = $this->roles->connect($roleConfig);
        self::assertSame(['current' => $roleConfig->user, 'session' => $roleConfig->user], ScratchRoles::identities($pdo), 'precondition');

        $this->expectException(TestDatabaseRefused::class);
        $this->expectExceptionMessage('The current database user is unexpected.');

        TestDatabase::adopt($pdo, $this->config);
    }

    // --- destructive operations are refused after an identity changes, data survives -------

    public function testResetIsRefusedAfterTheCurrentUserChangesAndTheSentinelSurvives(): void
    {
        [, $role] = $this->role(false);
        $database = TestDatabase::adopt($this->roles->connect($this->config), $this->config);
        $this->createSentinel($database->pdo(), 7);
        $database->pdo()->exec('SET ROLE "' . $role . '"');
        self::assertSame(['current' => $role, 'session' => $this->config->user], ScratchRoles::identities($database->pdo()), 'precondition');

        try {
            $database->reset();
            self::fail('Reset must be refused when the current user is wrong.');
        } catch (TestDatabaseRefused $e) {
            self::assertSame('The current database user is unexpected.', $e->getMessage());
        }

        $this->assertSentinelIntact(7);
    }

    public function testResetIsRefusedAfterTheSessionUserChangesAndTheSentinelSurvives(): void
    {
        [$roleConfig] = $this->role(true);
        $database = TestDatabase::adopt($this->roles->connect($this->config), $this->config);
        $this->createSentinel($database->pdo(), 7);
        // Become the scratch role as the session user, then SET ROLE back to the test user.
        $database->pdo()->exec('SET SESSION AUTHORIZATION "' . $roleConfig->user . '"');
        $database->pdo()->exec('SET ROLE "' . $this->config->user . '"');
        self::assertSame(['current' => $this->config->user, 'session' => $roleConfig->user], ScratchRoles::identities($database->pdo()), 'precondition');

        try {
            $database->reset();
            self::fail('Reset must be refused when the session user is wrong.');
        } catch (TestDatabaseRefused $e) {
            self::assertSame('The session database user is unexpected.', $e->getMessage());
        }

        $this->assertSentinelIntact(7);
    }

    // --- scratch role administration is itself guarded and cleaned up ---------------------

    public function testScratchRolesAreDroppedByCleanup(): void
    {
        [$roleConfig] = $this->role(false);
        $this->roles->connect($roleConfig);
        $exists = fn (): bool => (bool) $this->database->pdo()
            ->query("SELECT count(*) FROM pg_roles WHERE rolname = '" . $roleConfig->user . "'")->fetchColumn();
        self::assertTrue($exists());

        $this->roles->dropAll();

        self::assertFalse($exists());
        self::assertSame([], $this->roles->names());
    }
}
