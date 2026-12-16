<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Contract;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Properties of the Compose `test` runner that keep application secrets out of reach.
 *
 * The runner is identified by an explicit marker (TEST_RUNNER=compose-test-runner, set by the
 * `test` service in docker-compose.yml), not by the database settings under test. Outside the
 * runner these tests skip; inside it they have no skip path, so missing, empty or inconsistent
 * settings are failures, and phpunit.xml.dist sets failOnSkipped so an unexpected skip fails the run.
 *
 * Assertions about credentials are boolean with fixed messages that name variables only, so a
 * failure can never print a credential value.
 */
final class TestRunnerIsolationTest extends TestCase
{
    private const RUNNER_MARKER = 'compose-test-runner';
    private const APPROVED_TEST_HOST = 'db-test';
    /** Everything the `test` service mounts under /app (docker-compose.yml). */
    private const ALLOWED_ROOT_ENTRIES = ['bin', 'phpunit.xml.dist', 'public', 'sample', 'src', 'tests', 'vendor'];
    private const PARTS = ['HOST', 'PORT', 'NAME', 'USER', 'PASSWORD'];

    protected function setUp(): void
    {
        if (getenv('TEST_RUNNER') !== self::RUNNER_MARKER) {
            self::markTestSkipped('Not running inside the designated Compose test runner (TEST_RUNNER marker absent).');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function databaseVariables(): iterable
    {
        foreach (self::PARTS as $part) {
            yield 'TEST_DB_' . $part => ['TEST_DB_' . $part];
            yield 'DB_' . $part => ['DB_' . $part];
        }
    }

    #[DataProvider('databaseVariables')]
    public function testEveryDatabaseSettingIsPresentAndNotEmpty(string $variable): void
    {
        $value = getenv($variable);

        self::assertTrue($value !== false && $value !== '', $variable . ' must be set and not empty in the test runner');
    }

    public function testApplicationSettingsAreTheTestSettings(): void
    {
        foreach (self::PARTS as $part) {
            $test = getenv('TEST_DB_' . $part);
            $application = getenv('DB_' . $part);

            // Presence first: two missing variables must never "match" because both are false.
            self::assertTrue($test !== false && $test !== '', 'TEST_DB_' . $part . ' must be set and not empty');
            self::assertTrue($application !== false && $application !== '', 'DB_' . $part . ' must be set and not empty');
            self::assertTrue($application === $test, 'DB_' . $part . ' must equal TEST_DB_' . $part . ' in the test runner');
        }
    }

    public function testTheTestDatabaseHostIsTheComposeTestService(): void
    {
        self::assertTrue(getenv('TEST_DB_HOST') === self::APPROVED_TEST_HOST, 'TEST_DB_HOST must be ' . self::APPROVED_TEST_HOST);
        self::assertTrue(getenv('DB_HOST') === self::APPROVED_TEST_HOST, 'DB_HOST must be ' . self::APPROVED_TEST_HOST);
    }

    public function testTheProjectRootExposesOnlyTheApprovedMounts(): void
    {
        $root = dirname(__DIR__, 2);
        $entries = array_values(array_diff((array) scandir($root), ['.', '..']));
        $unexpected = array_values(array_diff($entries, self::ALLOWED_ROOT_ENTRIES));

        self::assertSame([], $unexpected, 'only the approved mounts may exist in the project root (a whole-checkout mount exposes more)');
    }

    public function testApplicationCredentialFilesAreInaccessible(): void
    {
        $root = dirname(__DIR__, 2);

        self::assertSame([], glob($root . '/.env*') ?: [], 'no .env file may be visible in the runner');
        self::assertFalse(is_readable($root . '/.env'), '.env must not be readable');
        self::assertDirectoryDoesNotExist($root . '/.git');
        self::assertFileDoesNotExist($root . '/docker-compose.yml');
    }
}
