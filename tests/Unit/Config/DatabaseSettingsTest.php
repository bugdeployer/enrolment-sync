<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Config;

use EnrolmentSync\Infrastructure\Config\ConfigurationException;
use EnrolmentSync\Infrastructure\Config\DatabaseSettings;
use PHPUnit\Framework\TestCase;

final class DatabaseSettingsTest extends TestCase
{
    private const COMPLETE = ['DB_HOST' => 'h', 'DB_PORT' => '5432', 'DB_NAME' => 'n', 'DB_USER' => 'u', 'DB_PASSWORD' => 'hunter2-value'];

    public function testReadsCompleteConfiguration(): void
    {
        $settings = DatabaseSettings::fromEnvironment(self::COMPLETE);

        self::assertSame(['h', '5432', 'n', 'u'], [$settings->host, $settings->port, $settings->name, $settings->user]);
    }

    public function testMissingOrEmptyVariablesAreRejectedByNameOnly(): void
    {
        foreach (array_keys(self::COMPLETE) as $variable) {
            foreach ([false, ''] as $bad) {
                $environment = [$variable => $bad] + self::COMPLETE;
                try {
                    DatabaseSettings::fromEnvironment($environment);
                    self::fail($variable . ' should be required');
                } catch (ConfigurationException $e) {
                    self::assertStringContainsString($variable, $e->getMessage());
                    self::assertStringNotContainsString('hunter2-value', $e->getMessage());
                }
            }
        }
    }

    public function testAMissingKeyIsRejected(): void
    {
        $environment = self::COMPLETE;
        unset($environment['DB_HOST']);

        $this->expectException(ConfigurationException::class);

        DatabaseSettings::fromEnvironment($environment);
    }
}
