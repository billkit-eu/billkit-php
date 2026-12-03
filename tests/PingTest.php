<?php

declare(strict_types=1);

namespace BillKit\Tests;

use BillKit\Exception\AuthenticationException;
use BillKit\Model\Ping;
use BillKit\Tests\Support\MockHttpClient;

final class PingTest extends BillKitTestCase
{
    public function testPingIsAGetThatReturnsTheTypedPing(): void
    {
        $http = (new MockHttpClient())->stage(200, ['object' => 'ping', 'tenant_id' => 'ten_1', 'mode' => 'test']);

        $ping = $this->makeClient($http)->ping([], ['timeout' => 5]);

        self::assertInstanceOf(Ping::class, $ping);
        self::assertSame('ping', $ping->object);
        self::assertSame('ten_1', $ping->tenant_id);
        self::assertSame(Ping::MODE_TEST, $ping->mode);
        self::assertSame('GET', $http->lastRequest()->getMethod());
        self::assertSame(self::BASE_URL . '/v1/ping', $this->url($http->lastRequest()));
        self::assertFalse($http->lastRequest()->hasHeader('Idempotency-Key'));
    }

    public function testAKeyThatDoesNotAuthenticateRaises(): void
    {
        $http = (new MockHttpClient())->stage(401, ['error' => ['type' => 'authentication_error', 'message' => 'bad key']]);

        $this->expectException(AuthenticationException::class);
        $this->makeClient($http)->ping();
    }

    public function testIdempotencyKeyInParamsIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->makeClient(new MockHttpClient())->ping(['idempotency_key' => 'x']);
    }

    public function testPingTakesParamsThenOpts(): void
    {
        $method = new \ReflectionMethod(\BillKit\BillKitClient::class, 'ping');
        self::assertSame(
            ['params', 'opts'],
            array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $method->getParameters()),
        );
    }
}
