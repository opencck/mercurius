<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Domain\Messenger;

use InvalidArgumentException;
use OpenCCK\Domain\Messenger\Place;
use PHPUnit\Framework\TestCase;

/**
 * A place in one string: the messenger, the chat and the thread, read back as they were, and the forms that leave the
 * core (the folder of a place, the id of a place for a peer, the id of the WebSocket API) as they were before.
 */
final class PlaceTest extends TestCase {
    public function testTheStringFormIsReadBack(): void {
        foreach ([new Place('telegram', '-100123', '45'), new Place('slack', 'slack:C1', '1700000000.000100'), new Place('websocket', 'ws:anna'), new Place('telegram', '42')] as $place) {
            self::assertTrue(Place::parse((string) $place)->equals($place), (string) $place);
        }
        self::assertSame('telegram:-100123#45', (string) new Place('telegram', '-100123', '45'));
        self::assertSame('websocket:ws:anna', (string) new Place('websocket', 'ws:anna'));
    }

    public function testAPlaceWithoutAThreadIsTheChat(): void {
        $topic = new Place('telegram', '-100123', '45');

        self::assertTrue($topic->hasThread());
        self::assertTrue($topic->chat()->equals(new Place('telegram', '-100123')));
        self::assertFalse($topic->chat()->hasThread());
    }

    public function testTheFormsThatLeaveTheCoreStayAsTheyWere(): void {
        $topic = new Place('telegram', '-100123', '45');

        self::assertSame('telegram_-100123_45', $topic->folder());
        self::assertSame('slack_slack_C1', (new Place('slack', 'slack:C1'))->folder(), 'a path holds letters, digits, _ and - only');
        self::assertSame('-100123/45', $topic->peerId());
        self::assertSame('-100123', $topic->chat()->peerId());
        self::assertSame('telegram:-100123:45', $topic->apiId());
        self::assertSame('telegram:-100123', $topic->chat()->apiId());
    }

    public function testABrokenStringIsRefused(): void {
        $refused = [];
        foreach (['', 'telegram', ':42', 'telegram:', 'telegram:42#'] as $text) {
            try {
                Place::parse($text);
            } catch (InvalidArgumentException) {
                $refused[] = $text;
            }
        }
        self::assertSame(['', 'telegram', ':42', 'telegram:', 'telegram:42#'], $refused);
    }
}
