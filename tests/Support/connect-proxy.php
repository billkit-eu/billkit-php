<?php

declare(strict_types=1);

// A minimal HTTP CONNECT proxy, used by CurlEventStreamTest to put a real
// proxy between curl and the local API stand-in. It answers each CONNECT
// with its own complete header block ("200 Connection established" plus a
// Proxy-Agent header) before tunnelling bytes both ways, which is exactly
// the block the SDK must not mistake for the API's response.
//
// One tunnel at a time, which is all the tests need. Prints its address on
// the first line of stdout, then serves until killed.

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}\n");
    exit(1);
}
fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
fflush(STDOUT);

while (true) {
    $client = @stream_socket_accept($server, 60);
    if ($client === false) {
        continue;
    }
    $request = '';
    while (!str_contains($request, "\r\n\r\n")) {
        $byte = fread($client, 1);
        if ($byte === '' || $byte === false) {
            break;
        }
        $request .= $byte;
    }
    if (preg_match('~^CONNECT (\S+):(\d+) ~', $request, $m) !== 1) {
        fwrite($client, "HTTP/1.1 405 Method Not Allowed\r\nContent-Length: 0\r\n\r\n");
        fclose($client);
        continue;
    }
    $upstream = @stream_socket_client("tcp://{$m[1]}:{$m[2]}", $errno, $errstr, 5);
    if ($upstream === false) {
        fwrite($client, "HTTP/1.1 502 Bad Gateway\r\nContent-Length: 0\r\n\r\n");
        fclose($client);
        continue;
    }
    fwrite($client, "HTTP/1.1 200 Connection established\r\nProxy-Agent: billkit-test-proxy\r\n\r\n");
    stream_set_blocking($client, false);
    stream_set_blocking($upstream, false);
    while (true) {
        $read = [$client, $upstream];
        $write = null;
        $except = null;
        if (@stream_select($read, $write, $except, 30) === false) {
            break;
        }
        $closed = false;
        foreach ($read as $side) {
            $data = fread($side, 65536);
            if (($data === '' || $data === false) && feof($side)) {
                $closed = true;
                break;
            }
            fwrite($side === $client ? $upstream : $client, (string) $data);
        }
        if ($closed) {
            break;
        }
    }
    fclose($client);
    fclose($upstream);
}
