<?php

declare(strict_types=1);

namespace EnrolmentSync\Delivery\Cli;

use ErrorException;
use Throwable;
use TypeError;

/**
 * The only place the CLI writes to stdout and stderr, keeping the two strictly
 * separate. stdout writes are checked and complete or throw; stderr writes are
 * best effort so error reporting can never fail recursively.
 */
final class Output
{
    private const MAX_CONSECUTIVE_STALLS = 3;

    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(private $stdout, private $stderr)
    {
    }

    /**
     * @throws OutputException when the data cannot be written completely
     */
    public function out(string $data): void
    {
        $length = strlen($data);
        $offset = 0;
        $stalls = 0;

        while ($offset < $length) {
            try {
                $written = fwrite($this->stdout, substr($data, $offset));
            } catch (ErrorException | TypeError) {
                throw new OutputException('Standard output could not be written.');
            }

            if ($written === false) {
                throw new OutputException('Standard output could not be written.');
            }
            if ($written === 0) {
                // A partial write is continued; repeated zero-byte writes mean no progress.
                if (++$stalls >= self::MAX_CONSECUTIVE_STALLS) {
                    throw new OutputException('Standard output made no progress.');
                }
                usleep(1000);
                continue;
            }

            $stalls = 0;
            $offset += $written;
        }
    }

    /** Best effort: failures to write diagnostics are ignored. */
    public function err(string $data): void
    {
        try {
            $length = strlen($data);
            $offset = 0;
            $stalls = 0;
            while ($offset < $length) {
                $written = fwrite($this->stderr, substr($data, $offset));
                if ($written === false) {
                    return;
                }
                if ($written === 0) {
                    if (++$stalls >= self::MAX_CONSECUTIVE_STALLS) {
                        return;
                    }
                    usleep(1000);
                    continue;
                }
                $stalls = 0;
                $offset += $written;
            }
        } catch (Throwable) {
            // stderr itself is unavailable; there is nowhere left to report to.
        }
    }
}
