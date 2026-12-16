<?php

declare(strict_types=1);

namespace EnrolmentSync\Delivery\Cli;

use RuntimeException;

/**
 * Invalid command syntax or missing required arguments (exit code 2).
 *
 * Messages never echo unrecognised user-supplied tokens, because an unknown
 * command or option may itself carry a secret. Only names of known options
 * appear in validation messages.
 */
final class UsageException extends RuntimeException
{
    public static function unknownCommand(): self
    {
        return new self('Unknown command.');
    }

    public static function unknownOption(): self
    {
        return new self('Unknown option.');
    }
}
