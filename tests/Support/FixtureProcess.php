<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use RuntimeException;

/**
 * A fixture server started as a child PHP process (tests/Fixtures). It reports its loopback port
 * on its first stdout line and has its own finite lifetime; stop() always terminates it.
 */
final class FixtureProcess
{
    /** @var resource */
    private $process;
    /** @var resource */
    private $stdout;
    private string $buffer = '';

    /**
     * @param resource $process
     * @param resource $stdout
     */
    private function __construct($process, $stdout)
    {
        $this->process = $process;
        $this->stdout = $stdout;
    }

    /**
     * @param list<string> $arguments
     */
    public static function start(string $fixture, array $arguments = []): self
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Fixtures/' . $fixture, ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            throw new RuntimeException('The fixture could not be started.');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);

        return new self($process, $pipes[1]);
    }

    /** The loopback port the fixture announced. */
    public function port(float $timeoutSeconds = 10.0): string
    {
        $deadline = microtime(true) + $timeoutSeconds;
        while (microtime(true) < $deadline) {
            $lines = $this->lines();
            if ($lines !== []) {
                if (preg_match('/^\d+$/', $lines[0]) !== 1) {
                    throw new RuntimeException('The fixture did not announce a port.');
                }

                return $lines[0];
            }
            usleep(20_000);
        }

        throw new RuntimeException('The fixture did not announce its port in time.');
    }

    /**
     * Every complete stdout line received so far (the port line first).
     *
     * @return list<string>
     */
    public function lines(): array
    {
        $this->buffer .= (string) stream_get_contents($this->stdout);
        $complete = substr($this->buffer, 0, (int) strrpos($this->buffer, "\n") + 1);

        return $complete === '' ? [] : explode("\n", rtrim($complete, "\n"));
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }
        if (is_resource($this->stdout)) {
            fclose($this->stdout);
        }
    }
}
