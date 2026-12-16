<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Contract;

use EnrolmentSync\Tests\Support\CliRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs `php bin/sync` as a real subprocess. Scenario ids (R, H, U, V, K) are those of
 * docs/verification/task-03-cli-scenarios.md.
 */
final class CliContractTest extends TestCase
{
    private const FILE = 'sample/enrolments_sample.csv';

    private CliRunner $runner;

    protected function setUp(): void
    {
        $this->runner = new CliRunner(dirname(__DIR__, 2));
    }

    /**
     * @param list<string> $arguments
     */
    private function sync(array $arguments): \EnrolmentSync\Tests\Support\CliResult
    {
        return $this->runner->run([PHP_BINARY, 'bin/sync', ...$arguments]);
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('recognisedInvocations')]
    public function testRecognisedInvocationsFailExplicitlyAsNotImplemented(array $arguments): void
    {
        $result = $this->sync($arguments);

        self::assertSame(1, $result->exitCode);
        self::assertSame('', $result->stdout, 'stdout must stay empty: no success output exists yet');
        self::assertStringContainsString('sync: error [not_implemented]:', $result->stderr);
        self::assertStringNotContainsString('enrolments_sample', $result->stderr, 'argument values are not echoed');
    }

    /** @return iterable<string, array{list<string>}> */
    public static function recognisedInvocations(): iterable
    {
        $f = self::FILE;

        yield 'R1 create-schema' => [['create-schema']];
        yield 'R2 import (default text format)' => [['import', '--file', $f]];
        yield 'R3 import dry run' => [['import', '--file', $f, '--dry-run']];
        yield 'R4 import json' => [['import', '--file', $f, '--format=json']];
        yield 'R5 import text' => [['import', '--file', $f, '--format=text']];
        yield 'R6 separated format' => [['import', '--file', $f, '--format', 'json']];
        yield 'R7 equals file' => [['import', '--file=' . $f]];
        yield 'R8 any option order' => [['import', '--dry-run', '--format=json', '--file', $f]];
        yield 'R9 missing file is not checked yet' => [['import', '--file', '/nonexistent/missing.csv']];
        yield 'V3 hyphen-leading file with equals' => [['import', '--file=-x.csv']];
        yield 'V4 hyphen-leading relative path' => [['import', '--file', './-x.csv']];
        yield 'V6 literal dash with equals' => [['import', '--file=-']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('helpInvocations')]
    public function testHelpGoesToStdoutWithExitCodeZero(array $arguments): void
    {
        $result = $this->sync($arguments);

        self::assertSame(0, $result->exitCode);
        self::assertStringStartsWith('Usage:', $result->stdout);
        self::assertSame('', $result->stderr);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function helpInvocations(): iterable
    {
        yield 'H1 --help' => [['--help']];
        yield 'H2 -h' => [['-h']];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('usageErrors')]
    public function testUsageErrorsExitWithTwoAndKeepStdoutEmpty(array $arguments, string $message): void
    {
        $result = $this->sync($arguments);

        self::assertSame(2, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertStringContainsString('sync: error [usage_error]: ' . $message, $result->stderr);
        self::assertStringContainsString("Run 'php bin/sync --help' for usage.", $result->stderr);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function usageErrors(): iterable
    {
        $f = self::FILE;

        yield 'U01 no command' => [[], 'Missing command.'];
        yield 'U02 unknown command' => [['frobnicate'], 'Unknown command.'];
        yield 'U03 import without file' => [['import'], 'Option --file is required.'];
        yield 'U04 only dry run' => [['import', '--dry-run'], 'Option --file is required.'];
        yield 'U05 file without value' => [['import', '--file'], 'Option --file requires a value.'];
        yield 'U06 file followed by option' => [['import', '--file', '--format=json'], 'Option --file requires a value.'];
        yield 'U07 empty file value' => [['import', '--file='], 'Option --file requires a value.'];
        yield 'U08 unsupported format' => [['import', '--file', $f, '--format=xml'], 'Unsupported format.'];
        yield 'U09 case-sensitive format' => [['import', '--file', $f, '--format=JSON'], 'Unsupported format.'];
        yield 'U10 format without value' => [['import', '--file', $f, '--format'], 'Option --format requires a value.'];
        yield 'U11 empty format' => [['import', '--file', $f, '--format='], 'Option --format requires a value.'];
        yield 'U12 unknown option' => [['import', '--file', $f, '--verbose'], 'Unknown option.'];
        yield 'U13 short option' => [['import', '--file', $f, '-x'], 'Unknown option.'];
        yield 'U14 dry run with value' => [['import', '--file', $f, '--dry-run=1'], 'Option --dry-run does not take a value.'];
        yield 'U15 repeated file' => [['import', '--file', $f, '--file', $f], 'Option --file was given more than once.'];
        yield 'U16 repeated dry run' => [['import', '--file', $f, '--dry-run', '--dry-run'], 'Option --dry-run was given more than once.'];
        yield 'U17 conflicting formats' => [['import', '--file', $f, '--format=json', '--format=text'], 'Option --format was given more than once.'];
        yield 'U18 identical repeated formats' => [['import', '--file', $f, '--format=json', '--format=json'], 'Option --format was given more than once.'];
        yield 'U19 positional argument' => [['import', '--file', $f, 'extra'], 'Unexpected argument.'];
        yield 'U20 double dash' => [['import', '--file', $f, '--'], 'Unknown option.'];
        yield 'U21 create-schema with option' => [['create-schema', '--file', $f], 'Unknown option.'];
        yield 'U22 create-schema with argument' => [['create-schema', 'extra'], 'Unexpected argument.'];
        yield 'U23 help with extra arguments' => [['--help', 'extra'], 'Help does not accept additional arguments.'];
        yield 'U24 help is not an import option' => [['import', '--help'], 'Unknown option.'];
        yield 'V1 option-like separated value' => [['import', '--file', '-x'], 'Option --file requires a value.'];
        yield 'V2 lone dash separated value' => [['import', '--file', '-'], 'Option --file requires a value.'];
        yield 'V5 option-like separated format' => [['import', '--file', $f, '--format', '-x'], 'Option --format requires a value.'];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('secretLookingInputs')]
    public function testSecretLookingTokensAreNeverEchoed(array $arguments, int $exitCode): void
    {
        $result = $this->sync($arguments);

        self::assertSame($exitCode, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertDoesNotMatchRegularExpression('/secret|abc123|hunter/i', $result->stderr);
    }

    /** @return iterable<string, array{list<string>, int}> */
    public static function secretLookingInputs(): iterable
    {
        $f = self::FILE;

        yield 'U25 unknown option with value' => [['import', '--file', $f, '--token=SECRETVALUE123'], 2];
        yield 'U26 unknown command with equals' => [['SECRETCMD=abc123'], 2];
        yield 'K1 unknown command' => [['SECRETCMD'], 2];
        yield 'K3 unknown option' => [['import', '--file', $f, '--secret-token'], 2];
        yield 'K4 unknown option with equals' => [['import', '--file', $f, '--secret-token=abc123'], 2];
        yield 'K5 unknown short option' => [['import', '--file', $f, '-sSECRETVAL'], 2];
        yield 'K6 positional token' => [['import', '--file', $f, 'SECRETARG'], 2];
        yield 'K7 create-schema unknown option' => [['create-schema', '--secret-token=abc123'], 2];
        yield 'K8 create-schema positional token' => [['create-schema', 'SECRETARG'], 2];
        yield 'K9 password option' => [['import', '--file', $f, '--password=hunter2'], 2];
    }
}
