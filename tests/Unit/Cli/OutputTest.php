<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit\Cli;

use EnrolmentSync\Delivery\Cli\Output;
use EnrolmentSync\Delivery\Cli\OutputException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class OutputTest extends TestCase
{
    public function testWritesToStdoutAndStderrSeparately(): void
    {
        [$out, $err] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        $output = new Output($out, $err);

        $output->out('data');
        $output->err('diagnostic');

        rewind($out);
        rewind($err);
        self::assertSame('data', stream_get_contents($out));
        self::assertSame('diagnostic', stream_get_contents($err));
    }

    public function testClosedStdoutIsAnOutputFailure(): void
    {
        $closed = fopen('php://memory', 'w');
        fclose($closed);

        $this->expectException(OutputException::class);

        (new Output($closed, fopen('php://memory', 'w')))->out('data');
    }

    public function testUnavailableStderrNeverThrows(): void
    {
        $closed = fopen('php://memory', 'w');
        fclose($closed);

        $this->expectNotToPerformAssertions();

        (new Output(fopen('php://memory', 'w'), $closed))->err('lost diagnostic');
    }

    public function testPartialWritesToASlowNonBlockingReaderAreContinuedUntilComplete(): void
    {
        $sink = tempnam(sys_get_temp_dir(), 'sink');
        $payload = str_repeat('0123456789abcdef', 100_000); // larger than a pipe buffer
        $process = proc_open(['sh', '-c', 'sleep 0.3; cat > "$1"', 'sh', $sink], [0 => ['pipe', 'r']], $pipes);
        stream_set_blocking($pipes[0], false);

        try {
            // Generous retry budget: 200 waits of up to 50 ms; the reader starts after 0.3 s.
            (new Output($pipes[0], fopen('php://memory', 'w'), 200, 50_000))->out($payload);
        } finally {
            fclose($pipes[0]);
            proc_close($process);
        }

        self::assertSame(md5($payload), md5_file($sink));
        unlink($sink);
    }

    public function testNoProgressOnANonBlockingStreamEndsInAnOutputFailure(): void
    {
        $process = proc_open(['sleep', '10'], [0 => ['pipe', 'r']], $pipes);
        stream_set_blocking($pipes[0], false);

        try {
            $this->expectException(OutputException::class);

            (new Output($pipes[0], fopen('php://memory', 'w'), 3, 1_000))->out(str_repeat('x', 1_000_000));
        } finally {
            proc_terminate($process);
            fclose($pipes[0]);
            proc_close($process);
        }
    }

    public function testRejectsOutOfRangeTunables(): void
    {
        $stream = fopen('php://memory', 'w');

        foreach ([[0, 1000], [10_001, 1000], [3, -1], [3, 10_000_001]] as [$stalls, $wait]) {
            try {
                new Output($stream, $stream, $stalls, $wait);
                self::fail('An out-of-range tunable must be rejected.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
