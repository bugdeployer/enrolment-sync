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
    public const DEFAULT_MAX_STALLS = 5;
    public const DEFAULT_STALL_WAIT_MICROSECONDS = 1_000_000;

    /**
     * @param resource $stdout
     * @param resource $stderr
     * @param int $maxStalls consecutive zero-progress writes tolerated before giving up (1-10000)
     * @param int $stallWaitMicroseconds wait for writability after each stalled write (0-10000000)
     * @throws \InvalidArgumentException for out-of-range tunables
     */
    public function __construct(
        private $stdout,
        private $stderr,
        private readonly int $maxStalls = self::DEFAULT_MAX_STALLS,
        private readonly int $stallWaitMicroseconds = self::DEFAULT_STALL_WAIT_MICROSECONDS
    ) {
        if ($maxStalls < 1 || $maxStalls > 10_000) {
            throw new \InvalidArgumentException('maxStalls must be between 1 and 10000.');
        }
        if ($stallWaitMicroseconds < 0 || $stallWaitMicroseconds > 10_000_000) {
            throw new \InvalidArgumentException('stallWaitMicroseconds must be between 0 and 10000000.');
        }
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
                if (++$stalls >= $this->maxStalls) {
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
            if (stream_select($read, $write, $except, intdiv($this->stallWaitMicroseconds, 1_000_000), $this->stallWaitMicroseconds % 1_000_000) === false) {
                usleep(1000);
            }
        } catch (Throwable) {
            // Streams that cannot be select()ed fall back to a short pause.
            usleep(1000);
        }
    }
}
