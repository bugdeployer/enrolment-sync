<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure\Runtime;

use ErrorException;

/**
 * Entry-point behaviour shared by the HTTP and CLI deliveries: PHP warnings,
 * notices and deprecations become exceptions so each entry point's error
 * boundary can handle them instead of letting them reach the output.
 */
final class WarningsAsExceptions
{
    public function register(): void
    {
        set_error_handler($this->handle(...));
    }

    /**
     * @throws ErrorException
     */
    public function handle(int $severity, string $message, string $file, int $line): bool
    {
        // Respect the error reporting mask, including the @ operator: a masked
        // error is left to PHP's default handling, which ignores it.
        if ((error_reporting() & $severity) === 0) {
            return false;
        }

        throw new ErrorException($message, 0, $severity, $file, $line);
    }
}
