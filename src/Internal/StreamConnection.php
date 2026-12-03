<?php

declare(strict_types=1);

namespace BillKit\Internal;

use BillKit\Exception\ApiConnectionException;

/**
 * An open response body the SDK reads incrementally (the event stream).
 *
 * @internal
 */
interface StreamConnection
{
    /**
     * The next piece of the body, or null at its clean end.
     *
     * @param float $stallSeconds how long to wait with no bytes at all before
     *                            calling the socket dead (only the curl
     *                            connection can enforce it)
     *
     * @throws ApiConnectionException on a failed or stalled connection
     */
    public function read(float $stallSeconds): ?string;

    /** Close the connection. Safe to call more than once. */
    public function close(): void;
}
