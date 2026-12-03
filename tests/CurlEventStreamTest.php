<?php

declare(strict_types=1);

namespace BillKit\Tests;

use BillKit\BillKitClient;
use BillKit\Exception\ApiException;
use BillKit\Exception\InvalidRequestException;
use BillKit\Exception\NotFoundException;
use BillKit\Model\Event;
use BillKit\Tests\Support\RecordingLogger;
use BillKit\Transport;
use PHPUnit\Framework\TestCase;

/**
 * `events->stream()` over the bundled curl transport, against a real local
 * HTTP server (`tests/Support/sse-server.php` under `php -S`).
 *
 * A staged PSR-18 response cannot show either thing this covers: that curl
 * hands frames over as they arrive rather than when the body ends, and that
 * a socket which goes quiet is dropped by the stall watchdog and resumed.
 */
final class CurlEventStreamTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static string $baseUrl = '';

    /** @var resource|null */
    private static $proxy = null;
    private static string $proxyAddress = '';

    public static function setUpBeforeClass(): void
    {
        if (!\extension_loaded('curl') || !\function_exists('proc_open')) {
            return;
        }
        $sock = stream_socket_server('tcp://127.0.0.1:0');
        if ($sock === false) {
            return;
        }
        $name = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        $port = (int) substr($name, strrpos($name, ':') + 1);

        $process = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=0', '-S', "127.0.0.1:{$port}", __DIR__ . '/Support/sse-server.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            // Several workers, so a reconnect is not queued behind the
            // connection the client just dropped (still sleeping server-side).
            ['PHP_CLI_SERVER_WORKERS' => '4'] + getenv(),
        );
        if (!\is_resource($process)) {
            return;
        }
        self::$server = $process;
        self::$baseUrl = "http://127.0.0.1:{$port}";
        self::startProxy();
        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($probe !== false) {
                fclose($probe);

                return;
            }
            usleep(50_000);
        }
    }

    /**
     * A real CONNECT proxy (`tests/Support/connect-proxy.php`), so the tests
     * see curl's handling of the proxy's own header block. It prints its
     * address first; a proxy that fails to start leaves the proxy tests
     * skipped rather than failed.
     */
    private static function startProxy(): void
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/Support/connect-proxy.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!\is_resource($process)) {
            return;
        }
        stream_set_timeout($pipes[1], 5);
        $address = trim((string) fgets($pipes[1]));
        if ($address === '') {
            proc_terminate($process);
            proc_close($process);

            return;
        }
        self::$proxy = $process;
        self::$proxyAddress = $address;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$proxy !== null) {
            proc_terminate(self::$proxy);
            proc_close(self::$proxy);
            self::$proxy = null;
        }
        if (self::$server !== null) {
            // `PHP_CLI_SERVER_WORKERS` forks; terminating the master alone
            // orphans the workers, which keep the test runner's pipes open.
            $pid = proc_get_status(self::$server)['pid'];
            if (\function_exists('posix_kill')) {
                foreach (self::childPids($pid) as $child) {
                    posix_kill($child, 15);
                }
            } else {
                exec('pkill -TERM -P ' . $pid);
            }
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
    }

    /** @return list<int> */
    private static function childPids(int $parent): array
    {
        $out = [];
        exec('pgrep -P ' . $parent, $out);

        return array_map('intval', array_filter($out, 'ctype_digit'));
    }

    protected function setUp(): void
    {
        if (self::$server === null) {
            self::markTestSkipped('needs ext-curl and proc_open to run a local server');
        }
    }

    /**
     * @param array<int, mixed> $curlOptions
     */
    private function client(?RecordingLogger $logger = null, array $curlOptions = []): BillKitClient
    {
        $client = new BillKitClient(apiKey: 'bk_test_unit', baseUrl: self::$baseUrl, timeout: 5.0, logger: $logger);
        $transport = (new \ReflectionProperty(BillKitClient::class, 'transport'))->getValue($client);
        self::assertInstanceOf(Transport::class, $transport);
        // No backoff, since the timing assertion below is about the watchdog,
        // but a deadline: a stream that never yields what the test waits for
        // must fail the test, not hang the suite.
        $deadline = microtime(true) + 10.0;
        $transport->tuneStream(0.5, 30.0, static function (float $ms) use ($deadline): void {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException('stream test deadline passed');
            }
        });
        $transport->withCurlOptions($curlOptions);

        return $client;
    }

    public function testFramesArriveIncrementallyAndAStallReconnectsFromTheLastEvent(): void
    {
        $logger = new RecordingLogger();
        $started = microtime(true);
        $events = [];
        foreach ($this->client($logger)->events->stream() as $event) {
            $events[] = $event;
            if (count($events) === 2) {
                break;
            }
        }
        $elapsed = microtime(true) - $started;

        self::assertSame(['evt_1', 'evt_2'], array_map(static fn (Event $e): ?string => $e->id, $events));
        self::assertSame('evt_seed', $events[0]->data['resumed_from']);
        self::assertSame('evt_1', $events[1]->data['resumed_from']);
        self::assertSame('text/event-stream', $events[0]->data['accept']);
        self::assertSame('identity', $events[0]->data['accept_encoding']);
        // The server holds each connection open, silent, for four seconds.
        // Only the 0.5 s watchdog gets the second event here this soon.
        self::assertLessThan(3.0, $elapsed);
        self::assertStringContainsString('stalled', $logger->blob());
    }

    public function testAnErrorResponseIsMappedFromItsBody(): void
    {
        try {
            foreach ($this->client()->events->stream(['starting_after' => 'evt_bad']) as $_) {
                self::fail('no event expected');
            }
            self::fail('expected an InvalidRequestException');
        } catch (InvalidRequestException $err) {
            self::assertSame('starting_after', $err->param);
            self::assertSame(400, $err->statusCode);
        }
    }

    public function testTimeSpentInTheLoopBodyIsNotSilenceFromTheServer(): void
    {
        $logger = new RecordingLogger();
        $events = [];
        foreach ($this->client($logger)->events->stream(['starting_after' => 'evt_slow']) as $event) {
            $events[] = $event;
            if (count($events) === 2) {
                break;
            }
            // Twice the 0.5 s stall limit, while the server keeps sending
            // keep-alives that nobody reads until the next read().
            usleep(1_000_000);
        }

        // The same connection delivered both: no reconnect from evt_s1.
        self::assertSame(['evt_s1', 'evt_s2'], array_map(static fn (Event $e): ?string => $e->id, $events));
        self::assertStringNotContainsString('stalled', $logger->blob());
    }

    public function testATwoHundredThatIsNotAnEventStreamIsRefused(): void
    {
        try {
            foreach ($this->client()->events->stream(['starting_after' => 'evt_html']) as $_) {
                self::fail('no event expected');
            }
            self::fail('expected an ApiException');
        } catch (ApiException $err) {
            // Raised at once, not reconnected to until the test deadline.
            self::assertSame(200, $err->statusCode);
            self::assertStringContainsString('text/html', $err->getMessage());
            self::assertStringContainsString('sign in to the network', (string) $err->httpBody);
        }
    }

    /**
     * @return array<int, mixed>
     */
    private function throughProxy(bool $suppressConnectHeaders = true): array
    {
        if (self::$proxy === null) {
            self::markTestSkipped('the local CONNECT proxy did not start');
        }

        // CURLOPT_HTTPPROXYTUNNEL makes curl CONNECT even to this plain-HTTP
        // stand-in, which is what it does for the real https API. The
        // SDK's own CURLOPT_SUPPRESS_CONNECT_HEADERS is left in force unless
        // a test turns it off to reach the header-block check behind it.
        $options = [
            CURLOPT_PROXY => 'http://' . self::$proxyAddress,
            CURLOPT_HTTPPROXYTUNNEL => true,
        ];
        if (!$suppressConnectHeaders) {
            $options[CURLOPT_SUPPRESS_CONNECT_HEADERS] = false;
        }

        return $options;
    }

    public function testThroughAProxyTheApisRefusalIsRaisedNotTheProxysTwoHundred(): void
    {
        $this->assertTheRefusalSurvivesTheProxy($this->throughProxy());
    }

    public function testTheProxysHeaderBlockIsRefusedEvenWhenCurlPassesItOn(): void
    {
        // A libcurl that hands the CONNECT reply to the header callback
        // anyway: the stream must still wait for the API's own block.
        $this->assertTheRefusalSurvivesTheProxy($this->throughProxy(suppressConnectHeaders: false));
    }

    /**
     * @param array<int, mixed> $curlOptions
     */
    private function assertTheRefusalSurvivesTheProxy(array $curlOptions): void
    {
        try {
            foreach ($this->client(null, $curlOptions)->events->stream(['starting_after' => 'evt_bad']) as $_) {
                self::fail('no event expected');
            }
            self::fail('expected an InvalidRequestException');
        } catch (InvalidRequestException $err) {
            self::assertSame(400, $err->statusCode);
            self::assertSame('starting_after', $err->param);
        }
    }

    public function testThroughAProxyAnOrdinaryCallReadsOnlyTheApisHeaders(): void
    {
        $client = $this->client(null, $this->throughProxy(suppressConnectHeaders: false));
        try {
            $client->customers->retrieve('cus_proxy');
            self::fail('expected a NotFoundException');
        } catch (NotFoundException $err) {
            self::assertSame('req_real', $err->requestId);
            self::assertArrayNotHasKey('proxy-agent', $err->headers);
        }
    }
}
