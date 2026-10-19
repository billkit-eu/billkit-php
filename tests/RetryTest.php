<?php

declare(strict_types=1);

namespace BillKit\Tests;

use BillKit\Exception\ApiConnectionException;
use BillKit\Exception\ConflictException;
use BillKit\Exception\ServerException;
use BillKit\Tests\Support\MockHttpClient;
use BillKit\Tests\Support\MockNetworkException;

final class RetryTest extends BillKitTestCase
{
    public function testRetriesServerErrorThenSucceeds(): void
    {
        $http = (new MockHttpClient())
            ->stage(500, ['error' => ['type' => 'api_error']])
            ->stage(200, ['id' => 'cus_1']);
        $client = $this->makeClient($http);

        $customer = $client->customers->create(['email' => 'a@b.co']);

        self::assertSame('cus_1', $customer['id']);
        self::assertCount(2, $http->requests);
    }

    public function testRetriesConnectionErrorThenSucceeds(): void
    {
        $http = (new MockHttpClient())
            ->stageError(new MockNetworkException('connection reset'))
            ->stage(200, ['id' => 'cus_1']);
        $client = $this->makeClient($http);

        $customer = $client->customers->create(['email' => 'a@b.co']);

        self::assertSame('cus_1', $customer['id']);
        self::assertCount(2, $http->requests);
    }

    public function testGivesUpAfterMaxAttempts(): void
    {
        $http = (new MockHttpClient())
            ->stageError(new MockNetworkException('reset 1'))
            ->stageError(new MockNetworkException('reset 2'))
            ->stageError(new MockNetworkException('reset 3'));
        $client = $this->makeClient($http);

        $this->expectException(ApiConnectionException::class);
        try {
            $client->customers->create(['email' => 'a@b.co']);
        } finally {
            self::assertCount(3, $http->requests);
        }
    }

    public function testRateLimitWithRetryAfterIsRetried(): void
    {
        $http = (new MockHttpClient())
            ->stage(429, ['error' => ['type' => 'rate_limit_error']], ['Retry-After' => '0'])
            ->stage(200, ['id' => 'cus_1']);
        $client = $this->makeClient($http);

        $customer = $client->customers->create(['email' => 'a@b.co']);

        self::assertSame('cus_1', $customer['id']);
        self::assertCount(2, $http->requests);
    }

    public function testABodylessActionSaysItsLengthAndACreateDoesNot(): void
    {
        // curl sends a body-less POST with no Content-Length at all; a strict
        // proxy answers 411, which the SDK maps to InvalidRequestException and
        // never retries. Mutation: drop the elseif in buildHeaders().
        $http = (new MockHttpClient())
            ->stage(200, ['id' => 'sub_1', 'object' => 'subscription'])
            ->stage(200, ['id' => 'cus_1', 'object' => 'customer']);
        $client = $this->makeClient($http);

        $client->subscriptions->cancel('sub_1');
        $client->customers->create(['email' => 'a@b.co']);

        self::assertSame('0', $http->requests[0]->getHeaderLine('Content-Length'));
        self::assertSame('', $http->requests[1]->getHeaderLine('Content-Length'));
        self::assertSame('application/json', $http->requests[1]->getHeaderLine('Content-Type'));
    }

    public function testRetryReusesSameIdempotencyKey(): void
    {
        $http = (new MockHttpClient())
            ->stage(500, ['error' => ['type' => 'api_error']])
            ->stage(200, ['id' => 'cus_1']);
        $client = $this->makeClient($http);

        $client->customers->create(['email' => 'a@b.co']);

        self::assertCount(2, $http->requests);
        $first = $http->requests[0]->getHeaderLine('Idempotency-Key');
        $second = $http->requests[1]->getHeaderLine('Idempotency-Key');
        self::assertNotSame('', $first);
        self::assertSame($first, $second);
    }

