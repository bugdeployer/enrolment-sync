<?php

declare(strict_types=1);

namespace EnrolmentSync\Delivery\Cli;

/**
 * Placeholder until schema creation exists (Task 05). It validates its
 * arguments, then fails explicitly instead of reporting success.
 */
final class CreateSchemaCommand
{
    /**
     * @param list<string> $arguments
     * @throws UsageException
     */
    public function __invoke(array $arguments, Output $output): int
    {
        if ($arguments !== []) {
            throw str_starts_with($arguments[0], '-')
                ? UsageException::unknownOption($arguments[0])
                : new UsageException('Unexpected argument.');
        }

        $output->err("sync: error [not_implemented]: The 'create-schema' command is not implemented yet.\n");

        return Application::EXIT_FAILURE;
    }
}
