<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure\Database;

use RuntimeException;

/**
 * A database connection could not be established or initialised.
 *
 * The message is fixed and generic: it never contains the host, user, password,
 * DSN or the driver's own text, and the driver exception is deliberately not
 * chained. Only a validated five-character SQLSTATE may be exposed.
 */
final class DatabaseConnectionException extends RuntimeException
{
    private function __construct(private readonly ?string $sqlState)
    {
        parent::__construct('The database connection could not be established.');
    }

    public static function withSqlState(?string $candidate): self
    {
        $valid = $candidate !== null && preg_match('/^[0-9A-Z]{5}$/', $candidate) === 1;

        return new self($valid ? $candidate : null);
    }

    public function sqlState(): ?string
    {
        return $this->sqlState;
    }
}
