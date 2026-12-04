<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Mercurius\Messenger\ChatKind;
use OpenCCK\App\Service\ConversationPlaces;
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
    }

    private static function slackLike(): void {
        PlaceKind::use(static fn(string $chatId): ChatKind => str_starts_with($chatId, 'x:C') ? ChatKind::Group : ChatKind::Private);
    }

    public function testWithoutAChannelEveryPlaceIsPrivate(): void {
        PlaceKind::use(null);

        self::assertSame(ChatKind::Private, PlaceKind::kindOf('-1005'));
        self::assertFalse(PlaceKind::shared('-1005'));
    }

    public function testTheChannelTellsTheKind(): void {
        self::slackLike();

        self::assertTrue(PlaceKind::shared('x:C1'));
        self::assertFalse(PlaceKind::shared('-1005'), 'a minus means nothing to this channel');
    }

    public function testAThreadIsShared(): void {
        self::assertTrue(PlaceKind::shared('1001', '5'));
        self::assertFalse(PlaceKind::shared('1001'));
    }

    public function testSlackLikeGroupIdWithoutMinusIsShared(): void {
        self::slackLike();

        self::assertFalse(ConversationPlaces::isPrivate('x:C1'));
        self::assertTrue(ConversationPlaces::isPrivate('x:D1'));
    }
}
