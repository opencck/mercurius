<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Mercurius\Messenger\ChatType;
use OpenCCK\App\Service\ConversationContexts;
use OpenCCK\App\Service\PlaceKind;
use PHPUnit\Framework\TestCase;

/**
 * Whether a place is shared is the channel's word, not the look of its id.
 *
 * spec: brief/channels.md#место-и-вид-чата
 */
final class PlaceKindTest extends TestCase {
    protected function tearDown(): void {
        PlaceKind::use(\OpenCCK\Test\Support\TelegramIds::kinds());
        PlaceKind::useTopics(null);
    }

    public function testAThreadIsAPlaceOfItsOwnOnlyWhereTheMessengerHasTopics(): void {
        // spec: brief/channels.md#slack-каналы-и-треды — a project is bound to a channel of Slack as a whole
        PlaceKind::useTopics(static fn(string $chatId): bool => !str_starts_with($chatId, 'slack:'));

        self::assertSame('7', PlaceKind::placeThread('-100500', '7'), 'a forum topic of Telegram is a place');
        self::assertSame('', PlaceKind::placeThread('slack:C1', '4.0'), 'a thread of Slack is its channel');

        $projects = new \OpenCCK\Test\Support\InMemoryProjectRepository();
        $shop = $projects->create('Shop', 'goal', 1);
        $projects->activate('slack', 'slack:C1', $shop->id);
        self::assertSame($shop->id, $projects->active('slack', 'slack:C1', '4.0')?->id);
        $projects->activate('slack', 'slack:C1', null, '4.0');
        self::assertNull($projects->active('slack', 'slack:C1'), 'unbinding in a thread unbinds the channel');
    }

    public function testWithoutAWordOfTheChannelEveryThreadIsAPlace(): void {
        self::assertSame('5', PlaceKind::placeThread('1001', '5'));
    }

    private static function slackLike(): void {
        PlaceKind::use(static fn(string $chatId): ChatType => str_starts_with($chatId, 'x:C') ? ChatType::Group : ChatType::Private);
    }

    public function testWithoutAChannelEveryPlaceIsPrivate(): void {
        PlaceKind::use(null);

        self::assertSame(ChatType::Private, PlaceKind::kindOf('-1005'));
        self::assertFalse(PlaceKind::shared('-1005'));
    }

    public function testTheChannelTellsTheKind(): void {
        self::slackLike();

        self::assertTrue(PlaceKind::shared('x:C1'));
        self::assertFalse(PlaceKind::shared('-1005'), 'a minus means nothing to this channel');
    }

    public function testAThreadIsSharedUnlessTheChannelCallsItsChatPrivate(): void {
        // spec: brief/channels.md#slack-личка-и-вкладка-агента — a thread of a private chat is still the person's own
        self::assertFalse(PlaceKind::shared('1001', '5'), 'the channel called the chat private');
        self::assertTrue(PlaceKind::shared('-1001', '5'));
        self::assertFalse(PlaceKind::shared('1001'));

        PlaceKind::use(static fn(string $chatId): ?ChatType => null);
        self::assertTrue(PlaceKind::shared('1001', '5'), 'the channel cannot tell: a branch is shared, to be safe');
        self::assertFalse(PlaceKind::shared('1001'));
    }

    public function testSlackLikeGroupIdWithoutMinusIsShared(): void {
        self::slackLike();

        self::assertFalse(ConversationContexts::isPrivate('x:C1'));
        self::assertTrue(ConversationContexts::isPrivate('x:D1'));
    }
}
