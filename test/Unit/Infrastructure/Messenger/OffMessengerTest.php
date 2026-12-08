<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Messenger;

use Mercurius\Messenger\MediaKind;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\SendErrorKind;
use OpenCCK\Infrastructure\Messenger\OffMessenger;
use PHPUnit\Framework\TestCase;

/**
 * A messenger that is switched off: whatever is sent there fails as "forbidden", nothing throws, nothing goes out.
 *
 * spec: brief/connections.md#вход-клиента-без-мессенджеров
 */
final class OffMessengerTest extends TestCase {
    public function testEverySendFailsQuietly(): void {
        $off = new OffMessenger('telegram');

        self::assertSame('telegram', $off->name());
        $sent = $off->send(new OutgoingMessage('42', 'hi'));
        self::assertFalse($sent->success);
        self::assertSame(SendErrorKind::Forbidden, $sent->errorKind);
        self::assertFalse($off->sendFile('42', 'a.txt', 'x')->success);
        self::assertFalse($off->sendMedia('42', MediaKind::Photo, 'a.png', 'x')->success);
        self::assertFalse($off->edit('42', '1', 'x')->success);
        self::assertFalse($off->delete('42', '1'));
        self::assertFalse($off->leave('42'));
        self::assertNull($off->download('f', 10));
        $off->typing('42');
        $off->answerCallback('c');
    }
}
