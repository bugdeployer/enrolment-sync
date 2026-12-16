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
 *
 * Partial writes are continued. When a write returns without progress (as a
 * non-blocking stream does), it is retried after waiting for the stream to
 * become writable, and abandoned after repeated waits (about five seconds)
 * without any progress.
 *
 * Limitation: this bounds consecutive zero-progress writes, not the duration of
 * a single blocking fwrite(). On a blocking stream whose reader has stopped
 * reading, fwrite() can block indefinitely and no timeout applies. Stream
 * timeouts are deliberately not handled here; revisit when streamed import
 * results are implemented.
 */
final class Output
{
    private const MAX_CONSECUTIVE_STALLS = 5;
    private const STALL_WAIT_SECONDS = 1;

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
        $this->writeAll($this->stdout, $data);
    }

    /** Best effort: failures to write diagnostics are ignored. */
    public function err(string $data): void
    {
        try {
            $this->writeAll($this->stderr, $data);
        } catch (Throwable) {
            // stderr itself is unavailable; there is nowhere left to report to.
        }
    }

    /**
     * @param resource $stream
     * @throws OutputException
     */
    private function writeAll($stream, string $data): void
    {
        $length = strlen($data);
        $offset = 0;
        $stalls = 0;

        while ($offset < $length) {
            try {
                $written = fwrite($stream, substr($data, $offset));
            } catch (ErrorException | TypeError) {
                throw new OutputException('The output stream could not be written.');
            }

            if ($written === false) {
                throw new OutputException('The output stream could not be written.');
            }
            if ($written === 0) {
                if (++$stalls >= self::MAX_CONSECUTIVE_STALLS) {
                    throw new OutputException('The output stream made no progress.');
                }
                $this->waitUntilWritable($stream);
                continue;
            }

            $stalls = 0;
            $offset += $written;
        }
    }

    /**
     * @param resource $stream
     */
    private function waitUntilWritable($stream): void
    {
        try {
            $read = null;
            $write = [$stream];
            $except = null;
            if (stream_select($read, $write, $except, self::STALL_WAIT_SECONDS) === false) {
                usleep(1000);
            }
        } catch (Throwable) {
            // Streams that cannot be select()ed fall back to a short pause.
            usleep(1000);
        }
    }
}
