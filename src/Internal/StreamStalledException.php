<?php

declare(strict_types=1);

namespace BillKit\Internal;

use BillKit\Exception\ApiConnectionException;

/**
 * An open event stream that went silent for longer than the server's
 * keep-alive interval can explain. Never reaches the caller: the stream
 * reconnects on it.
 *
 * @internal
 */
final class StreamStalledException extends ApiConnectionException
{
}
