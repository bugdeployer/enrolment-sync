<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Infrastructure\Database\ConnectionFactory;
use PDO;

/**
 * The only route to destructive statements in tests. A connection is verified by
 * the guard when it is adopted and again immediately before every destructive
 * operation, inside the same transaction, on the same connection.
 */
final class TestDatabase
{
    private function __construct(
        private readonly PDO $pdo,
        private readonly TestDatabaseConfig $config,
        private readonly TestDatabaseGuard $guard
    ) {
    }

    /**
     * @throws TestDatabaseRefused
     */
    public static function open(TestDatabaseConfig $config): self
    {
        return self::adopt((new ConnectionFactory())->connect($config->toSettings(), 5, 30000), $config);
    }

    /**
     * @throws TestDatabaseRefused when the connection is not verifiably the test database
     */
    public static function adopt(PDO $pdo, TestDatabaseConfig $config): self
    {
        $guard = new TestDatabaseGuard();
        $guard->assertDisposable($pdo, $config);

        return new self($pdo, $config, $guard);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** Another independent, verified connection (for transaction and concurrency tests). */
    public function openAdditionalConnection(): PDO
    {
        return self::open($this->config)->pdo;
    }

    /**
     * Drops and recreates the public schema, so every test starts from a known state
     * even when the database server keeps running between runs.
     *
     * @throws TestDatabaseRefused when re-verification fails; nothing is dropped then
     */
    public function reset(): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->guard->assertDisposable($this->pdo, $this->config);
            $this->pdo->exec('DROP SCHEMA public CASCADE');
            $this->pdo->exec('CREATE SCHEMA public');
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }
}
