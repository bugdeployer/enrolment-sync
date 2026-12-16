<?php

declare(strict_types=1);

/*
 * A minimal PostgreSQL protocol fixture that completes the startup handshake, answers every
 * simple query with SET-style completions, and records each simple query text as a "QUERY: ..."
 * line on stdout. Extended-protocol (prepared statement) requests are answered with an error
 * that carries a distinctive message. First stdout line: the loopback port. One connection,
 * finite lifetime, so it can never keep a test hanging.
 */

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    exit(1);
}
fwrite(STDOUT, substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1) . "\n");
fflush(STDOUT);

$connection = stream_socket_accept($server, 20);
if ($connection === false) {
    exit(1);
}
stream_set_timeout($connection, 20);

$read = static function ($stream, int $length): string {
    $data = '';
    while (strlen($data) < $length) {
        $chunk = fread($stream, $length - strlen($data));
        if ($chunk === false || $chunk === '') {
            exit(0);
        }
        $data .= $chunk;
    }

    return $data;
};
$message = static fn (string $type, string $body): string => $type . pack('N', 4 + strlen($body)) . $body;

while (true) {   // startup, refusing SSL and GSS encryption requests
    $length = unpack('N', $read($connection, 4))[1];
    $code = unpack('N', $read($connection, $length - 4))[1];
    if ($code !== 80877103 && $code !== 80877104) {
        break;
    }
    fwrite($connection, 'N');
}
fwrite($connection, $message('R', pack('N', 0)));   // AuthenticationOk
fwrite($connection, $message('Z', 'I'));            // ReadyForQuery

$failed = false;
while (true) {
    $type = $read($connection, 1);
    $length = unpack('N', $read($connection, 4))[1];
    $body = $length > 4 ? $read($connection, $length - 4) : '';
    if ($type === 'X') {
        exit(0);
    }
    if ($type === 'Q') {
        $text = rtrim($body, "\0");
        fwrite(STDOUT, 'QUERY: ' . $text . "\n");
        fflush(STDOUT);
        foreach (array_filter(explode(';', $text), static fn (string $s): bool => trim($s) !== '') as $unused) {
            fwrite($connection, $message('C', "SET\0"));
        }
        fwrite($connection, $message('Z', 'I'));
    } elseif ($type === 'P' && !$failed) {
        $failed = true;
        $fields = "SERROR\0VERROR\0CXX000\0MSECRET-driver-message-8f3a\0\0";
        fwrite($connection, $message('E', $fields));
    } elseif ($type === 'S') {
        $failed = false;
        fwrite($connection, $message('Z', 'I'));
    }
}
