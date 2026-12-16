<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use RuntimeException;

/** The database is not verifiably a disposable test database; nothing destructive may run. */
final class TestDatabaseRefused extends RuntimeException
{
}
