<?php

declare(strict_types=1);

namespace BillKit\Internal;

use BillKit\Exception\ApiConnectionException;
use BillKit\Exception\ApiException;
use BillKit\Exception\RateLimitException;
use BillKit\Model\Event;
use BillKit\RequestOptions;
use BillKit\Transport;

/**
 * The reconnect loop behind `$client->events->stream()`.
 *
 * `sdk/AGENTS.md` ("Event stream contract") is the specification, shared by
 * every server client; `billkit listen` in the Go CLI is where most of it was
 * learned. In short: resume from the last event handed over, seed a cursor
 * before the first connection, skip an event a resume sends twice, reconnect
 * on anything transient for as long as the caller keeps iterating, and raise
 * anything the server will keep answering the same way.
 *
 * @internal
 */
final class EventStream
{
    private const PATH = '/v1/events/stream';

    /** How many recently yielded ids are remembered to skip a re-sent event. */
    private const RECENT_IDS = 1024;

    public function __construct(private readonly Transport $transport)
    {
    }

    /**
     * @param array<string, mixed>    $params `type` and `starting_after`
     * @param array<array-key, mixed> $opts
     *
     * @return \Generator<int, Event>
     */
    public function run(array $params, array $opts): \Generator
    {
        $parsed = RequestOptions::parse($opts);
        $logger = $this->transport->logger();
        $loggedUrl = $this->transport->logSafeUrl(self::PATH);
        [$stallSeconds, $stableSeconds] = $this->transport->streamTuning();
        $policy = $this->transport->policyFor($parsed);

        $cursor = $params['starting_after'] ?? null;
        unset($params['starting_after']);
        if ($cursor !== null && !is_string($cursor)) {
            throw new \InvalidArgumentException('BillKit: starting_after is an event id string.');
        }
        if ($cursor === null) {
            // Without a cursor, a reconnect before the first event arrives
            // would start from "now" again and skip whatever was recorded in
            // between. The newest existing event closes that gap.
            $cursor = $this->newestEventId($parsed);
        }

        /** @var array<string, true> $recent */
        $recent = [];
        $connected = false;
        $failures = 0;
        $streamHeaders = ['Accept' => 'text/event-stream', 'Accept-Encoding' => 'identity'];

        while (true) {
            $query = $params;
            if ($cursor !== null) {
                $query['starting_after'] = $cursor;
            }

            $retryAfterMs = null;
            try {
                // Before the first connection the normal retry budget applies
                // and every failure is raised: a wrong key or a bad filter has
                // to fail at start-up, not loop. After it, this loop owns the
                // retrying, one attempt per pass.
                $conn = $this->transport->openStream(
                    self::PATH,
                    $query,
                    $parsed,
                    $streamHeaders,
                    $connected ? 1 : null,
                );
            } catch (ApiConnectionException $err) {
                if (!$connected) {
                    throw $err;
                }
                $this->wait(++$failures, $policy, null, 'connection error', $loggedUrl);
                continue;
            } catch (ApiException $err) {
                $transient = $err->statusCode >= 500 || $err->statusCode === 429;
                if (!$connected || !$transient) {
                    throw $err;
                }
                if ($err instanceof RateLimitException && $err->retryAfter !== null) {
                    $retryAfterMs = $err->retryAfter * 1000;
                }
                $this->wait(++$failures, $policy, $retryAfterMs, 'HTTP ' . $err->statusCode, $loggedUrl);
                continue;
            }

            $connected = true;
            $openedAt = hrtime(true) / 1e9;
            $logger->debug('BillKit stream opened', ['url' => $loggedUrl]);
            $parser = new SseParser();
            $reason = 'end of stream';
            $now = false;
            try {
                while (($chunk = $conn->read($stallSeconds)) !== null) {
                    foreach ($parser->feed($chunk) as $frame) {
                        if ($frame->event === 'message') {
                            $event = $this->decode($frame);
                            $id = is_string($event['id'] ?? null) ? $event['id'] : $frame->id;
                            if ($id !== null) {
                                if (isset($recent[$id])) {
                                    continue;
                                }
                                $recent[$id] = true;
                                if (count($recent) > self::RECENT_IDS) {
                                    unset($recent[array_key_first($recent)]);
                                }
                                $cursor = $id;
                            }

                            yield Event::constructFrom($event);
                        } elseif ($frame->event === 'timeout') {
                            $reason = 'server timeout';
                            $now = true;

                            break 2;
                        } elseif ($frame->event === 'unauthorized') {
                            throw ApiException::fromResponse(401, [
                                'error' => [
                                    'type' => 'authentication_error',
                                    'message' => self::frameMessage(
                                        $frame->data,
                                        'This API key is no longer valid. The event stream has ended.',
                                    ),
                                ],
                            ]);
                        }
                        // Any other event name is one this SDK does not know
                        // yet; the server may add one.
                    }
                }
            } catch (StreamStalledException) {
                $reason = 'stalled';
            } catch (ApiConnectionException) {
                $reason = 'connection error';
            } finally {
                $conn->close();
            }

            $logger->debug('BillKit stream ended', ['url' => $loggedUrl, 'reason' => $reason]);
            $lasted = hrtime(true) / 1e9 - $openedAt >= $stableSeconds;
            if ($lasted) {
                $failures = 0;
            }
            if ($now && $lasted) {
                // The server's hourly ceiling, not a fault: straight back in.
                // A timeout soon after connecting is the server shedding a
                // stream that fell behind, and is backed off like any short
                // connection.
                continue;
            }
            $this->wait(++$failures, $policy, null, $reason, $loggedUrl);
        }
    }

    /**
     * The newest event's id, or null for an account with none yet.
     */
    private function newestEventId(RequestOptions $opts): ?string
    {
        $page = $this->transport->request('GET', '/v1/events', ['limit' => 1], null, $opts);
        $first = is_array($page['data'] ?? null) ? ($page['data'][0] ?? null) : null;
        $id = is_array($first) ? ($first['id'] ?? null) : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * A `message` frame's event. A frame that is not a JSON object is raised
     * rather than skipped: skipping loses the event, and a resume would only
     * fetch the same frame again.
     *
     * @return array<string, mixed>
     */
    private function decode(SseFrame $frame): array
    {
        try {
            $decoded = json_decode($frame->data, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $decoded = null;
        }
        if (!is_array($decoded) || !str_starts_with(ltrim($frame->data), '{')) {
            throw new ApiException(
                'BillKit: the event stream sent an event that is not a JSON object'
                . ($frame->id !== null ? " ({$frame->id})" : '') . '.',
                200,
                httpBody: $frame->data,
            );
        }
        $out = [];
        foreach ($decoded as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    private function wait(int $failures, \BillKit\RetryPolicy $policy, ?float $retryAfterMs, string $reason, string $url): void
    {
        $delay = $policy->backoffForMs($failures + 1);
        if ($retryAfterMs !== null) {
            $delay = max($delay, $retryAfterMs);
        }
        $this->transport->logger()->warning('BillKit stream reconnecting', [
            'url' => $url,
            'reason' => $reason,
            'delay_ms' => $delay,
        ]);
        $this->transport->sleepMs($delay);
    }

    private static function frameMessage(string $data, string $fallback): string
    {
        try {
            $decoded = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $fallback;
        }
        $message = is_array($decoded) ? ($decoded['message'] ?? null) : null;

        return is_string($message) && trim($message) !== '' ? trim($message) : $fallback;
    }
}
