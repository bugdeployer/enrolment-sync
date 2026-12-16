<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Bootstrap;

use EnrolmentSync\Bootstrap\Composition;
use EnrolmentSync\Delivery\Cli\Output;
use EnrolmentSync\Delivery\Http\Request;
use PHPUnit\Framework\TestCase;

final class CompositionTest extends TestCase
{
    private string $logFile;
    private string|false $previousLog;

    protected function setUp(): void
    {
        $this->logFile = (string) tempnam(sys_get_temp_dir(), 'compositionlog');
        $this->previousLog = ini_set('error_log', $this->logFile);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->previousLog);
        unlink($this->logFile);
    }

    public function testHealthWithMissingConfigurationIsASafe500(): void
    {
        $kernel = (new Composition([]))->httpKernel();

        $response = $kernel->handle(new Request('GET', '/api/health'));

        self::assertSame(500, $response->status);
        self::assertSame('internal_error', json_decode($response->body, true)['error']['code']);
        self::assertStringNotContainsString('DB_', $response->body, 'configuration names are not disclosed');
        self::assertStringContainsString('ConfigurationException', (string) file_get_contents($this->logFile));
    }

    public function testHttpKernelRoutesUnknownPathsToA404(): void
    {
        $response = (new Composition([]))->httpKernel()->handle(new Request('GET', '/nope'));

        self::assertSame(404, $response->status);
    }

    public function testCliApplicationKnowsTheTwoCommands(): void
    {
        [$out, $err] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $application = (new Composition([]))->cliApplication(new Output($out, $err));

        self::assertSame(1, $application->run(['sync', 'create-schema']));
        self::assertSame(1, $application->run(['sync', 'import', '--file', 'x.csv']));
        self::assertSame(2, $application->run(['sync', 'frobnicate']));
    }
}
