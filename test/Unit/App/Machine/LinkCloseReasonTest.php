<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use OpenCCK\App\Machine\LinkCloseReason;
use PHPUnit\Framework\TestCase;

/** spec: brief/connections.md#причина-потери-связи */
final class LinkCloseReasonTest extends TestCase {
    /** @return iterable<string, array{string, string, ?string, ?int, bool, bool}> */
    public static function ends(): iterable {
        yield 'the device said goodbye' => ['peer', 'peer', 'peer', 1000, true, false];
        yield 'no goodbye' => ['gone', 'peer', 'peer', 1006, false, false];
        yield 'silent to pings' => ['ping', 'server', 'peer', 1008, false, false];
        yield 'a new entrance' => ['displaced', 'server', 'displaced', 1000, false, false];
        yield 'a write failed' => ['write_failed', 'server', 'write', 1000, false, false];
        yield 'a write was not taken' => ['write_timeout', 'server', 'write', 1000, false, true];
        yield 'a broken rule' => ['protocol', 'server', 'protocol', 4002, false, false];
        yield 'a message too big' => ['protocol', 'server', 'peer', 4002, false, false];
        yield 'disconnected by a person' => ['revoked', 'server', 'revoked', 1000, false, false];
        yield 'nobody serves it' => ['unserved', 'server', 'unserved', 1000, false, false];
        yield 'the app stops' => ['shutdown', 'server', 'peer', 1001, false, false];
        yield 'closed without a word' => ['closed', 'server', 'closed', 1000, false, false];
        yield 'nothing known' => ['unknown', 'server', null, null, false, false];
    }

    /** @dataProvider ends */
    public function testEveryEndHasItsWord(string $word, string $by, ?string $cause, ?int $code, bool $byPeer, bool $timedOut): void {
        $reason = LinkCloseReason::of($cause, $code, $byPeer, $timedOut);
        self::assertSame([$word, $by], [$reason->value, $reason->by()]);
    }
}
