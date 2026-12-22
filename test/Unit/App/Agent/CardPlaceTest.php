<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use OpenCCK\App\Agent\CardPlace;
use PHPUnit\Framework\TestCase;

/**
 * Where a confirmation card goes when the person who decides sits in the chat of the run.
 *
 * spec: brief/agent-loop.md#место-карточки
 */
final class CardPlaceTest extends TestCase {
    /**
     * @param list<int> $online
     * @param array<string, int> $private chat id => the only member who reads it
     */
    private static function place(array $online = [7], array $private = ['ws:c5' => 7, 'ws:u7' => 7]): CardPlace {
        return new CardPlace(
            static fn(string $messenger, string $chat, int $member): bool => $messenger === 'ws' && ($private[$chat] ?? null) === $member,
            static fn(int $member): bool => in_array($member, $online, true),
            static fn(string $chat): string => str_starts_with($chat, 'ws:') ? 'ws' : (str_starts_with($chat, 'slack:') ? 'slack' : 'telegram'),
        );
    }

    public function testACardGoesIntoThePrivateChatOfTheAppWhereTheRunGoes(): void {
        self::assertSame('ws:c5', self::place()->here('ws', 'ws:c5', '', 7));
        self::assertSame('ws:u7', self::place()->here('ws', 'ws:u7', '', 7));
    }

    public function testAChatOthersReadAPlaceOfAMessengerAndAThreadKeepTheCardAway(): void {
        self::assertNull(self::place()->here('ws', 'ws:c6', '', 7), 'a chat of someone else, or a shared one');
        self::assertNull(self::place()->here('telegram', '42', '', 7), 'only the client app shows a card next to the turn');
        self::assertNull(self::place()->here('ws', 'ws:c5', 't1', 7));
    }

    public function testAClosedClientKeepsTheCardAway(): void {
        self::assertNull(self::place(online: [])->here('ws', 'ws:c5', '', 7));
    }

    public function testThePlaceIsToldInWords(): void {
        $place = self::place();

        self::assertSame('в этом чате', $place->words('ws:c5', 'ws:c5'));
        self::assertSame('в личном чате приложения', $place->words('ws:u7', 'ws:c5'));
        self::assertSame('в личном чате Telegram', $place->words('42', 'ws:c5'));
        self::assertSame('в личном чате Slack', $place->words('slack:U1', 'ws:c5'));
        self::assertSame('в личных чатах владельцев агента', $place->words('owners', 'ws:c5'));
    }

    public function testOnlyTheOneWhoReadsTheChatAlonePressesThere(): void {
        $place = self::place();

        self::assertTrue($place->alone('ws', 'ws:c5', 7));
        self::assertFalse($place->alone('ws', 'ws:c5', 8));
        self::assertFalse($place->alone('ws', 'ws:c6', 7));
    }
}
