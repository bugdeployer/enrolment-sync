<?php

declare(strict_types=1);

/*
 * A TCP server that accepts connections and then deliberately says nothing, so a PostgreSQL client
 * (libpq) is left waiting for the server's reply. First line of stdout: the loopback port. One
 * "ACCEPTED" line per accepted connection is the evidence that the client really connected.
 * Its own lifetime is finite (argument 1, seconds), independent of the test that starts it.
 */

$lifetime = (int) ($argv[1] ?? 12);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    exit(1);
}
fwrite(STDOUT, substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1) . "\n");
fflush(STDOUT);

$clients = [];
$deadline = microtime(true) + $lifetime;
while (microtime(true) < $deadline) {
    $read = [$server];
    $write = $except = null;
    if (stream_select($read, $write, $except, 0, 200_000) > 0) {
        $client = stream_socket_accept($server, 1);
        if ($client !== false) {
            $clients[] = $client;   // held open and never answered
            fwrite(STDOUT, "ACCEPTED\n");
            fflush(STDOUT);
        }
    }
}
exit(0);
