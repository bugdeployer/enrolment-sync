<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Contract;

use EnrolmentSync\Tests\Support\CliResult;
use EnrolmentSync\Tests\Support\CliRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Output failures, bootstrap failures, fatal errors and injected faults, using real
 * subprocesses. Scenario ids (E, B, F) are those of docs/verification/task-03-cli-scenarios.md.
 */
final class CliRobustnessContractTest extends TestCase
{
    private string $root;
    private CliRunner $runner;
    /** @var list<string> */
    private array $temporary = [];

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
        $this->runner = new CliRunner($this->root);
    }

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            $this->remove($path);
        }
    }

    private function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    }

    private function temporaryDirectory(): string
    {
        $path = sys_get_temp_dir() . '/sync-test-' . bin2hex(random_bytes(6));
        mkdir($path);
        $this->temporary[] = $path;

        return $path;
    }

    private function php(): string
    {
        return escapeshellarg(PHP_BINARY);
    }

    // --- output failures -----------------------------------------------------------------

    public function testE1StdoutToADeviceThatIsFullIsExitOneWithADiagnostic(): void
    {
        if (!is_writable('/dev/full')) {
            self::markTestSkipped('/dev/full is not available on this platform.');
        }

        $result = $this->runner->shell($this->php() . ' bin/sync --help >/dev/full');

        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('[output_failed]', $result->stderr);
    }

    public function testE4ClosedStdoutIsExitOneWithADiagnostic(): void
    {
        $result = $this->runner->shell($this->php() . ' bin/sync --help >&-');

        self::assertSame(1, $result->exitCode);
        self::assertStringContainsString('[output_failed]', $result->stderr);
    }

    public function testE2E3ClosedStderrDoesNotChangeExitCodes(): void
    {
        $usage = $this->runner->shell($this->php() . ' bin/sync 2>&-');
        $notImplemented = $this->runner->shell($this->php() . ' bin/sync import --file x 2>&-');

        self::assertSame([2, ''], [$usage->exitCode, $usage->stdout]);
        self::assertSame([1, ''], [$notImplemented->exitCode, $notImplemented->stdout]);
    }

    // --- bootstrap failures --------------------------------------------------------------

    private function treeWithAutoload(?string $autoloadCode): string
    {
        $tree = $this->temporaryDirectory();
        mkdir($tree . '/bin');
        copy($this->root . '/bin/sync', $tree . '/bin/sync');
        if ($autoloadCode !== null) {
            mkdir($tree . '/vendor');
            file_put_contents($tree . '/vendor/autoload.php', $autoloadCode);
        }

        return $tree;
    }

    public function testB1MissingAutoloaderIsAnActionableBootstrapFailure(): void
    {
        $tree = $this->treeWithAutoload(null);

        $result = $this->runner->run([PHP_BINARY, $tree . '/bin/sync', '--format=json']);

        self::assertSame(1, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertStringContainsString("[bootstrap_failed]: Dependencies are not installed. Run 'composer install'.", $result->stderr);
    }

    public function testB2ThrowingAutoloaderIsASafeBootstrapFailure(): void
    {
        $tree = $this->treeWithAutoload("<?php\nthrow new RuntimeException('SECRET-bootstrap-token /app/secret/path');\n");

        $result = $this->runner->run([PHP_BINARY, $tree . '/bin/sync', '--format=json']);

        self::assertSame(1, $result->exitCode);
        self::assertSame('', $result->stdout);
        self::assertStringContainsString('[bootstrap_failed]: The CLI could not start. exception=RuntimeException', $result->stderr);
        self::assertStringNotContainsStringIgnoringCase('secret', $result->stderr);
        self::assertStringNotContainsString('/app/secret', $result->stderr);
    }

    // --- faults outside the application's control -------------------------------------------

    public function testF1AParseErrorBeforeStartupReachesStderrOnly(): void
    {
        $dir = $this->temporaryDirectory();
        file_put_contents($dir . '/fatal.php', "<?php\n\$x = ;\n");

        $result = $this->runner->run([PHP_BINARY, '-d', 'auto_prepend_file=' . $dir . '/fatal.php', 'bin/sync', '--help']);

        self::assertSame('', $result->stdout);
        self::assertNotSame(0, $result->exitCode);
        self::assertStringContainsString('Parse error', $result->stderr);
        self::assertNotSame(1, $result->exitCode, 'a PHP fatal keeps its own exit code and cannot be intercepted');
    }

    public function testF2AWarningRaisedBeforeTheHandlerExistsGoesToStderrOnly(): void
    {
        $dir = $this->temporaryDirectory();
        file_put_contents($dir . '/warn.php', "<?php\necho \$undefinedBeforeHandler;\n");

        $result = $this->runner->run([PHP_BINARY, '-d', 'auto_prepend_file=' . $dir . '/warn.php', 'bin/sync', '--help']);

        self::assertSame(0, $result->exitCode);
        self::assertStringStartsWith('Usage:', $result->stdout);
        self::assertStringNotContainsString('Warning', $result->stdout);
        self::assertStringContainsString('Undefined variable', $result->stderr);
    }

    // --- injected faults through the real Application ---------------------------------------

    private function fault(string $name): CliResult
    {
        return $this->runner->run([PHP_BINARY, 'tests/Fixtures/cli/faults.php', $name, '--format=json']);
    }

    #[DataProvider('failingFaults')]
    public function testInjectedFaultsAreSafeFailuresWithEmptyStdout(string $name, string $exception): void
    {
        $result = $this->fault($name);

        self::assertSame(1, $result->exitCode);
        self::assertSame('', $result->stdout, 'JSON stdout must never be contaminated');
        self::assertMatchesRegularExpression('/\[internal_error\].* operation=[0-9a-f]{16} exception=' . $exception . '/', $result->stderr);
        self::assertStringNotContainsStringIgnoringCase('secret', $result->stderr);
        self::assertStringNotContainsString('/app/secret', $result->stderr);
        self::assertStringNotContainsString('Stack trace', $result->stderr);
    }

    /** @return iterable<string, array{string, string}> */
    public static function failingFaults(): iterable
    {
        yield 'warning' => ['warning', 'ErrorException'];
        yield 'notice' => ['notice', 'ErrorException'];
        yield 'deprecation' => ['deprecated', 'ErrorException'];
        yield 'exception' => ['throw', 'RuntimeException'];
        yield 'type error' => ['typeerror', 'TypeError'];
    }

    public function testASuppressedWarningAndNormalOutputAreNotFailures(): void
    {
        foreach (['suppressed', 'ok'] as $name) {
            $result = $this->fault($name);

            self::assertSame([0, '{"rows":[]}', ''], [$result->exitCode, $result->stdout, $result->stderr], $name);
        }
    }
}
