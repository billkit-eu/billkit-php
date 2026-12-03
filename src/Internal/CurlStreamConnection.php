<?php

declare(strict_types=1);

namespace BillKit\Internal;

use BillKit\Exception\ApiConnectionException;
use BillKit\Exception\ApiTimeoutException;

/**
 * An event stream read incrementally through curl's multi interface.
 *
 * `curl_exec()` only returns once a body ends, and an event stream is meant
 * not to. The multi interface hands control back between network reads, so
 * the body arrives in pieces through `CURLOPT_WRITEFUNCTION` and the caller's
 * generator can yield each frame as it completes.
 *
 * Its own handle, never the transport's shared one: the stream holds it open
 * for hours, and the ordinary calls a caller makes from inside the loop body
 * (retrieving the customer an event names, say) need theirs meanwhile.
 *
 * Two clocks bound it. The response headers must arrive within the client's
 * timeout. After that there is no overall limit, since the stream is meant to
 * stay open, but `read()` gives up on a socket that has sent no bytes at all
 * for `$stallSeconds`, and the clock only runs inside `read()`: time the
 * caller spends on an event is not silence from the server.
 *
 * @internal
 */
final class CurlStreamConnection implements StreamConnection
{
    /** Longest single wait in curl_multi_select, so the stall clock is checked often. */
    private const SELECT_SECONDS = 1.0;

    private \CurlMultiHandle $multi;
    private \CurlHandle $handle;
    private string $buffer = '';
    private float $lastByteAt;
    private bool $done = false;
    private int $result = CURLE_OK;
    private int $status = 0;
    /** @var array<string, string> */
    private array $headers = [];
    private bool $headersDone = false;
    private bool $closed = false;

