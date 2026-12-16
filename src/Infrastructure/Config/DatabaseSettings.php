<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure\Config;

final readonly class DatabaseSettings
{
    private const REQUIRED = ['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'];

    private function __construct(
        public string $host,
        public string $port,
        public string $name,
        public string $user,
        #[\SensitiveParameter] public string $password
    ) {
    }

    /**
     * @param array<string, string|false> $environment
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
            throw new ConfigurationException('Missing database configuration: ' . implode(', ', $missing));
        }

        return new self(
            $environment['DB_HOST'],
            $environment['DB_PORT'],
            $environment['DB_NAME'],
            $environment['DB_USER'],
            $environment['DB_PASSWORD']
        );
    }
}
