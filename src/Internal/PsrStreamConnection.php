<?php

declare(strict_types=1);

namespace BillKit\Internal;

use BillKit\Exception\ApiConnectionException;
use Psr\Http\Message\StreamInterface;

/**
 * An event stream read through an injected PSR-18 client's response body.
 *
 * PSR-18 has no streaming switch, so this only streams when the client hands
 * back a body that is read lazily (Symfony's `Psr18Client` does; Guzzle's
 * `sendRequest()` buffers the whole body first, and with a body that never
 * ends that call never returns). A blocking `read()` cannot be interrupted
 * from here either, so the stall watchdog is the bundled curl transport's
 * alone: through PSR-18, the client's own read timeout is the only bound.
 *
 * @internal
 */
final class PsrStreamConnection implements StreamConnection
{
    private const CHUNK_BYTES = 8192;

    private bool $closed = false;

    public function __construct(private readonly StreamInterface $body)
    {
    }

    public function read(float $stallSeconds): ?string
    {
        if ($this->closed) {
            return null;
        }
        try {
            while (!$this->body->eof()) {
                $chunk = $this->body->read(self::CHUNK_BYTES);
                if ($chunk !== '') {
                    return $chunk;
                }
            }
        } catch (\RuntimeException $err) {
            throw new ApiConnectionException(
                'BillKit: the event stream connection failed while it was being read.',
                $err,
            );
        }

        return null;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            $this->body->close();
        } catch (\Throwable) {
            // Closing is best effort; there is nothing left to read anyway.
        }
    }
}
