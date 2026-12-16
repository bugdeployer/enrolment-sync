<?php

declare(strict_types=1);

namespace EnrolmentSync\Bootstrap;

use EnrolmentSync\Delivery\Cli\Application;
use EnrolmentSync\Delivery\Cli\CreateSchemaCommand;
use EnrolmentSync\Delivery\Cli\ImportCommand;
use EnrolmentSync\Delivery\Cli\Output;
use EnrolmentSync\Delivery\Http\HealthController;
use EnrolmentSync\Delivery\Http\Kernel;
use EnrolmentSync\Delivery\Http\Router;
use EnrolmentSync\Infrastructure\Database\ConnectionFactory;
use EnrolmentSync\Infrastructure\Database\DatabaseReadinessProbe;

/**
 * Explicit dependency construction for the HTTP and CLI entry points. It reads
 * no globals: the environment is supplied by the caller. This is plain wiring,
 * not a container; each method builds its own object graph on demand.
 */
final class Composition
{
    /**
     * @param array<string, string|false> $environment
     */
    public function __construct(private readonly array $environment)
    {
    }

    public function httpKernel(): Kernel
    {
        $router = new Router();
        $router->add(
            'GET',
            '/api/health',
            new HealthController(new DatabaseReadinessProbe(new ConnectionFactory(), $this->environment))
        );

        return new Kernel($router);
    }

    public function cliApplication(Output $output): Application
    {
        return new Application(
            $output,
            [
                'create-schema' => new CreateSchemaCommand(),
                'import' => new ImportCommand(),
            ]
        );
    }
}
