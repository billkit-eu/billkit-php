<?php

declare(strict_types=1);

// Router for `php -S`, used by CurlEventStreamTest. It plays the two routes
// `events->stream()` calls: the cursor seed and the stream itself. Each
// stream connection sends one event, split across two writes so the client
// has to read incrementally, then goes silent for longer than the test's
// stall timeout, so only the client's watchdog can end the connection in
// time.

$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = (string) parse_url($uri, PHP_URL_PATH);
parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

if ($path === '/v1/events') {
    header('Content-Type: application/json');
    echo json_encode(['object' => 'list', 'data' => [['id' => 'evt_seed']], 'has_more' => false]);

    return;
}

if ($path === '/v1/customers/cus_proxy') {
    http_response_code(404);
    header('Content-Type: application/json');
    header('X-Request-Id: req_real');
    echo json_encode(['error' => [
        'type' => 'invalid_request_error',
        'code' => 'resource_missing',
        'message' => 'No such customer.',
    ]]);

    return;
}

if ($path === '/v1/events/stream') {
    $after = is_string($query['starting_after'] ?? null) ? $query['starting_after'] : '';
    if ($after === 'evt_html') {
        // Something answering in the API's place: a 200, but not a stream.
        header('Content-Type: text/html; charset=utf-8');
        echo '<html><body>Please sign in to the network</body></html>';

        return;
    }
    if ($after === 'evt_slow' || $after === 'evt_s1') {
        // One event, then keep-alives every 0.1 s, then a second event
        // 1.5 s later on the SAME connection. A client that counts its
        // caller's time as silence reconnects in between, from evt_s1, and
        // is answered with evt_reconnected instead.
        header('Content-Type: text/event-stream');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        $send = static function (string $id, string $from): void {
            $event = [
                'id' => $id,
                'object' => 'event',
                'type' => 'customer.created',
                'created' => 1_700_000_000,
                'livemode' => false,
                'data' => ['id' => 'cus_1', 'object' => 'customer', 'resumed_from' => $from],
                'previous_attributes' => null,
            ];
            echo "id: {$id}\nevent: message\ndata: " . json_encode($event) . "\n\n";
            flush();
        };
        if ($after === 'evt_s1') {
            $send('evt_reconnected', $after);
            sleep(4);

            return;
        }
        $send('evt_s1', $after);
        for ($i = 0; $i < 15; $i++) {
            usleep(100_000);
            echo ": keep-alive\n\n";
            flush();
        }
        $send('evt_s2', $after);
        sleep(4);

        return;
    }
    if ($after === 'evt_bad') {
        http_response_code(400);
        header('Content-Type: application/json');
        echo json_encode(['error' => [
            'type' => 'invalid_request_error',
            'code' => 'parameter_invalid',
            'param' => 'starting_after',
            'message' => 'No such event for cursor.',
        ]]);

        return;
    }

    header('Content-Type: text/event-stream');
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    $next = ['evt_seed' => 'evt_1', 'evt_1' => 'evt_2'][$after] ?? 'evt_unexpected';
    $event = [
        'id' => $next,
        'object' => 'event',
        'type' => 'customer.created',
        'created' => 1_700_000_000,
        'livemode' => false,
        'data' => [
            'id' => 'cus_1',
            'object' => 'customer',
            'resumed_from' => $after,
            'accept' => $_SERVER['HTTP_ACCEPT'] ?? '',
            'accept_encoding' => $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '',
        ],
        'previous_attributes' => null,
    ];
    echo ": keep-alive\n\nid: {$next}\nevent: message\n";
    flush();
    usleep(100_000);
    echo 'data: ' . json_encode($event) . "\n\n";
    flush();
    sleep(4);

    return;
}

http_response_code(404);
