<?php

declare(strict_types=1);

/*
 * Minimal fake PostgreSQL server for one purpose: a connection that succeeds but whose
 * first query fails with a distinctive driver message. Prints the listening port on the
 * first line of stdout, serves a single connection, then exits.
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

// Startup (answering SSL and GSS encryption requests with "no" first).
while (true) {
    $length = unpack('N', $read($connection, 4))[1];
    $code = unpack('N', $read($connection, $length - 4))[1];
    if ($code !== 80877103 && $code !== 80877104) {   // not an SSL or GSS encryption request
        break;
    }
    fwrite($connection, 'N');
}
fwrite($connection, 'R' . pack('N', 8) . pack('N', 0));   // AuthenticationOk
fwrite($connection, 'Z' . pack('N', 5) . 'I');            // ReadyForQuery

while (true) {
    $type = $read($connection, 1);
    $length = unpack('N', $read($connection, 4))[1];
    $read($connection, $length - 4);
    if ($type === 'X') {
        exit(0);
    }
    if ($type === 'Q') {
        $fields = "SERROR\0VERROR\0CXX000\0MSECRET-driver-message-8f3a\0\0";
        fwrite($connection, 'E' . pack('N', 4 + strlen($fields)) . $fields);
        fwrite($connection, 'Z' . pack('N', 5) . 'I');
    }
}
