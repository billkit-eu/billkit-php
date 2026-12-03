<?php

declare(strict_types=1);

namespace BillKit\Tests;

use BillKit\Internal\SseFrame;
use BillKit\Internal\SseParser;
use PHPUnit\Framework\TestCase;

final class SseParserTest extends TestCase
{
    /**
     * @param list<string> $chunks
     *
     * @return list<array{0: string, 1: string, 2: ?string}>
     */
    private static function parse(array $chunks): array
    {
        $parser = new SseParser();
        $out = [];
        foreach ($chunks as $chunk) {
            foreach ($parser->feed($chunk) as $frame) {
                $out[] = [$frame->event, $frame->data, $frame->id];
            }
        }

        return $out;
    }

    public function testEveryLineEndingDispatches(): void
    {
        $expected = [['message', 'a', 'evt_1'], ['message', 'b', null]];
        self::assertSame($expected, self::parse(["id: evt_1\ndata: a\n\ndata: b\n\n"]));
        self::assertSame($expected, self::parse(["id: evt_1\r\ndata: a\r\n\r\ndata: b\r\n\r\n"]));
        // A trailing CR is held until the next byte shows it is not half of
        // a CRLF; on a live stream the next keep-alive supplies that byte.
        self::assertSame($expected, self::parse(["id: evt_1\rdata: a\r\rdata: b\r\r", ': keep-alive']));
    }

    public function testCrlfSplitAcrossChunksIsOneLineEnd(): void
    {
        // The CR ends one chunk and the LF starts the next. Read as two line
        // ends, the LF is a blank line and dispatches the frame before its
        // second data line arrives.
        self::assertSame(
            [['message', "one\ntwo", null]],
            self::parse(["data: one\r", "\ndata: two\r\n\r\n"]),
        );
    }

    public function testFrameSplitAnywhereReassembles(): void
    {
        $wire = "event: message\nid: evt_9\ndata: {\"id\":\"evt_9\"}\n\n";
        $byByte = str_split($wire);
        self::assertSame([['message', '{"id":"evt_9"}', 'evt_9']], self::parse($byByte));
    }

    public function testMultiLineDataJoinsWithNewline(): void
    {
        self::assertSame([['message', "a\nb\nc", null]], self::parse(["data: a\ndata: b\ndata:c\n\n"]));
    }

    public function testOnlyOneLeadingSpaceIsDropped(): void
    {
        self::assertSame([['message', ' padded', null]], self::parse(["data:  padded\n\n"]));
    }

    public function testCommentsAndUnknownFieldsAreIgnored(): void
    {
        self::assertSame(
            [['timeout', '{"message":"bye"}', null]],
            self::parse([": keep-alive\n\nretry: 100\nfoo: bar\nevent: timeout\ndata: {\"message\":\"bye\"}\n\n"]),
        );
    }

    public function testAFrameWithoutDataIsNotDispatched(): void
    {
        self::assertSame([], self::parse(["event: timeout\nid: evt_1\n\n"]));
    }

    public function testAFieldWithNoColonHasAnEmptyValue(): void
    {
        self::assertSame([['message', '', null]], self::parse(["data\n\n"]));
    }

    public function testAControlFrameDoesNotInheritThePreviousId(): void
    {
        self::assertSame(
            [['message', 'x', 'evt_1'], ['timeout', 'y', null]],
            self::parse(["id: evt_1\ndata: x\n\nevent: timeout\ndata: y\n\n"]),
        );
    }

    public function testAnIdWithNulIsIgnored(): void
    {
        self::assertSame([['message', 'x', null]], self::parse(["id: a\0b\ndata: x\n\n"]));
    }

    public function testAnIncompleteFrameWaits(): void
    {
        $parser = new SseParser();
        self::assertSame([], $parser->feed('data: half'));
        $frames = $parser->feed("\n\n");
        self::assertCount(1, $frames);
        self::assertInstanceOf(SseFrame::class, $frames[0]);
        self::assertSame('half', $frames[0]->data);
    }
}
