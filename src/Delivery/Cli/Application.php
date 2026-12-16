<?php

declare(strict_types=1);

namespace EnrolmentSync\Delivery\Cli;

use Throwable;

/**
 * Command dispatch and the CLI's single top-level error boundary.
 *
 * Exit codes: 0 completed, 2 invalid invocation, 1 any other failure.
 * Nothing is ever written to stdout on a failure that occurs before a command
 * produces output. Diagnostics go to stderr as `sync: error [code]: message`
 * and never contain exception messages, stack traces, paths or argument values.
 */
final class Application
{
    public const EXIT_OK = 0;
    public const EXIT_FAILURE = 1;
    public const EXIT_USAGE = 2;

    private const USAGE = <<<'TEXT'
Usage:
  php bin/sync create-schema
  php bin/sync import --file <csv> [--dry-run] [--format=json|text]
  php bin/sync --help

Options (import):
  --file <csv>          CSV file to import (required)
  --dry-run             Classify rows without changing the database
  --format=json|text    Output format (default: text)

Exit codes: 0 completed, 1 operation failed, 2 invalid usage.

TEXT;

    /**
     * @param array<string, callable(list<string>, Output): int> $commands
     */
    public function __construct(private readonly Output $output, private readonly array $commands)
    {
    }

    /**
     * @param list<string> $argv the full argument vector, including the script name
     */
    public function run(array $argv): int
    {
        try {
            return $this->dispatch(array_slice($argv, 1));
        } catch (UsageException $e) {
            $this->diagnostic('usage_error', $e->getMessage());
            $this->output->err("Run 'php bin/sync --help' for usage.\n");

            return self::EXIT_USAGE;
        } catch (OutputException) {
            $this->diagnostic('output_failed', 'Output could not be written completely.');

            return self::EXIT_FAILURE;
        } catch (Throwable $e) {
            $this->output->err(sprintf(
                "sync: error [internal_error]: An unexpected error occurred. operation=%s exception=%s\n",
                $this->operationId(),
                $e::class
            ));

            return self::EXIT_FAILURE;
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function dispatch(array $arguments): int
    {
        if ($arguments === []) {
            throw new UsageException('Missing command.');
        }

        if ($arguments[0] === '--help' || $arguments[0] === '-h') {
            if (count($arguments) > 1) {
                throw new UsageException('Help does not accept additional arguments.');
            }
            $this->output->out(self::USAGE);

            return self::EXIT_OK;
        }

        $command = $this->commands[$arguments[0]] ?? null;
        if ($command === null) {
            throw UsageException::unknownCommand($arguments[0]);
        }

        return $command(array_slice($arguments, 1), $this->output);
    }

    private function diagnostic(string $code, string $message): void
    {
        $this->output->err(sprintf("sync: error [%s]: %s\n", $code, $message));
    }

    private function operationId(): string
    {
        try {
            return bin2hex(random_bytes(8));
        } catch (Throwable) {
            return 'unavailable';
        }
    }
}
