<?php

declare(strict_types=1);

namespace BillKit\Internal;

/**
 * One dispatched Server-Sent Events frame.
 *
 * @internal
 */
final class SseFrame
{
    public function __construct(
        public readonly string $event,
        public readonly string $data,
        public readonly ?string $id,
    ) {
    }
}
