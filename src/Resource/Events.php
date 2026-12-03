<?php

declare(strict_types=1);

namespace BillKit\Resource;

use BillKit\Collection;
use BillKit\Internal\EventStream;
use BillKit\Model\Event;

/**
 * Events: the account's activity log, the same objects webhooks deliver.
 *
 * @internal constructed by {@see \BillKit\BillKitClient}; use `$client->events`.
 */
final class Events extends BaseResource
{
    /**
     * One event, decoded into its typed class (`SubscriptionUpdatedEvent` for
     * `subscription.updated`) or a plain {@see Event} for a type this SDK
     * version does not know.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $opts   idempotency_key, timeout, max_retries, headers
     *
     * @return Event
     */
    public function retrieve(string $id, array $params = [], array $opts = []): Event
    {
        return $this->getObject('/v1/events/' . self::p($id), $params, $opts, Event::class);
    }

    /**
     * One page of events, newest first.
     *
     * `type` filters server-side: one type (`'customer.created'`) or a list
     * (`['invoice.paid', 'invoice.payment_failed']`), sent comma-joined. `['expand' =>
     * ['customer']]` names the customer an event is about, so an activity feed
     * does not render an id nobody can read.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $opts   idempotency_key, timeout, max_retries, headers
     *
     * @return Collection<Event>
     */
    public function all(array $params = [], array $opts = []): Collection
    {
        return $this->getList('/v1/events', $params, $opts, Event::class);
    }

    /**
     * Every item across all pages.
     *
     * Takes the same `$params` as {@see self::all()}; the filters are carried
     * onto every page request, so a filtered walk narrows server-side. `limit`
     * sets the page size.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $opts   idempotency_key, timeout, max_retries, headers
     *
     * @return \Generator<int, Event>
     */
    public function autoPagingIterator(array $params = [], array $opts = []): \Generator
    {
        yield from $this->all($params, $opts)->autoPagingIterator();
    }

    /**
     * This account's events as they happen, over `GET /v1/events/stream`.
     *
     *     foreach ($client->events->stream(['type' => ['invoice.paid']]) as $event) {
     *         // $event is the same typed Event a webhook delivers
     *     }
     *
     * Each event is the {@see Event} that {@see \BillKit\Webhooks::verifySignature()}
     * would return for the same delivery, because the stream sends the webhook
     * body byte for byte. `$params` is the route's query: `type` (one type or
     * a list, sent comma-joined; an unknown type is refused) and
     * `starting_after` (an event id to replay from; without it the stream
     * starts from now).
     *
     * The connection is the SDK's to keep. After each event it remembers the
     * id, and a dropped connection, a stall (45 seconds with no bytes, three
     * missed keep-alives), the server's hourly `timeout`, a 5xx or a 429 is
     * reconnected from that id on the retry policy's backoff, for as long as
     * you keep iterating, so nothing recorded in between is lost. An event a
     * resume sends twice is skipped. Break out of the loop to close it.
     *
     * Raised, never reconnected into: any failure before the first
     * connection succeeds (after the normal retry budget), any other 4xx (an
     * unknown `type`, or a `starting_after` that aged out of the event log, is
     * an {@see \BillKit\Exception\InvalidRequestException}), and the server
     * ending the stream because the key was revoked
     * ({@see \BillKit\Exception\AuthenticationException}). Nothing is retried
     * for you at the event level: use webhook endpoints for delivery you
     * depend on.
     *
     * The bundled curl transport streams. An injected PSR-18 client must hand
     * back an unbuffered body (Symfony's `Psr18Client` does, Guzzle's
     * `sendRequest()` does not), and the stall watchdog is curl's alone.
     *
     * @param array<string, mixed> $params `type`, `starting_after`
     * @param array<string, mixed> $opts   timeout (for the response headers), max_retries, headers
     *
     * @return \Generator<int, Event>
     */
    public function stream(array $params = [], array $opts = []): \Generator
    {
        self::refuseIdempotencyKey($params);

        yield from (new EventStream($this->transport()))->run($params, $opts);
    }
}
