<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure\Database;

use EnrolmentSync\Infrastructure\Config\DatabaseSettings;
use InvalidArgumentException;
use PDO;
use PDOException;

/**
 * Creates independent, non-persistent PostgreSQL connections. Each call opens a
 * new connection: there is no pooling or sharing, so callers can run
 * transactions and concurrent operations on separate connections.
 *
 * Sessions are initialised with the UTC time zone and, optionally, a statement
 * timeout.
 *
 * The connect timeout is applied through PDO::ATTR_TIMEOUT, which is the timer
 * pdo_pgsql actually uses while it establishes the connection. The DSN
 * parameter `connect_timeout` is NOT enforced by pdo_pgsql: against a server
 * that accepts the connection and then says nothing, an attempt with
 * `connect_timeout=2` in the DSN kept waiting for the server (measured: 14 s
 * until the server closed), while ATTR_TIMEOUT=2 ended it after 2 s. The
 * timeout bounds the connection attempt (TCP connect, SSL negotiation, startup
 * messages); it does not bound a statement (see the statement timeout) or an
 * established connection that later stalls, and it is not a wall-clock
 * guarantee for the whole request.
 */
final class ConnectionFactory
{
    public const DEFAULT_CONNECT_TIMEOUT_SECONDS = 5;
    private const MAX_CONNECT_TIMEOUT_SECONDS = 60;
    private const MAX_STATEMENT_TIMEOUT_MS = 3_600_000;

    /**
     * @throws InvalidArgumentException for an invalid timeout (a programming error)
     * @throws DatabaseConnectionException when connecting or initialising the session fails
     */
    public function connect(
        DatabaseSettings $settings,
        int $connectTimeoutSeconds = self::DEFAULT_CONNECT_TIMEOUT_SECONDS,
        ?int $statementTimeoutMs = null
    ): PDO {
        if ($connectTimeoutSeconds < 1 || $connectTimeoutSeconds > self::MAX_CONNECT_TIMEOUT_SECONDS) {
            throw new InvalidArgumentException('The connect timeout must be between 1 and 60 seconds.');
        }
        if ($statementTimeoutMs !== null && ($statementTimeoutMs < 1 || $statementTimeoutMs > self::MAX_STATEMENT_TIMEOUT_MS)) {
            throw new InvalidArgumentException('The statement timeout must be between 1 and 3600000 milliseconds.');
        }

        try {
            $pdo = new PDO(
                sprintf(
                    'pgsql:host=%s;port=%s;dbname=%s',
                    $settings->host,
                    $settings->port,
                    $settings->name
                ),
                $settings->user,
                $settings->password,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_PERSISTENT => false,
                    PDO::ATTR_TIMEOUT => $connectTimeoutSeconds,
                ]
            );

            $initialisation = "SET TIME ZONE 'UTC'";
            if ($statementTimeoutMs !== null) {
                $initialisation .= '; SET statement_timeout = ' . $statementTimeoutMs;
            }
            $pdo->exec($initialisation);

            return $pdo;
        } catch (PDOException $e) {
            $sqlState = is_array($e->errorInfo) && is_string($e->errorInfo[0] ?? null) ? $e->errorInfo[0] : null;

            // The driver exception is not chained: its message can contain host and user names.
            throw DatabaseConnectionException::withSqlState($sqlState);
        }
    }
}
