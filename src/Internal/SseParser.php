<?php

declare(strict_types=1);

namespace BillKit\Internal;

/**
 * An incremental Server-Sent Events parser.
 *
 * Bytes go in as they arrive, in whatever pieces the socket hands over, and
 * complete frames come out. It follows the WHATWG event-stream rules that
 * matter for `GET /v1/events/stream`: a line ends at CRLF, LF or a lone CR;
 * a line starting with `:` is a comment; `data:` lines are joined with
 * "\n"; one leading space after the colon is dropped; an `id` containing NUL
 * is ignored; a frame is dispatched on a blank line, and only when it
 * carried data; the event name defaults to `message`.
 *
 * A CR at the very end of a chunk is held back, because the LF that would
 * make it a CRLF may be the first byte of the next chunk. Treating it as a
 * line end straight away would read that LF as a second, blank line and
 * dispatch a frame early.
 *
 * @internal
 */
final class SseParser
{
    private string $buffer = '';
    private string $event = '';
    /** @var list<string> */
    private array $data = [];
    private ?string $id = null;
    private bool $hasData = false;

    /**
     * Feed the next chunk and return every frame it completed.
     *
     * @return list<SseFrame>
     */
    public function feed(string $chunk): array
    {
        $this->buffer .= $chunk;
        $frames = [];
        while (true) {
            $lf = strpos($this->buffer, "\n");
            $cr = strpos($this->buffer, "\r");
            if ($lf === false && $cr === false) {
                break;
            }
            if ($cr !== false && ($lf === false || $cr < $lf)) {
                // A CR as the last byte may be half of a CRLF split across
                // chunks; wait for the next byte before deciding.
                if ($cr === strlen($this->buffer) - 1) {
                    break;
                }
                $line = substr($this->buffer, 0, $cr);
                $skip = $this->buffer[$cr + 1] === "\n" ? 2 : 1;
                $this->buffer = substr($this->buffer, $cr + $skip);
            } else {
                $line = substr($this->buffer, 0, $lf);
                $this->buffer = substr($this->buffer, $lf + 1);
            }
            $frame = $this->line($line);
            if ($frame !== null) {
                $frames[] = $frame;
            }
        }

        return $frames;
    }

    /** Whether nothing has been received since the last frame or blank line. */
    public function isIdle(): bool
    {
        return $this->buffer === '' && !$this->hasData && $this->event === '';
    }

    private function line(string $line): ?SseFrame
    {
        if ($line === '') {
            return $this->dispatch();
        }
        if ($line[0] === ':') {
            return null;
        }
        $colon = strpos($line, ':');
        if ($colon === false) {
            $field = $line;
            $value = '';
        } else {
            $field = substr($line, 0, $colon);
            $value = substr($line, $colon + 1);
            if (str_starts_with($value, ' ')) {
                $value = substr($value, 1);
            }
        }
        switch ($field) {
            case 'event':
                $this->event = $value;
                break;
            case 'data':
                $this->data[] = $value;
                $this->hasData = true;
                break;
            case 'id':
                if (!str_contains($value, "\0")) {
                    $this->id = $value;
                }
                break;
            default:
                // `retry` and unknown fields: nothing for this client to do.
                break;
        }

        return null;
    }

    private function dispatch(): ?SseFrame
    {
        $frame = null;
        if ($this->hasData) {
            $frame = new SseFrame(
                $this->event === '' ? 'message' : $this->event,
                implode("\n", $this->data),
                $this->id === '' ? null : $this->id,
            );
        }
        $this->event = '';
        $this->data = [];
        $this->hasData = false;
        // Per the spec the last event id persists across frames, but each
        // BillKit frame names its own (or none, on a control frame), and a
        // control frame must not inherit the previous event's id.
        $this->id = null;

        return $frame;
    }
}
