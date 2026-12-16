<?php

declare(strict_types=1);

namespace EnrolmentSync\Delivery\Cli;

use RuntimeException;

/** Standard output could not be written completely (closed pipe, full disk, no progress). */
final class OutputException extends RuntimeException
{
}
