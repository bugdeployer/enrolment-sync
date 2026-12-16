<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use PDO;
use Throwable;

/**
 * Fail-closed check that a connection really is to the disposable test database.
 *
 * It never trusts names or environment labels alone. On the very connection that
 * will run destructive statements it verifies, in this order:
 *  1. the connected database and the current and session users equal the expected ones;
 *  2. the marker is persisted at database level in pg_db_role_setting (a session-level
 *     SET cannot create or shadow that catalog entry), exactly once, with the expected
 *     value, and not additionally overridden for any role in that database;
 *  3. the marker the session currently sees equals the persisted one, so a session-level
 *     override with a conflicting value is rejected.
 * A session-level override whose value equals a valid persisted marker is not detected and
 * need not be: it changes nothing, because step 2 independently refuses any database that
 * has no valid persisted marker, so a session setting can never make an unmarked database
 * acceptable. Any mismatch, ambiguity or error while verifying is a refusal.
 */
final class TestDatabaseGuard
{
    public const MARKER_KEY = 'app.test_database_marker';
    public const MARKER_VALUE = 'enrolment-sync-disposable-test-database';

    /**
     * @throws TestDatabaseRefused
     */
    public function assertDisposable(PDO $pdo, TestDatabaseConfig $expected): void
    {
        try {
            $this->verify($pdo, $expected);
        } catch (TestDatabaseRefused $e) {
            throw $e;
        } catch (Throwable) {
            // Fail closed: whatever went wrong, the database is not verified.
            throw new TestDatabaseRefused('The test database could not be verified; refusing destructive operations.');
        }
    }

    private function verify(PDO $pdo, TestDatabaseConfig $expected): void
    {
        $identity = $pdo->query(
            "SELECT current_database() AS db, current_user AS cu, session_user AS su, current_setting('"
            . self::MARKER_KEY . "', true) AS session_marker"
        )->fetch(PDO::FETCH_ASSOC);

        if (!is_array($identity)) {
            throw new TestDatabaseRefused('The connected database identity could not be read.');
        }
        if ($identity['db'] !== $expected->name) {
            throw new TestDatabaseRefused('Connected to an unexpected database.');
        }
        if ($identity['cu'] !== $expected->user) {
            throw new TestDatabaseRefused('The current database user is unexpected.');
        }
        if ($identity['su'] !== $expected->user) {
            throw new TestDatabaseRefused('The session database user is unexpected.');
        }

        $entries = $pdo->query(
            'SELECT s.setrole AS setrole, c AS entry FROM pg_db_role_setting s, unnest(s.setconfig) AS c'
            . ' WHERE s.setdatabase = (SELECT oid FROM pg_database WHERE datname = current_database())'
        )->fetchAll(PDO::FETCH_ASSOC);

        $persisted = [];
        foreach ($entries as $row) {
            [$key, $value] = array_pad(explode('=', (string) $row['entry'], 2), 2, null);
            if (strtolower((string) $key) === self::MARKER_KEY) {
                $persisted[] = ['role' => (string) $row['setrole'], 'value' => $value];
            }
        }

        if ($persisted === []) {
            throw new TestDatabaseRefused('The database has no persisted test marker.');
        }
        if (count($persisted) !== 1 || $persisted[0]['role'] !== '0') {
            throw new TestDatabaseRefused('The persisted test marker is ambiguous.');
        }
        if ($persisted[0]['value'] !== self::MARKER_VALUE) {
            throw new TestDatabaseRefused('The persisted test marker is incorrect.');
        }
        if ($identity['session_marker'] !== $persisted[0]['value']) {
            throw new TestDatabaseRefused('The session test marker differs from the persisted marker.');
        }
    }
}
