<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Cli;

use EnrolmentSync\Delivery\Cli\CreateSchemaCommand;
use EnrolmentSync\Delivery\Cli\ImportCommand;
use EnrolmentSync\Delivery\Cli\Output;
use EnrolmentSync\Delivery\Cli\UsageException;
use PHPUnit\Framework\TestCase;

/** Commands whose logic does not exist yet must fail explicitly, never report success. */
final class PlaceholderCommandsTest extends TestCase
{
    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function invoke(callable $command, array $arguments): array
    {
        [$out, $err] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $exit = $command($arguments, new Output($out, $err));
        rewind($out);
        rewind($err);

        return [$exit, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function testCreateSchemaIsNotImplemented(): void
    {
        [$exit, $out, $err] = $this->invoke(new CreateSchemaCommand(), []);

        self::assertSame(1, $exit);
        self::assertSame('', $out);
        self::assertStringContainsString('[not_implemented]', $err);
    }

    public function testImportIsNotImplementedForEveryValidInvocation(): void
    {
        foreach ([['--file', 'x.csv'], ['--file', 'x.csv', '--dry-run'], ['--file=x.csv', '--format=json'], ['--file', '/missing.csv']] as $arguments) {
            [$exit, $out, $err] = $this->invoke(new ImportCommand(), $arguments);

            self::assertSame(1, $exit, implode(' ', $arguments));
            self::assertSame('', $out);
            self::assertStringContainsString('[not_implemented]', $err);
            self::assertStringNotContainsString('x.csv', $err, 'argument values are not echoed');
        }
    }

    public function testCreateSchemaRejectsAnyArgument(): void
    {
        foreach ([['--file', 'x.csv'], ['extra'], ['--secret-token=abc123']] as $arguments) {
            try {
                $this->invoke(new CreateSchemaCommand(), $arguments);
                self::fail('A usage error was expected.');
            } catch (UsageException $e) {
                self::assertStringNotContainsString('abc123', $e->getMessage());
            }
        }
    }
}
