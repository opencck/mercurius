<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\HomeChannel;
use OpenCCK\App\Service\PersonalPlace;
use OpenCCK\Test\Support\FakeChannel;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use PHPUnit\Framework\TestCase;

/**
 * A member is written in the home channel: in the chat of their identity there, not at the bare identity.
 *
 * spec: brief/channels.md#домашний-канал
 */
final class PersonalPlaceTest extends TestCase {
    protected function tearDown(): void {
        HomeChannel::usePrefixes([]);
    }

    public function testAWebsocketHomeReachesTheChatOfTheMessengerAccount(): void {
        HomeChannel::usePrefixes(['ws' => 'ws:']);
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');
        $members->bindMessengerAccount($agentOwner->id, 'ws', 'p' . $agentOwner->id);
        $channel = new FakeChannel();

        $told = (new PersonalPlace($channel, $members, 'ws'))->tell($agentOwner, 'итог');

        self::assertTrue($told);
        self::assertSame([['send', 'ws:p' . $agentOwner->id, 'итог']], array_values(array_filter($channel->log, static fn(array $e): bool => $e[0] === 'send')));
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

    public function testAPersonIsWrittenToWhereTheyWroteLastOrWhereAsked(): void {
        // spec: brief/channels.md#домашний-канал — the messenger written from last, unless another one is asked for
        HomeChannel::usePrefixes(['slack' => 'slack:']);
        $members = new InMemoryMemberRepository();
        $anna = $members->createVisitor('telegram', '77', 'Анна');
        $members->moveMessengerAccount('slack', 'U7', $anna->id);

        self::assertSame(['telegram', '77'], HomeChannel::personChat($members, $anna->id, 'telegram'), 'nobody wrote: the home channel');
        $members->seen('slack', 'U7', new \DateTimeImmutable('2026-12-05 10:00 UTC'));
        self::assertSame(['slack', 'slack:U7'], HomeChannel::personChat($members, $anna->id, 'telegram'));
        self::assertSame(['telegram', '77'], HomeChannel::personChat($members, $anna->id, 'telegram', 'telegram'), 'asked for Telegram');
        self::assertSame(['slack', 'slack:U7'], HomeChannel::personChat($members, $anna->id, 'telegram', 'Slack'));
        self::assertNull(HomeChannel::personChat($members, $anna->id, 'telegram', 'whatsapp'), 'no account there');

        $bob = $members->createVisitor('slack', 'U8', 'Боб');
        self::assertSame(['slack', 'slack:U8'], HomeChannel::personChat($members, $bob->id, 'telegram'), 'no account at home: any of theirs');
    }

    public function testTheMessengerOfAChatIsKnownByItsPrefix(): void {
        HomeChannel::usePrefixes(['ws' => 'ws:', 'slack' => 'slack:']);

        self::assertSame('slack', HomeChannel::channelOfChat('slack:C1'));
        self::assertSame('ws', HomeChannel::channelOfChat('ws:p1'));
        self::assertSame('telegram', HomeChannel::channelOfChat('-100500'), 'a chat without a prefix is of Telegram, as the routing channel takes it');
    }

    public function testATelegramMessengerAccountIsItsChat(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('telegram', '42', 'Owner');

        self::assertSame('42', HomeChannel::chatOf('telegram', $members->externalId($agentOwner->id, 'telegram')));
        self::assertNull(HomeChannel::chatOf('ws', null));
    }
}
