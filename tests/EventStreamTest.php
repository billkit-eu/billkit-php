<?php

declare(strict_types=1);

namespace BillKit\Tests;

use BillKit\BillKitClient;
use BillKit\Exception\ApiConnectionException;
use BillKit\Exception\ApiException;
use BillKit\Exception\AuthenticationException;
use BillKit\Exception\InvalidRequestException;
use BillKit\Exception\PermissionDeniedException;
use BillKit\Exception\ServerException;
use BillKit\Model\CustomerCreatedEvent;
use BillKit\Model\Event;
use BillKit\RetryPolicy;
use BillKit\Tests\Support\MockHttpClient;
use BillKit\Tests\Support\RecordingLogger;
use BillKit\Transport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * `events->stream()` against a staged PSR-18 client: the reconnect loop,
 * the cursor, the frames. The curl path's own behaviour (incremental reads,
 * the stall watchdog) is {@see CurlEventStreamTest}.
 */
final class EventStreamTest extends BillKitTestCase
{
    /** @var list<float> */
    private array $sleeps = [];

    /** @return array<string, mixed> */
    private static function event(string $id, string $type = 'customer.created', array $data = []): array
    {
        return [
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'created' => 1_700_000_000,
            'livemode' => false,
            'data' => $data + ['id' => 'cus_' . $id, 'object' => 'customer'],
            'previous_attributes' => null,
        ];
    }

    private static function frame(array $event): string
    {
        return "id: {$event['id']}\nevent: message\ndata: " . json_encode($event) . "\n\n";
    }

    /** A body of message frames, one per id. */
    private static function body(string ...$ids): string
    {
        return implode('', array_map(static fn (string $id): string => self::frame(self::event($id)), $ids));
    }

    private static function seedPage(?string $id): array
    {
        return ['object' => 'list', 'data' => $id === null ? [] : [self::event($id)], 'has_more' => false];
    }

    private function client(ClientInterface $http, ?RetryPolicy $retry = null, ?RecordingLogger $logger = null): BillKitClient
    {
        $psr17 = new Psr17Factory();
        $client = new BillKitClient(
            apiKey: 'bk_test_unit',
            baseUrl: self::BASE_URL,
            retryPolicy: $retry ?? $this->fastRetry(),
            httpClient: $http,
            requestFactory: $psr17,
            streamFactory: $psr17,
            logger: $logger,
        );
        $transport = (new \ReflectionProperty(BillKitClient::class, 'transport'))->getValue($client);
        self::assertInstanceOf(Transport::class, $transport);
        $transport->tuneStream(0.2, 30.0, function (float $ms): void {
            $this->sleeps[] = $ms;
        });

        return $client;
    }

    private function transportOf(BillKitClient $client): Transport
    {
        $transport = (new \ReflectionProperty(BillKitClient::class, 'transport'))->getValue($client);
        self::assertInstanceOf(Transport::class, $transport);

        return $transport;
    }

