<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\HomeMessenger;
use PHPUnit\Framework\TestCase;

/**
 * Where a member is reached when no chat is given.
 *
 * spec: brief/channels.md#домашний-мессенджер
 */
final class HomeMessengerTest extends TestCase {
    public function testTelegramByDefault(): void {
        self::assertSame('telegram', HomeMessenger::choose(null, ['telegram', 'ws']));
        self::assertSame('telegram', HomeMessenger::choose('  ', ['telegram', 'ws']));
    }

    public function testTheSettingWins(): void {
        self::assertSame('ws', HomeMessenger::choose('ws', ['telegram', 'ws']));
    }

    public function testAnUnknownSettingFallsBack(): void {
        self::assertSame('telegram', HomeMessenger::choose('slack', ['telegram', 'ws']));
    }

    public function testOnlyWebsocket(): void {
        self::assertSame('ws', HomeMessenger::choose(null, ['ws']));
    }
}