    public function testNonRetryableServerErrorAfterExhaustion(): void
    {
        $http = (new MockHttpClient())
            ->stage(503, ['error' => ['type' => 'api_error']])
            ->stage(503, ['error' => ['type' => 'api_error']])
            ->stage(503, ['error' => ['type' => 'api_error']]);
        $client = $this->makeClient($http);

        $this->expectException(ServerException::class);
        $client->subscriptions->retrieve('sub_1');
    }

    /**
     * The one 4xx worth retrying.
     *
     * ``idempotency_in_progress`` says a request carrying this same key is
     * still running elsewhere, so the charge may already have happened.
     * Surfacing it invites the caller to retry with a *fresh* key, which is
     * exactly what turns one charge into two.
     *
     * @return array<string, mixed>
     */
    private static function conflict(string $code): array
    {
        return ['error' => ['type' => 'conflict_error', 'code' => $code, 'message' => 'in flight']];
    }

    public function testInProgressConflictIsRetriedThenReplays(): void
    {
        $http = (new MockHttpClient())
            ->stage(409, self::conflict('idempotency_in_progress'))
            ->stage(200, ['id' => 'cus_1']);
        $client = $this->makeClient($http);

        $customer = $client->customers->create(['email' => 'a@b.co']);

        self::assertSame('cus_1', $customer['id']);
        self::assertCount(2, $http->requests);
        // The whole reason retrying is safe: the second attempt replays
        // rather than re-charging, and only an unchanged key can do that.
        self::assertSame(
            $http->requests[0]->getHeaderLine('Idempotency-Key'),
            $http->requests[1]->getHeaderLine('Idempotency-Key'),
        );
    }

    public function testConflictWithAnyOtherCodeIsNotRetried(): void
    {
        $http = (new MockHttpClient())->stage(409, self::conflict('idempotency_key_in_use'));
        $client = $this->makeClient($http);

        try {
            $client->customers->create(['email' => 'a@b.co']);
            self::fail('expected ConflictException');
        } catch (ConflictException) {
            self::assertCount(1, $http->requests);
        }
    }

    public function testNotImplementedIsNotRetried(): void
    {
        // 501 says the server does not support the request at all; asking
        // three more times only delays the same answer.
        $http = (new MockHttpClient())
            ->stage(501, ['error' => ['type' => 'api_error', 'message' => 'not implemented']])
            ->stage(200, ['id' => 'cus_1']);
        $client = $this->makeClient($http);

        try {
            $client->customers->create(['email' => 'a@b.co']);
            self::fail('expected ServerException');
        } catch (ServerException $e) {
            self::assertSame(501, $e->statusCode);
            self::assertCount(1, $http->requests);
        }
    }

    public function testEveryOtherServerErrorIsStillRetried(): void
    {
        $policy = new \BillKit\RetryPolicy();
        foreach ([500, 502, 503, 504, 505, 599] as $status) {
            self::assertTrue($policy->shouldRetry($status, 1), "{$status} should be retried");
        }
        self::assertFalse($policy->shouldRetry(501, 1));
    }

    public function testConflictWithoutACodeIsNotRetried(): void
    {
        $http = (new MockHttpClient())->stage(409, ['error' => ['type' => 'conflict_error', 'message' => 'clash']]);
        $client = $this->makeClient($http);

        try {
            $client->customers->create(['email' => 'a@b.co']);
            self::fail('expected ConflictException');
        } catch (ConflictException) {
            self::assertCount(1, $http->requests);
        }
    }

    public function testInProgressRetriesAreBounded(): void
    {
        $http = (new MockHttpClient())
            ->stage(409, self::conflict('idempotency_in_progress'))
            ->stage(409, self::conflict('idempotency_in_progress'))
            ->stage(409, self::conflict('idempotency_in_progress'));
        $client = $this->makeClient($http);

        try {
            $client->customers->create(['email' => 'a@b.co']);
            self::fail('expected ConflictException');
        } catch (ConflictException) {
            self::assertCount(3, $http->requests);
        }
    }
}
