<?php

declare(strict_types=1);

namespace EnrolmentSync\Delivery\Cli;

/**
 * Placeholder until the shared import core exists (Tasks 06-19). It validates
 * its options, then fails explicitly instead of reporting success. It does not
 * echo option values, and it checks nothing about the input file: file access
 * failures belong to the intake implementation.
 */
final class ImportCommand
{
    /**
     * @param list<string> $arguments
     * @throws UsageException
     */
    public function __invoke(array $arguments, Output $output): int
    {
        ImportOptions::fromArguments($arguments);

        $output->err("sync: error [not_implemented]: The 'import' command is not implemented yet.\n");

        return Application::EXIT_FAILURE;
    }
}
