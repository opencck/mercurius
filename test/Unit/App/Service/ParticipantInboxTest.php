<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\HomeChannel;
use OpenCCK\App\Service\ParticipantInbox;
use OpenCCK\Test\Support\FakeChannel;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use PHPUnit\Framework\TestCase;

/**
 * A participant is written in the home channel: in the chat of their identity there, not at the bare identity.
 *
 * spec: brief/channels.md#домашний-канал
 */
final class ParticipantInboxTest extends TestCase {
    protected function tearDown(): void {
        HomeChannel::usePrefixes([]);
    }

    public function testAWebsocketHomeReachesTheChatOfTheIdentity(): void {
        HomeChannel::usePrefixes(['ws' => 'ws:']);
        $members = new InMemoryMemberRepository();
        $owner = $members->ensureOwner('telegram', '42', 'Owner');
        $members->bindIdentity($owner->id, 'ws', 'p' . $owner->id);
        $channel = new FakeChannel();

        $told = (new ParticipantInbox($channel, $members, 'ws'))->tell($owner, 'итог');

        self::assertTrue($told);
        self::assertSame([['send', 'ws:p' . $owner->id, 'итог']], array_values(array_filter($channel->log, static fn(array $e): bool => $e[0] === 'send')));
    }

    public function testAPrivateChatIsOfItsPersonInEveryMessenger(): void {
        HomeChannel::usePrefixes(['ws' => 'ws:', 'slack' => 'slack:']);

        self::assertTrue(HomeChannel::isPrivateChatOf('telegram', '42', '42'));
        self::assertTrue(HomeChannel::isPrivateChatOf('slack', 'slack:U1', 'U1'));
        self::assertTrue(HomeChannel::isPrivateChatOf('ws', 'ws:p1', 'p1'));
        self::assertFalse(HomeChannel::isPrivateChatOf('telegram', '-100500', '42'), 'a group is nobody\'s private chat');
        self::assertFalse(HomeChannel::isPrivateChatOf('slack', 'slack:U1', 'U2'));
        self::assertFalse(HomeChannel::isPrivateChatOf('slack', 'slack:C1', 'U1'));
        self::assertFalse(HomeChannel::isPrivateChatOf('slack', 'slack:U1', ''));
    }

    public function testTheMessengerOfAChatIsKnownByItsPrefix(): void {
        HomeChannel::usePrefixes(['ws' => 'ws:', 'slack' => 'slack:']);

        self::assertSame('slack', HomeChannel::channelOfChat('slack:C1'));
        self::assertSame('ws', HomeChannel::channelOfChat('ws:p1'));
        self::assertSame('telegram', HomeChannel::channelOfChat('-100500'), 'a chat without a prefix is of Telegram, as the routing channel takes it');
    }

    public function testATelegramIdentityIsItsChat(): void {
        $members = new InMemoryMemberRepository();
        $owner = $members->ensureOwner('telegram', '42', 'Owner');

        self::assertSame('42', HomeChannel::chatOf('telegram', $members->externalId($owner->id, 'telegram')));
        self::assertNull(HomeChannel::chatOf('ws', null));
    }
}