    /**
     * Take `$n` events, then stop iterating (which closes the stream).
     *
     * @param \Generator<int, Event> $stream
     *
     * @return list<Event>
     */
    private static function take(\Generator $stream, int $n): array
    {
        $out = [];
        foreach ($stream as $event) {
            $out[] = $event;
            if (count($out) === $n) {
                break;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function ids(array $events): array
    {
        return array_map(static fn (Event $e): string => (string) $e->id, $events);
    }

    /** @return array<string, string> */
    private static function query(RequestInterface $request): array
    {
        parse_str($request->getUri()->getQuery(), $q);

        return array_map('strval', $q);
    }

    public function testSeedsTheCursorThenStreamsWithIt(): void
    {
        $http = (new MockHttpClient())
            ->stage(200, self::seedPage('evt_seed'))
            ->stageStream(self::body('evt_1'));

        $events = self::take($this->client($http)->events->stream(['type' => ['customer.created', 'invoice.paid']]), 1);

        self::assertSame(['evt_1'], self::ids($events));
        self::assertInstanceOf(CustomerCreatedEvent::class, $events[0]);
        self::assertNull($events[0]->previous_attributes);

        [$seed, $stream] = $http->requests;
        self::assertSame('/v1/events', $seed->getUri()->getPath());
        self::assertSame(['limit' => '1'], self::query($seed));
        self::assertSame('/v1/events/stream', $stream->getUri()->getPath());
        self::assertSame(
            ['type' => 'customer.created,invoice.paid', 'starting_after' => 'evt_seed'],
            self::query($stream),
        );
        self::assertSame('text/event-stream', $stream->getHeaderLine('Accept'));
        self::assertSame('identity', $stream->getHeaderLine('Accept-Encoding'));
    }

    public function testAnEmptyAccountStreamsWithoutACursor(): void
    {
        $http = (new MockHttpClient())
            ->stage(200, self::seedPage(null))
            ->stageStream(self::body('evt_1'));

        self::take($this->client($http)->events->stream(), 1);

        self::assertSame([], self::query($http->requests[1]));
    }

    public function testACallersCursorSkipsTheSeed(): void
    {
        $http = (new MockHttpClient())->stageStream(self::body('evt_2'));

        self::take($this->client($http)->events->stream(['starting_after' => 'evt_1']), 1);

        self::assertCount(1, $http->requests);
        self::assertSame(['starting_after' => 'evt_1'], self::query($http->requests[0]));
    }

    public function testAnEndedStreamResumesFromTheLastEventHandedOver(): void
    {
        $http = (new MockHttpClient())
            ->stage(200, self::seedPage('evt_0'))
            ->stageStream(self::body('evt_1', 'evt_2'))
            ->stageStream(self::body('evt_3'));

        $events = self::take($this->client($http)->events->stream(), 3);

        self::assertSame(['evt_1', 'evt_2', 'evt_3'], self::ids($events));
        self::assertSame('evt_2', self::query($http->requests[2])['starting_after']);
    }

    public function testAnEventAResumeSendsAgainIsSkipped(): void
    {
        $http = (new MockHttpClient())
            ->stageStream(self::body('evt_1', 'evt_2'))
            ->stageStream(self::body('evt_2', 'evt_3'));

        $events = self::take($this->client($http)->events->stream(['starting_after' => 'evt_0']), 3);

        self::assertSame(['evt_1', 'evt_2', 'evt_3'], self::ids($events));
    }

    public function testATimeoutFrameAfterALastingConnectionReconnectsAtOnce(): void
    {
        $policy = new RetryPolicy(initialBackoffMs: 250, jitter: 0.0);
        $http = (new MockHttpClient())
            ->stageStream(self::body('evt_1') . "event: timeout\ndata: {\"message\":\"Stream time limit reached.\"}\n\n" . self::body('evt_never'))
            ->stageStream(self::body('evt_2'));
        $client = $this->client($http, $policy);
        // Every connection counts as having lasted: the ordinary hourly close.
        $this->transportOf($client)->tuneStream(0.2, 0.0, function (float $ms): void {
            $this->sleeps[] = $ms;
        });

        $events = self::take($client->events->stream(['starting_after' => 'evt_0']), 2);

        // Nothing after the timeout frame is read from that connection.
        self::assertSame(['evt_1', 'evt_2'], self::ids($events));
        self::assertSame('evt_1', self::query($http->requests[1])['starting_after']);
        self::assertSame([], $this->sleeps, 'the hourly close reconnects without a backoff');
    }

    public function testATimeoutFrameSoonAfterConnectingIsBackedOff(): void
    {
        $policy = new RetryPolicy(initialBackoffMs: 250, jitter: 0.0);
        $http = (new MockHttpClient())
            ->stageStream(self::body('evt_1') . "event: timeout\ndata: {\"message\":\"Fell behind.\"}\n\n")
            ->stageStream(self::body('evt_2'));

        // The default 30s: this connection is short, so a server shedding it
        // is not met with an immediate reconnect.
        $events = self::take($this->client($http, $policy)->events->stream(['starting_after' => 'evt_0']), 2);

        self::assertSame(['evt_1', 'evt_2'], self::ids($events));
        self::assertSame([250.0], $this->sleeps);
    }

    public function testAnEndOfBodyReconnectsOnTheBackoff(): void
    {
        $policy = new RetryPolicy(initialBackoffMs: 250, jitter: 0.0);
        $http = (new MockHttpClient())
            ->stageStream(self::body('evt_1'))
            ->stageStream(self::body('evt_2'));

        self::take($this->client($http, $policy)->events->stream(['starting_after' => 'evt_0']), 2);

        self::assertSame([250.0], $this->sleeps);
    }

    public function testAnUnauthorizedFrameRaisesWithTheServersWordsAndDoesNotReconnect(): void
    {
        $http = (new MockHttpClient())
            ->stageStream(self::body('evt_1') . "event: unauthorized\ndata: {\"message\":\"This credential is no longer valid.\"}\n\n")
            ->stageStream(self::body('evt_2'));

        $seen = [];
        try {
            foreach ($this->client($http)->events->stream(['starting_after' => 'evt_0']) as $event) {
                $seen[] = $event->id;
            }
            self::fail('expected an AuthenticationException');
        } catch (AuthenticationException $err) {
            self::assertSame('This credential is no longer valid.', $err->getMessage());
            self::assertSame(401, $err->statusCode);
        }
        self::assertSame(['evt_1'], $seen);
        self::assertCount(1, $http->requests, 'an unauthorized frame is never reconnected into');
    }

    public function testARefusalBeforeTheFirstConnectionIsRaised(): void
    {
        $http = (new MockHttpClient())
            ->stage(200, self::seedPage('evt_0'))
            ->stage(400, ['error' => [
                'type' => 'invalid_request_error',
                'code' => 'parameter_invalid',
                'param' => 'type',
                'message' => 'Unknown event type.',
            ]]);

        try {
            self::take($this->client($http)->events->stream(['type' => ['customer.subscription.updated']]), 1);
            self::fail('expected an InvalidRequestException');
        } catch (InvalidRequestException $err) {
            self::assertSame('type', $err->param);
        }
        self::assertCount(2, $http->requests);
    }

    public function testATransientFailureBeforeTheFirstConnectionGetsTheRetryBudgetThenRaises(): void
    {
        $http = (new MockHttpClient())
            ->stage(503, ['error' => ['type' => 'api_error', 'message' => 'down']])
            ->stage(503, ['error' => ['type' => 'api_error', 'message' => 'down']])
            ->stage(503, ['error' => ['type' => 'api_error', 'message' => 'down']]);

        $this->expectException(ServerException::class);
        try {
            self::take($this->client($http, $this->fastRetry(3))->events->stream(['starting_after' => 'evt_0']), 1);
        } finally {
            self::assertCount(3, $http->requests);
        }
    }

    public function testA4xxAfterConnectingIsRaised(): void
    {
        $http = (new MockHttpClient())
            ->stageStream(self::body('evt_1'))
            ->stage(403, ['error' => ['type' => 'permission_error', 'code' => 'insufficient_scope', 'message' => 'no']]);

        $seen = [];
        $this->expectException(PermissionDeniedException::class);
        try {
            foreach ($this->client($http)->events->stream(['starting_after' => 'evt_0']) as $event) {
                $seen[] = $event->id;
            }
        } finally {
            self::assertSame(['evt_1'], $seen);
            self::assertCount(2, $http->requests);
        }
    }

    public function testA5xxOrAConnectionErrorAfterConnectingReconnectsPastTheRetryBudget(): void
    {
        // A budget of one attempt: the reconnects below are the stream's own,
        // not the transport's retries.
        $http = (new MockHttpClient())
            ->stageStream(self::body('evt_1'))
            ->stage(503, ['error' => ['type' => 'api_error', 'message' => 'down']])
            ->stageError(new \BillKit\Tests\Support\MockNetworkException('connection refused'))
            ->stage(502, null)
            ->stageStream(self::body('evt_2'));

        $events = self::take($this->client($http, $this->fastRetry(1))->events->stream(['starting_after' => 'evt_0']), 2);

        self::assertSame(['evt_1', 'evt_2'], self::ids($events));
        self::assertCount(5, $http->requests);
        foreach (array_slice($http->requests, 1) as $request) {
            self::assertSame('evt_1', self::query($request)['starting_after']);
        }
    }

    public function testA429AfterConnectingWaitsAtLeastItsRetryAfter(): void
    {
        $http = (new MockHttpClient())
            ->stageStream(self::body('evt_1'))
            ->stage(429, ['error' => ['type' => 'rate_limit_error', 'message' => 'slow down']], ['Retry-After' => '2'])
            ->stageStream(self::body('evt_2'));

        self::take($this->client($http)->events->stream(['starting_after' => 'evt_0']), 2);

        self::assertCount(1, $this->sleeps);
        self::assertGreaterThanOrEqual(2000.0, $this->sleeps[0]);
    }

    public function testAMessageThatIsNotAJsonObjectIsRaised(): void
    {
        $http = (new MockHttpClient())->stageStream("id: evt_1\ndata: not json\n\n");

        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('evt_1');
        self::take($this->client($http)->events->stream(['starting_after' => 'evt_0']), 1);
    }

    public function testUnknownFramesAndCommentsAreIgnored(): void
    {
        $http = (new MockHttpClient())
            ->stageStream(": keep-alive\n\nevent: something_new\ndata: {}\n\n" . self::body('evt_1'));

        self::assertSame(['evt_1'], self::ids(self::take($this->client($http)->events->stream(['starting_after' => 'evt_0']), 1)));
    }

    public function testIdempotencyKeyInParamsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        self::take($this->client(new MockHttpClient())->events->stream(['idempotency_key' => 'x']), 1);
    }

    public function testATwoHundredThatIsNotAnEventStreamIsRefusedAtStartUp(): void
    {
        $http = (new MockHttpClient())
            ->stage(200, '<html><body>Please sign in</body></html>', ['Content-Type' => 'text/html'])
            ->stageStream(self::body('evt_1'));

        try {
            self::take($this->client($http)->events->stream(['starting_after' => 'evt_0']), 1);
            self::fail('expected an ApiException');
        } catch (ApiException $err) {
            self::assertSame(200, $err->statusCode);
            self::assertStringContainsString('text/html', $err->getMessage());
            self::assertSame('<html><body>Please sign in</body></html>', $err->httpBody);
        }
        self::assertCount(1, $http->requests, 'refused, not reconnected');
    }

    public function testATwoHundredThatIsNotAnEventStreamIsRefusedAfterConnecting(): void
    {
        $http = (new MockHttpClient())
            ->stageStream(self::body('evt_1'))
            ->stage(200, '{"not":"a stream"}', ['Content-Type' => 'application/json'])
            ->stageStream(self::body('evt_2'));

        $seen = [];
        try {
            foreach ($this->client($http)->events->stream(['starting_after' => 'evt_0']) as $event) {
                $seen[] = $event->id;
            }
            self::fail('expected an ApiException');
        } catch (ApiException $err) {
            self::assertSame(200, $err->statusCode);
        }
        self::assertSame(['evt_1'], $seen);
        self::assertCount(2, $http->requests, 'refused, not reconnected');
    }

    public function testAStreamThatFailsMidReadReconnects(): void
    {
        // The PSR path's read failure maps to a connection error like curl's.
        $http = new class () implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $requests = [];

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;
                $factory = new Psr17Factory();
                $event = static fn (string $id): string => (string) json_encode(
                    ['id' => $id, 'object' => 'event', 'type' => 'customer.created', 'data' => []],
                );
                $body = count($this->requests) === 1
                    ? new FailingStream("id: evt_1\ndata: " . $event('evt_1') . "\n\n")
                    : $factory->createStream('data: ' . $event('evt_2') . "\n\n");

                return $factory->createResponse(200)->withHeader('Content-Type', 'text/event-stream')->withBody($body);
            }
        };

        $events = self::take($this->client($http)->events->stream(['starting_after' => 'evt_0']), 2);

        self::assertSame(['evt_1', 'evt_2'], self::ids($events));
        self::assertSame('evt_1', self::query($http->requests[1])['starting_after']);
    }

