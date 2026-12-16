<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Runtime;

use EnrolmentSync\Infrastructure\Runtime\WarningsAsExceptions;
use ErrorException;
use PHPUnit\Framework\TestCase;

/**
 * PHPUnit lowers error_reporting() while a test runs, so the tests that exercise the
 * conversion enable E_ALL themselves (as the CLI and HTTP entry points do) and restore it.
 */
final class WarningsAsExceptionsTest extends TestCase
{
    private int $previousReporting;
    private bool $registered = false;

    protected function setUp(): void
    {
        $this->previousReporting = error_reporting();
    }

    protected function tearDown(): void
    {
        if ($this->registered) {
            restore_error_handler();
        }
        error_reporting($this->previousReporting);
    }

    private function register(): void
    {
        error_reporting(E_ALL);
        (new WarningsAsExceptions())->register();
        $this->registered = true;
    }

    public function testWarningsNoticesAndDeprecationsBecomeErrorExceptions(): void
    {
        $this->register();

        foreach ([E_USER_WARNING, E_USER_NOTICE, E_USER_DEPRECATED] as $severity) {
            try {
                trigger_error('converted', $severity);
                self::fail('An ErrorException was expected for severity ' . $severity);
            } catch (ErrorException $e) {
                self::assertSame($severity, $e->getSeverity());
            }
        }
    }

    public function testAnUndefinedArrayKeyIsConverted(): void
    {
        $this->register();
        $values = [];

        $this->expectException(ErrorException::class);

        $ignored = $values['missing'];
    }

    public function testErrorsSuppressedWithTheAtOperatorAreIgnored(): void
    {
        $this->register();
        $values = [];

        self::assertNull(@$values['missing']);
    }

    public function testHandlerDefersWhenTheSeverityIsMaskedOut(): void
    {
        error_reporting(E_ALL & ~E_USER_NOTICE);

        self::assertFalse((new WarningsAsExceptions())->handle(E_USER_NOTICE, 'masked', __FILE__, __LINE__));
    }

    public function testHandlerThrowsWhenTheSeverityIsEnabled(): void
    {
        error_reporting(E_ALL);

        $this->expectException(ErrorException::class);

        (new WarningsAsExceptions())->handle(E_USER_WARNING, 'enabled', __FILE__, __LINE__);
    }
}