    /**
     * @param list<string>             $headerLines
     * @param \Closure(string): string $sanitise     strips query strings from curl's messages
     * @param array<int, mixed>        $curlOptions  applied last (a test seam)
     */
    private function __construct(
        string $url,
        array $headerLines,
        int $connectTimeoutMs,
        private readonly \Closure $sanitise,
        array $curlOptions = [],
    ) {
        \assert($url !== '');
        $handle = curl_init();
        if ($handle === false) {
            throw new ApiConnectionException('BillKit: failed to initialise curl.');
        }
        $this->handle = $handle;
        $this->multi = curl_multi_init();
        $this->lastByteAt = self::now();

        curl_setopt_array($this->handle, [
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_CONNECTTIMEOUT_MS => $connectTimeoutMs,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // No CURLOPT_ACCEPT_ENCODING: the request says identity, because a
            // proxy that compresses an event stream buffers it into clumps.
            // No CURLOPT_TIMEOUT either: the body is meant to stay open.
            CURLOPT_FOLLOWLOCATION => false,
            // Through an HTTPS proxy, curl hands the proxy's own
            // "200 Connection established" block to the header callback
            // before the API's response, and that block used to be taken
            // for the API's answer: a 401 or 400 that followed was never
            // read as one. onHeader() also refuses such a block, for a
            // libcurl that ignores this option.
            CURLOPT_SUPPRESS_CONNECT_HEADERS => true,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_HEADERFUNCTION => function (\CurlHandle $ch, string $line): int {
                $this->onHeader($ch, $line);

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($_ch, string $data): int {
                $this->buffer .= $data;
                $this->lastByteAt = self::now();

                return strlen($data);
            },
        ]);
        if ($curlOptions !== []) {
            curl_setopt_array($this->handle, $curlOptions);
        }
        curl_multi_add_handle($this->multi, $this->handle);
    }

    /**
     * Connect and wait for the response headers.
     *
     * @param list<string>             $headerLines
     * @param \Closure(string): string $sanitise
     * @param array<int, mixed>        $curlOptions applied last (a test seam)
     *
     * @throws ApiConnectionException when the connection fails or the headers take too long
     */
    public static function open(
        string $url,
        array $headerLines,
        int $connectTimeoutMs,
        float $headerTimeoutSeconds,
        \Closure $sanitise,
        array $curlOptions = [],
    ): self {
        $conn = new self($url, $headerLines, $connectTimeoutMs, $sanitise, $curlOptions);
        try {
            $deadline = self::now() + $headerTimeoutSeconds;
            $conn->pump(0.0);
            while (!$conn->headersDone && !$conn->done) {
                $remaining = $deadline - self::now();
                if ($remaining <= 0) {
                    throw new ApiTimeoutException(sprintf(
                        'BillKit: the event stream sent no response headers within %s seconds.',
                        rtrim(rtrim(number_format($headerTimeoutSeconds, 3, '.', ''), '0'), '.'),
                    ));
                }
                $conn->pump(min($remaining, self::SELECT_SECONDS));
            }
            if (!$conn->headersDone) {
                $conn->throwIfFailed();
                // A transfer that ended cleanly without a header block is not
                // a response the SDK can read.
                throw new ApiConnectionException('BillKit: the event stream ended before its response headers.');
            }
        } catch (\Throwable $err) {
            $conn->close();

            throw $err;
        }
        $conn->lastByteAt = self::now();

        return $conn;
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return array<string, string> response headers, names lowercased */
    public function headers(): array
    {
        return $this->headers;
    }

    public function read(float $stallSeconds): ?string
    {
        // The stall clock starts no earlier than this call. Bytes that
        // arrived while the caller was busy with the previous event are
        // still waiting in the socket, unread, because only pump() reads
        // it; measuring from the last byte *read* counted the caller's own
        // time as the server's silence and dropped a healthy connection.
        $enteredAt = self::now();
        while (true) {
            if ($this->buffer !== '') {
                $chunk = $this->buffer;
                $this->buffer = '';

                return $chunk;
            }
            if ($this->closed) {
                return null;
            }
            if ($this->done) {
                $this->throwIfFailed();

                return null;
            }
            $idle = self::now() - max($this->lastByteAt, $enteredAt);
            if ($idle >= $stallSeconds) {
                throw new StreamStalledException(sprintf(
                    'BillKit: the event stream sent nothing for %d seconds, so the connection was dropped.',
                    (int) round($stallSeconds),
                ));
            }
            $this->pump(min($stallSeconds - $idle, self::SELECT_SECONDS));
        }
    }

    /**
     * The rest of the body, for an error response: bounded by `$timeoutSeconds`
     * so a server that answers 4xx and then stalls cannot hang the caller.
     */
    public function readAll(float $timeoutSeconds): string
    {
        $deadline = self::now() + $timeoutSeconds;
        while (!$this->done && !$this->closed && self::now() < $deadline) {
            $this->pump(min($deadline - self::now(), self::SELECT_SECONDS));
        }
        $body = $this->buffer;
        $this->buffer = '';

        return $body;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        curl_multi_remove_handle($this->multi, $this->handle);
        curl_multi_close($this->multi);
    }

    /** One round of network work: wait up to `$wait` seconds for activity, then run curl. */
    private function pump(float $wait): void
    {
        if ($wait > 0) {
            $selected = curl_multi_select($this->multi, $wait);
            if ($selected === -1) {
                // No descriptors to wait on yet (curl is mid-resolve); back
                // off briefly rather than spin.
                usleep((int) min($wait * 1_000_000, 10_000));
            }
        }
        $running = 0;
        do {
            $code = curl_multi_exec($this->multi, $running);
        } while ($code === CURLM_CALL_MULTI_PERFORM);
        while (($info = curl_multi_info_read($this->multi)) !== false) {
            if ($info['handle'] === $this->handle) {
                $this->done = true;
                $this->result = is_int($info['result']) ? $info['result'] : CURLE_RECV_ERROR;
            }
        }
    }

    private function onHeader(\CurlHandle $ch, string $line): void
    {
        $trimmed = trim($line);
        if (preg_match('~^HTTP/[\d.]+\s+(\d{3})~', $trimmed, $m) === 1) {
            // A new status line starts a new header block (after a 100
            // Continue, say), so what came before it belongs to another one.
            $this->status = (int) $m[1];
            $this->headers = [];

            return;
        }
        if ($trimmed === '') {
            // A block ends. It is the response only once curl says the
            // server answered: through a proxy, the CONNECT reply is a
            // complete block of its own ("200 Connection established")
            // while CURLINFO_RESPONSE_CODE is still 0.
            if ($this->status >= 200 && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 0) {
                $this->headersDone = true;
            } else {
                $this->status = 0;
                $this->headers = [];
            }

            return;
        }
        $idx = strpos($trimmed, ':');
        if ($idx !== false) {
            $this->headers[strtolower(trim(substr($trimmed, 0, $idx)))] = trim(substr($trimmed, $idx + 1));
        }
    }

    private function throwIfFailed(): void
    {
        if ($this->result === CURLE_OK) {
            return;
        }
        $error = curl_error($this->handle);
        $message = $error !== '' ? ($this->sanitise)($error) : curl_strerror($this->result) ?? 'curl request failed';
        if ($this->result === CURLE_OPERATION_TIMEDOUT) {
            throw new ApiTimeoutException($message);
        }

        throw new ApiConnectionException($message);
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
