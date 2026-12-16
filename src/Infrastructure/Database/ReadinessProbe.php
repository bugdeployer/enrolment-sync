<?php

declare(strict_types=1);

namespace EnrolmentSync\Infrastructure\Database;

interface ReadinessProbe
{
    /**
     * True when the database accepts a connection and answers a trivial query.
     * Must be bounded in time and must not expose driver messages.
     */
    public function isReady(): bool;
}
