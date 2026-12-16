<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure\Database;

use EnrolmentSync\Infrastructure\Config\DatabaseSettings;
use PDOException;

final class DatabaseReadinessProbe implements ReadinessProbe
{
    private const CONNECT_TIMEOUT_SECONDS = 2;
    private const STATEMENT_TIMEOUT_MS = 2000;

    /**
     * @param array<string, string|false> $environment
     */
    public function __construct(private readonly ConnectionFactory $connections, private readonly array $environment)
    {
    }

    /**
     * @throws \EnrolmentSync\Infrastructure\Config\ConfigurationException when configuration is incomplete
     */
    public function isReady(): bool
    {
        $settings = DatabaseSettings::fromEnvironment($this->environment);

        try {
            $pdo = $this->connections->connect($settings, self::CONNECT_TIMEOUT_SECONDS, self::STATEMENT_TIMEOUT_MS);

            return $pdo->query('SELECT 1')->fetchColumn() === 1;
        } catch (DatabaseConnectionException | PDOException) {
            // Neither exception text is propagated: it could contain host and user names.
            return false;
        }
    }
}