    public function testLogsNeitherTheQueryNorAPayload(): void
    {
        $logger = new RecordingLogger();
        $event = self::event('evt_1', 'customer.created', ['email' => 'ada@example.com']);
        $http = (new MockHttpClient())
            ->stage(200, self::seedPage('evt_seed'))
            ->stageStream(self::frame($event))
            ->stageStream(self::body('evt_2'));

        self::take($this->client($http, null, $logger)->events->stream(['type' => ['customer.created']]), 2);

        $blob = $logger->blob();
        self::assertStringContainsString('BillKit stream opened', $blob);
        self::assertStringContainsString('BillKit stream reconnecting', $blob);
        self::assertStringNotContainsString('?', $blob);
        self::assertStringNotContainsString('customer.created', $blob);
        self::assertStringNotContainsString('evt_seed', $blob);
        self::assertStringNotContainsString('ada@example.com', $blob);
        self::assertStringNotContainsString('bk_test_unit', $blob);
    }

    public function testConnectionExceptionIsTheParentOfTheStall(): void
    {
        // The loop reconnects on a stall by catching connection errors; the
        // stall must stay one of them.
        self::assertTrue(is_subclass_of(\BillKit\Internal\StreamStalledException::class, ApiConnectionException::class));
    }
}

/**
 * A body that hands over its content once, then fails the next read the way
 * a dropped connection does.
 */
final class FailingStream implements \Psr\Http\Message\StreamInterface
{
    private bool $sent = false;

    public function __construct(private readonly string $content)
    {
    }

    public function __toString(): string
    {
        return $this->content;
    }

    public function close(): void
    {
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function tell(): int
    {
        return 0;
    }

    public function eof(): bool
    {
        return false;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function seek(int $offset, int $whence = SEEK_SET): void
    {
        throw new \RuntimeException('not seekable');
    }

    public function rewind(): void
    {
        throw new \RuntimeException('not seekable');
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write(string $string): int
    {
        throw new \RuntimeException('not writable');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read(int $length): string
    {
        if ($this->sent) {
            throw new \RuntimeException('connection reset by peer');
        }
        $this->sent = true;

        return $this->content;
    }

    public function getContents(): string
    {
        return $this->read(PHP_INT_MAX);
    }

    public function getMetadata(?string $key = null)
    {
        return $key === null ? [] : null;
    }
}
