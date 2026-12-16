<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use EnrolmentSync\Infrastructure\Config\DatabaseSettings;

/**
 * Explicit test database configuration. Every TEST_DB_* value is required and the
 * application's DB_* settings are never consulted, so a missing test configuration
 * can never fall back to the application database.
 */
final readonly class TestDatabaseConfig
{
    private const REQUIRED = ['TEST_DB_HOST', 'TEST_DB_PORT', 'TEST_DB_NAME', 'TEST_DB_USER', 'TEST_DB_PASSWORD'];

    public function __construct(
        public string $host,
        public string $port,
        public string $name,
        public string $user,
        #[\SensitiveParameter] public string $password
    ) {
    }

    /**
     * @param array<string, string|false> $environment
     * @throws TestDatabaseRefused
     */
    public static function fromEnvironment(array $environment): self
    {
        $missing = [];
        foreach (self::REQUIRED as $variable) {
            $value = $environment[$variable] ?? false;
            if (!is_string($value) || $value === '') {
                $missing[] = $variable;
            }
        }
        if ($missing !== []) {
            throw new TestDatabaseRefused('Test database is not configured; missing: ' . implode(', ', $missing));
        }

        return new self(
            $environment['TEST_DB_HOST'],
            $environment['TEST_DB_PORT'],
            $environment['TEST_DB_NAME'],
            $environment['TEST_DB_USER'],
            $environment['TEST_DB_PASSWORD']
        );
    }

    public function withName(string $name): self
    {
        return new self($this->host, $this->port, $name, $this->user, $this->password);
    }

    public function withUser(string $user): self
    {
        return new self($this->host, $this->port, $this->name, $user, $this->password);
    }

    public function toSettings(): DatabaseSettings
    {
        return DatabaseSettings::fromEnvironment([
            'DB_HOST' => $this->host,
            'DB_PORT' => $this->port,
            'DB_NAME' => $this->name,
            'DB_USER' => $this->user,
            'DB_PASSWORD' => $this->password,
        ]);
    }
}
