<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\HomeChannel;
use PHPUnit\Framework\TestCase;

/**
 * Where a participant is reached when no chat is given.
 *
 * spec: brief/channels.md#домашний-канал
 */
final class HomeChannelTest extends TestCase {
    public function testTelegramByDefault(): void {
        self::assertSame('telegram', HomeChannel::choose(null, ['telegram', 'ws']));
        self::assertSame('telegram', HomeChannel::choose('  ', ['telegram', 'ws']));
    }

    public function testTheSettingWins(): void {
        self::assertSame('ws', HomeChannel::choose('ws', ['telegram', 'ws']));
    }

    public function testAnUnknownSettingFallsBack(): void {
        self::assertSame('telegram', HomeChannel::choose('slack', ['telegram', 'ws']));
    }

    public function testOnlyWebsocket(): void {
        self::assertSame('ws', HomeChannel::choose(null, ['ws']));
    }
}
