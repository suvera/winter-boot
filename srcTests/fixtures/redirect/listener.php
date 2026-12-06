<?php

declare(strict_types=1);

// Test listener for StreamTransportRedirectTest (not a test itself):
//   php listener.php <portFile> <logFile> [redirectTo]
// Accepts connections until killed. With redirectTo it answers every request
// with 302 Location: redirectTo; without it, it appends each request head to
// logFile and answers 200.
[$_, $portFile, $logFile] = $argv;
$redirect = $argv[3] ?? null;
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    exit(1);
}
$name = stream_socket_get_name($server, false);
file_put_contents($portFile, substr($name, strrpos($name, ':') + 1));
while (true) {
    $conn = @stream_socket_accept($server, 30);
    if ($conn === false) {
        continue;
    }
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && ($line = fgets($conn)) !== false) {
        $head .= $line;
    }
    if ($redirect !== null) {
        fwrite($conn, "HTTP/1.1 302 Found\r\nLocation: $redirect\r\nContent-Length: 5\r\nConnection: close\r\n\r\nmoved");
    } else {
        file_put_contents($logFile, $head, FILE_APPEND);
        fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 6\r\nConnection: close\r\n\r\ntarget");
    }
    fclose($conn);
}
