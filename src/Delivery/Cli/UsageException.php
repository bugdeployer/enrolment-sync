<?php

declare(strict_types=1);

namespace EnrolmentSync\Delivery\Cli;

use RuntimeException;

/**
 * Invalid command syntax or missing required arguments (exit code 2).
 *
 * Messages never contain user-supplied argument values, because those may be
 * secrets or paths. Option and command names are echoed only after being
 * reduced to a short, safe character set.
 */
final class UsageException extends RuntimeException
{
    public static function unknownCommand(string $name): self
    {
        // Anything after '=' could be a value, so only the leading name is reported.
        return new self(sprintf("Unknown command '%s'.", self::safeName(explode('=', $name, 2)[0])));
    }

    public static function unknownOption(string $argument): self
    {
        $name = explode('=', $argument, 2)[0];

        return new self(sprintf("Unknown option '%s'.", self::safeName($name)));
    }

    private static function safeName(string $raw): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_-]/', '', $raw) ?? '';

        return $clean === '' ? '?' : substr($clean, 0, 40);
    }
}
