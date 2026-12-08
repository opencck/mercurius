<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use Mercurius\Messenger\IncomingMembership;
use Mercurius\Messenger\IncomingPost;
use Mercurius\Messenger\MembershipHandler;
use OpenCCK\App\Service\PublicChannelRegistry;
use OpenCCK\App\Service\MembershipRouter;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryPublicChannelRepository;
use Psr\Log\NullLogger;

/**
 * The bot learns its rights in a channel from Telegram and keeps what the channel published.
 */
final class PublicChannelRegistryTest extends AsyncTestCase {
    private FakeMessenger $chat;
    private InMemoryPublicChannelRepository $publicChannels;
    private PublicChannelRegistry $registry;
    private int $update = 0;

    protected function setUp(): void {
        parent::setUp();
        $this->chat = new FakeMessenger();
        $this->publicChannels = new InMemoryPublicChannelRepository();
        $this->registry = new PublicChannelRegistry($this->publicChannels, $this->chat, '42', new NullLogger());
    }

    /** @param array<string, bool> $rights */
    private function member(string $status, array $rights = [], string $type = 'channel'): void {
        $this->registry->handleMembership(new IncomingMembership('telegram', '-1002', 'Блог', $type, '42', 'Owner', $status, 'left', (string) ++$this->update, $rights));
    }

    public function testAnAdminWithTheRightToPostMakesTheChannelAvailableAndTheAgentOwnerIsTold(): void {
        $this->member('administrator', ['can_post_messages' => true, 'can_edit_messages' => true, 'can_delete_messages' => false]);

        $messenger = $this->publicChannels->find('telegram', '-1002');
        self::assertSame([true, true, true, false], [$messenger?->available, $messenger?->canPost, $messenger?->canEdit, $messenger?->canDelete]);
        self::assertStringContainsString('администратор канала «Блог»', implode("\n", $this->chat->texts('send')));
        self::assertStringContainsString('публикация, правка', implode("\n", $this->chat->texts('send')));

        $this->member('administrator', ['can_post_messages' => true, 'can_edit_messages' => true, 'can_delete_messages' => false]);
        self::assertCount(1, $this->chat->texts('send'), 'the same rights again — no message');

        $this->member('left');
        self::assertFalse($this->publicChannels->find('telegram', '-1002')?->available);
        self::assertStringContainsString('больше не могу публиковать в канале «Блог»', implode("\n", $this->chat->texts('send')));
    }

    public function testAnAdminWithoutTheRightToPostIsNotAvailableAndGroupsAreNotChannels(): void {
        $this->member('administrator', ['can_post_messages' => false]);
        self::assertFalse($this->publicChannels->find('telegram', '-1002')?->available);

        $this->registry->handleMembership(new IncomingMembership('telegram', '-100500', 'Дом', 'supergroup', '42', 'Owner', 'member', 'left', '99'));
        self::assertNull($this->publicChannels->find('telegram', '-100500'));
    }

    public function testPostsOfTheChannelAreKept(): void {
        $this->member('creator');
        $this->registry->handlePost(new IncomingPost('telegram', '-1002', 'Блог', '31', 'Новый пост', new DateTimeImmutable('2026-11-17 10:00 UTC'), false, '1'));
        $this->registry->handlePost(new IncomingPost('telegram', '-1002', 'Блог', '31', 'Исправленный пост', new DateTimeImmutable('2026-11-17 11:00 UTC'), true, '2'));

        self::assertSame('Исправленный пост', $this->publicChannels->post('telegram', '-1002', '31')?->text);
        self::assertTrue($this->publicChannels->find('telegram', '-1002')?->canDelete, 'the creator may do everything');
    }

    public function testTheRouterHandsAChangeToEveryHandler(): void {
        $seen = new class implements MembershipHandler {
            public int $count = 0;

            public function handleMembership(IncomingMembership $change): void {
                $this->count++;
            }
        };
        (new MembershipRouter([$seen, $this->registry]))->handleMembership(new IncomingMembership('telegram', '-1002', 'Блог', 'channel', '42', null, 'creator', null, '7'));

        self::assertSame(1, $seen->count);
        self::assertNotNull($this->publicChannels->find('telegram', '-1002'));
    }
}
