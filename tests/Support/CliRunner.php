<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use RuntimeException;

/**
 * Runs a command with stdout and stderr captured separately, a hard deadline and
 * a minimal environment (the child does not inherit test database credentials).
 */
final class CliRunner
{
    public function __construct(private readonly string $workingDirectory, private readonly int $timeoutSeconds = 20)
    {
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     */
    public function run(array $command, array $environment = []): CliResult
    {
        return $this->execute($command, $environment);
    }

    /** Runs a POSIX shell command line, for redirections such as `>&-` and `2>&-`. */
    public function shell(string $commandLine): CliResult
    {
        return $this->execute(['sh', '-c', $commandLine], []);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     */
    private function execute(array $command, array $environment): CliResult
    {
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->workingDirectory,
            ['PATH' => (string) getenv('PATH')] + $environment
        );
        if (!is_resource($process)) {
            throw new RuntimeException('The process could not be started.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $err = '';
        $deadline = microtime(true) + $this->timeoutSeconds;

        try {
            while (true) {
                $out .= (string) stream_get_contents($pipes[1]);
                $err .= (string) stream_get_contents($pipes[2]);
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                if (microtime(true) > $deadline) {
                    proc_terminate($process, 9);
                    throw new RuntimeException('The process exceeded its deadline.');
                }
                usleep(2000);
            }
            $out .= (string) stream_get_contents($pipes[1]);
            $err .= (string) stream_get_contents($pipes[2]);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
        }

        // proc_get_status reports the real exit code once; proc_close then returns -1.
        $exitCode = $status['exitcode'] >= 0 ? $status['exitcode'] : $exit;

        return new CliResult($exitCode, $out, $err);
    }
}
