<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure\Config;

use RuntimeException;

/** The message never contains configuration values, only variable names. */
final class ConfigurationException extends RuntimeException
{
}
