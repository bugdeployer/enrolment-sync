<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure\Database;

use EnrolmentSync\Infrastructure\Config\DatabaseSettings;
use PDO;
use PDOException;

final class DatabaseReadinessProbe implements ReadinessProbe
{
    private const CONNECT_TIMEOUT_SECONDS = 2;
    private const STATEMENT_TIMEOUT_MS = 2000;

    /**
     * @param array<string, string|false> $environment
     */
    public function __construct(private readonly array $environment)
    {
    }

    /**
     * @throws \EnrolmentSync\Infrastructure\Config\ConfigurationException when configuration is incomplete
     */
    public function isReady(): bool
    {
        $settings = DatabaseSettings::fromEnvironment($this->environment);

        try {
            $pdo = new PDO(
                sprintf(
                    'pgsql:host=%s;port=%s;dbname=%s;connect_timeout=%d',
                    $settings->host,
                    $settings->port,
                    $settings->name,
                    self::CONNECT_TIMEOUT_SECONDS
                ),
                $settings->user,
                $settings->password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
            );
            $pdo->exec('SET statement_timeout = ' . self::STATEMENT_TIMEOUT_MS);

            return $pdo->query('SELECT 1')->fetchColumn() === 1;
        } catch (PDOException) {
            // The driver message can contain host and user names, so it is not propagated.
            return false;
        }
    }
}
