<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Cli;

use EnrolmentSync\Delivery\Cli\Application;
use EnrolmentSync\Delivery\Cli\Output;
use EnrolmentSync\Delivery\Cli\UsageException;
use EnrolmentSync\Infrastructure\Runtime\WarningsAsExceptions;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Exit codes, stdout/stderr separation and the single error boundary. */
final class ApplicationTest extends TestCase
{
    private int $previousReporting;

    protected function setUp(): void
    {
        // PHPUnit lowers error_reporting() during a test; the entry points run with E_ALL.
        $this->previousReporting = error_reporting(E_ALL);
    }

    protected function tearDown(): void
    {
        error_reporting($this->previousReporting);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, callable(list<string>, Output): int> $commands
     * @return array{int, string, string}
     */
    private function execute(array $arguments, array $commands = []): array
    {
        [$out, $err] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $exit = (new Application(new Output($out, $err), $commands))->run(['sync', ...$arguments]);
        rewind($out);
        rewind($err);

        return [$exit, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function testHelpIsPrintedToStdoutWithExitCodeZero(): void
    {
        foreach (['--help', '-h'] as $flag) {
            [$exit, $out, $err] = $this->execute([$flag]);

            self::assertSame(0, $exit);
            self::assertStringStartsWith('Usage:', $out);
            self::assertSame('', $err);
        }
    }

    public function testUsageErrorsExitWithTwoAndLeaveStdoutEmpty(): void
    {
        $noop = static fn (array $a, Output $o): int => 0;

        foreach ([[], ['frobnicate'], ['--help', 'extra']] as $arguments) {
            [$exit, $out, $err] = $this->execute($arguments, ['import' => $noop]);

            self::assertSame(2, $exit, implode(' ', $arguments));
            self::assertSame('', $out);
            self::assertStringContainsString('sync: error [usage_error]:', $err);
        }
    }

    public function testUnknownCommandDoesNotEchoTheToken(): void
    {
        [, , $err] = $this->execute(['SECRETCMD=abc123']);

        self::assertStringContainsString('Unknown command.', $err);
        self::assertStringNotContainsStringIgnoringCase('secret', $err);
        self::assertStringNotContainsString('abc123', $err);
    }

    public function testACommandsExitCodeAndOutputPassThrough(): void
    {
        [$exit, $out, $err] = $this->execute(['ok'], ['ok' => static function (array $a, Output $o): int {
            $o->out('{"rows":[]}');

            return 0;
        }]);

        self::assertSame([0, '{"rows":[]}', ''], [$exit, $out, $err]);
    }

    public function testUsageExceptionFromACommandIsExitTwo(): void
    {
        [$exit, $out, $err] = $this->execute(['bad'], ['bad' => static function (array $a, Output $o): int {
            throw UsageException::unknownOption();
        }]);

        self::assertSame(2, $exit);
        self::assertSame('', $out);
        self::assertStringContainsString('Unknown option.', $err);
    }

    public function testUnexpectedThrowableIsExitOneWithOnlyOperationIdAndClass(): void
    {
        [$exit, $out, $err] = $this->execute(['boom', '--format=json'], ['boom' => static function (array $a, Output $o): int {
            throw new RuntimeException('SECRET-token-abc /app/secret/path');
        }]);

        self::assertSame(1, $exit);
        self::assertSame('', $out, 'stdout must stay empty so JSON consumers never see a failure');
        self::assertMatchesRegularExpression('/\[internal_error\].* operation=[0-9a-f]{16} exception=RuntimeException/', $err);
        self::assertStringNotContainsStringIgnoringCase('secret', $err);
        self::assertStringNotContainsString('/app/', $err);
        self::assertStringNotContainsString('#0', $err);
    }

    public function testWarningsNoticesAndDeprecationsBecomeSafeFailuresWhenTheHandlerIsRegistered(): void
    {
        (new WarningsAsExceptions())->register();

        try {
            $faults = [
                'warning' => static function (array $a, Output $o): int {
                    $values = [];

                    return (int) $values['missing'];
                },
                'notice' => static function (array $a, Output $o): int {
                    trigger_error('SECRET-notice', E_USER_NOTICE);

                    return 0;
                },
                'deprecated' => static function (array $a, Output $o): int {
                    trigger_error('SECRET-deprecated', E_USER_DEPRECATED);

                    return 0;
                },
            ];

            foreach (array_keys($faults) as $name) {
                [$exit, $out, $err] = $this->execute([$name, '--format=json'], $faults);

                self::assertSame(1, $exit, $name);
                self::assertSame('', $out, $name);
                self::assertStringContainsString('exception=ErrorException', $err, $name);
                self::assertStringNotContainsStringIgnoringCase('secret', $err, $name);
            }
        } finally {
            restore_error_handler();
        }
    }

    public function testASuppressedWarningIsNotAFailure(): void
    {
        (new WarningsAsExceptions())->register();

        try {
            [$exit, $out, $err] = $this->execute(['quiet'], ['quiet' => static function (array $a, Output $o): int {
                $values = [];
                $ignored = @$values['missing'];
                $o->out('done');

                return 0;
            }]);
        } finally {
            restore_error_handler();
        }

        self::assertSame([0, 'done', ''], [$exit, $out, $err]);
    }

    public function testFailureToWriteStdoutIsExitOneWithADiagnostic(): void
    {
        $closed = fopen('php://memory', 'w');
        fclose($closed);
        $err = fopen('php://memory', 'w+');

        $exit = (new Application(new Output($closed, $err), []))->run(['sync', '--help']);

        rewind($err);
        self::assertSame(1, $exit);
        self::assertStringContainsString('[output_failed]', (string) stream_get_contents($err));
    }

    public function testExitCodesAreUnchangedWhenStderrIsUnavailable(): void
    {
        $closed = fopen('php://memory', 'w');
        fclose($closed);
        $app = new Application(new Output(fopen('php://memory', 'w+'), $closed), [
            'boom' => static function (array $a, Output $o): int {
                throw new RuntimeException('x');
            },
        ]);

        self::assertSame(2, $app->run(['sync']));
        self::assertSame(1, $app->run(['sync', 'boom']));
    }
}
