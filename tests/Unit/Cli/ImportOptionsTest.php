<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Cli;

use EnrolmentSync\Delivery\Cli\ImportOptions;
use EnrolmentSync\Delivery\Cli\UsageException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Task 03 scenarios: parser and defaults (parser.php), V1-V6 hyphen rules, K3-K9 redaction. */
final class ImportOptionsTest extends TestCase
{
    /**
     * @param list<string> $arguments
     */
    #[DataProvider('validCases')]
    public function testParsesValidArguments(array $arguments, string $file, bool $dryRun, string $format): void
    {
        $options = ImportOptions::fromArguments($arguments);

        self::assertSame($file, $options->file);
        self::assertSame($dryRun, $options->dryRun);
        self::assertSame($format, $options->format);
    }

    /** @return iterable<string, array{list<string>, string, bool, string}> */
    public static function validCases(): iterable
    {
        yield 'defaults: text format, no dry run' => [['--file', 'a.csv'], 'a.csv', false, 'text'];
        yield 'dry run flag' => [['--file', 'a.csv', '--dry-run'], 'a.csv', true, 'text'];
        yield 'equals forms' => [['--file=a.csv', '--format=json'], 'a.csv', false, 'json'];
        yield 'separated format' => [['--file', 'a.csv', '--format', 'json'], 'a.csv', false, 'json'];
        yield 'explicit text format first' => [['--format=text', '--file', 'a.csv'], 'a.csv', false, 'text'];
        yield 'file value containing equals' => [['--dry-run', '--file=a=b.csv'], 'a=b.csv', true, 'text'];
        yield 'any option order' => [['--dry-run', '--format=json', '--file', 'a.csv'], 'a.csv', true, 'json'];
        yield 'V3 hyphen-leading file with equals' => [['--file=-x.csv'], '-x.csv', false, 'text'];
        yield 'V4 hyphen-leading file as relative path' => [['--file', './-x.csv'], './-x.csv', false, 'text'];
        yield 'V6 literal dash with equals' => [['--file=-'], '-', false, 'text'];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('invalidCases')]
    public function testRejectsInvalidArguments(array $arguments, string $message): void
    {
        $this->expectException(UsageException::class);
        $this->expectExceptionMessage($message);

        ImportOptions::fromArguments($arguments);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function invalidCases(): iterable
    {
        yield 'U03 no arguments' => [[], 'Option --file is required.'];
        yield 'U04 only dry run' => [['--dry-run'], 'Option --file is required.'];
        yield 'U05 file without value' => [['--file'], 'Option --file requires a value.'];
        yield 'U06 file followed by option' => [['--file', '--format=json'], 'Option --file requires a value.'];
        yield 'U07 empty file value' => [['--file='], 'Option --file requires a value.'];
        yield 'U08 unsupported format' => [['--file', 'a.csv', '--format=xml'], 'Unsupported format. Use one of: json, text.'];
        yield 'U09 format is case sensitive' => [['--file', 'a.csv', '--format=JSON'], 'Unsupported format. Use one of: json, text.'];
        yield 'U10 format without value' => [['--file', 'a.csv', '--format'], 'Option --format requires a value.'];
        yield 'U11 empty format value' => [['--file', 'a.csv', '--format='], 'Option --format requires a value.'];
        yield 'U12 unknown long option' => [['--file', 'a.csv', '--verbose'], 'Unknown option.'];
        yield 'U13 short option' => [['--file', 'a.csv', '-x'], 'Unknown option.'];
        yield 'U14 dry run with value' => [['--file', 'a.csv', '--dry-run=1'], 'Option --dry-run does not take a value.'];
        yield 'U15 repeated file' => [['--file', 'a.csv', '--file', 'b.csv'], 'Option --file was given more than once.'];
        yield 'U16 repeated dry run' => [['--file', 'a.csv', '--dry-run', '--dry-run'], 'Option --dry-run was given more than once.'];
        yield 'U17 conflicting formats' => [['--file', 'a.csv', '--format=json', '--format=text'], 'Option --format was given more than once.'];
        yield 'U18 identical repeated formats' => [['--file', 'a.csv', '--format=json', '--format=json'], 'Option --format was given more than once.'];
        yield 'U19 positional argument' => [['--file', 'a.csv', 'extra'], 'Unexpected argument.'];
        yield 'U20 double dash' => [['--file', 'a.csv', '--'], 'Unknown option.'];
        yield 'V1 option-like separated value' => [['--file', '-x'], 'Option --file requires a value.'];
        yield 'V2 lone dash as separated value' => [['--file', '-'], 'Option --file requires a value.'];
        yield 'V5 option-like separated format' => [['--file', 'a.csv', '--format', '-x'], 'Option --format requires a value.'];
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('secretCases')]
    public function testNeverEchoesUnrecognisedTokens(array $arguments): void
    {
        try {
            ImportOptions::fromArguments($arguments);
            self::fail('A usage error was expected.');
        } catch (UsageException $e) {
            self::assertDoesNotMatchRegularExpression('/secret|abc123|hunter/i', $e->getMessage());
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function secretCases(): iterable
    {
        yield 'K3 unknown option' => [['--file', 'a.csv', '--secret-token']];
        yield 'K4 unknown option with value' => [['--file', 'a.csv', '--secret-token=abc123']];
        yield 'K5 unknown short option' => [['--file', 'a.csv', '-sSECRETVAL']];
        yield 'K6 positional token' => [['--file', 'a.csv', 'SECRETARG']];
        yield 'K9 password option' => [['--file', 'a.csv', '--password=hunter2']];
    }
}
