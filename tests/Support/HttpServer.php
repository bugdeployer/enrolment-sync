<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Support;

use RuntimeException;

/**
 * A temporary single-worker `php -S` server serving a tree's public/index.php. It uses a
 * free loopback port, a minimal environment, and always terminates the process.
 */
final class HttpServer
{
    /** @var resource */
    private $process;
    private string $logFile;

    /**
     * @param resource $process
     */
    private function __construct(private readonly int $port, $process, string $logFile)
    {
        $this->process = $process;
        $this->logFile = $logFile;
    }

    /**
     * @param array<string, string> $environment
     */
    public static function start(string $projectRoot, array $environment): self
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            throw new RuntimeException('No free port could be reserved.');
        }
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $logFile = tempnam(sys_get_temp_dir(), 'httpserver');
        $log = fopen($logFile, 'w');
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', 'public', 'public/index.php'],
            [0 => ['pipe', 'r'], 1 => $log, 2 => $log],
            $pipes,
            $projectRoot,
            ['PATH' => (string) getenv('PATH')] + $environment
        );
        if (!is_resource($process)) {
            throw new RuntimeException('The HTTP server could not be started.');
        }
        fclose($pipes[0]);

        $server = new self($port, $process, $logFile);
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
            if ($socket !== false) {
                fclose($socket);

                return $server;
            }
            usleep(50000);
        }
        $server->stop();

        throw new RuntimeException('The HTTP server did not become ready.');
    }

    public function request(string $method, string $path): HttpResponse
    {
        $context = stream_context_create(['http' => ['method' => $method, 'ignore_errors' => true, 'timeout' => 10]]);
        $body = file_get_contents('http://127.0.0.1:' . $this->port . $path, false, $context);
        if ($body === false || !isset($http_response_header[0])) {
            throw new RuntimeException('The HTTP request failed.');
        }

        preg_match('#^HTTP/\S+\s+(\d{3})#', $http_response_header[0], $match);
        $headers = [];
        foreach (array_slice($http_response_header, 1) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))] = trim($value);
            }
        }

        return new HttpResponse((int) $match[1], $headers, $body);
    }

    /** The server's stderr/stdout, for asserting what was logged. */
    public function log(): string
    {
        return (string) file_get_contents($this->logFile);
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
    }
}
