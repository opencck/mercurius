<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Domain\Repository\AppChatRepository;

/**
 * Behaviour every store of the chats of the client app must have: the in-memory fake locally, PostgreSQL on the server.
 */
abstract class AppChatRepositoryContract extends AsyncTestCase {
    protected AppChatRepository $chats;

    /** A new member in the store the repository works with. */
    abstract protected function member(): int;

    /** A new project in the store the repository works with. */
    abstract protected function project(): int;

    public function testPrivateAndSharedChatsAreCreated(): void {
        $anna = $this->member();
        $project = $this->project();

        $private = $this->chats->create(AppChat::PRIVATE, null, $anna, 'Заметки');
        $shared = $this->chats->create(AppChat::SHARED, $project, $anna, 'Сайт');

        self::assertSame([AppChat::PRIVATE, null, $anna, 'Заметки', false, null, null], [
            $private->kind, $private->projectId, $private->creatorId, $private->title, $private->mentionOnly,
            $private->archivedAt, $private->lastMessageAt,
        ]);
        self::assertSame([AppChat::SHARED, $project], [$shared->kind, $shared->projectId]);
        self::assertSame('ws:c' . $shared->id, $shared->place());
        self::assertEquals($shared, $this->chats->find($shared->id));
        self::assertNull($this->chats->find($shared->id + 1000));
        self::assertSame([$anna], $this->chats->members($shared->id), 'the creator of a shared chat is its first member');
    }

    public function testAPrivateChatMayLieInAProject(): void {
        $project = $this->project();

        self::assertSame($project, $this->chats->create(AppChat::PRIVATE, $project, $this->member(), 'Мой')->projectId);
    }

    public function testASharedChatNeedsAProject(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->chats->create(AppChat::SHARED, null, $this->member(), 'Без проекта');
    }

    public function testAPrivateChatOfAProjectBecomesSharedOnce(): void {
        $anna = $this->member();
        $project = $this->project();
        $chat = $this->chats->create(AppChat::PRIVATE, $project, $anna, 'Черновик');
        $alone = $this->chats->create(AppChat::PRIVATE, null, $anna, 'Заметки');

        self::assertTrue($this->chats->share($chat->id));
        $shared = $this->chats->find($chat->id);
        self::assertSame([AppChat::SHARED, $project, $anna, 'Черновик'], [$shared?->kind, $shared?->projectId, $shared?->creatorId, $shared?->title]);
        self::assertSame([$anna], $this->chats->members($chat->id), 'the creator stays its member');
        $boris = $this->member();
        $this->chats->join($chat->id, $boris);
        self::assertSame([$anna, $boris], $this->chats->members($chat->id));

        self::assertFalse($this->chats->share($chat->id), 'shared already');
        self::assertFalse($this->chats->share($alone->id), 'without a project');
        self::assertSame(AppChat::PRIVATE, $this->chats->find($alone->id)?->kind);
        self::assertFalse($this->chats->share($chat->id + 1000));
    }

    public function testAnUnknownKindIsRefused(): void {
        $this->expectException(InvalidArgumentException::class);
        $this->chats->create('group', null, $this->member(), 'x');
    }

    public function testATitleIsNotEmptyAndBounded(): void {
        $anna = $this->member();
        $chat = $this->chats->create(AppChat::PRIVATE, null, $anna, str_repeat('я', AppChat::MAX_TITLE));
        self::assertSame(AppChat::MAX_TITLE, mb_strlen($chat->title));

        foreach (['', '   ', str_repeat('я', AppChat::MAX_TITLE + 1)] as $title) {
            try {
                $this->chats->create(AppChat::PRIVATE, null, $anna, $title);
                self::fail('refused: ' . $title);
            } catch (InvalidArgumentException) {
            }
            try {
                $this->chats->rename($chat->id, $title);
                self::fail('refused: ' . $title);
            } catch (InvalidArgumentException) {
            }
        }
    }

    public function testIdOfReadsOnlyTheChatsOfTheClientApp(): void {
        self::assertSame(12, AppChat::idOf('ws:c12'));
        self::assertSame(1, AppChat::idOf('ws:c1'));
        foreach (['ws:p12', 'ws:c0', 'ws:c01', 'ws:c12#x', 'ws:c', 'ws:c-1', 'ws:c 1', 'ws:c1 ', 'tg:c12', 'ws:c12a', 'ws:c99999999999999999999', "ws:c12\n"] as $chatId) {
            self::assertNull(AppChat::idOf($chatId), $chatId);
        }
    }

    public function testOfMemberGivesOwnPrivateChatsAndJoinedSharedOnes(): void {
        $anna = $this->member();
        $boris = $this->member();
        $project = $this->project();

        $mine = $this->chats->create(AppChat::PRIVATE, null, $anna, 'Моё');
        $this->chats->create(AppChat::PRIVATE, null, $boris, 'Чужое');
        $joined = $this->chats->create(AppChat::SHARED, $project, $boris, 'Вместе');
        $this->chats->create(AppChat::SHARED, $project, $boris, 'Без Анны');
        $this->chats->join($joined->id, $anna);

        $ids = array_map(static fn(AppChat $c): int => $c->id, $this->chats->ofMember($anna));
        sort($ids);
        self::assertSame([$mine->id, $joined->id], $ids);
        self::assertCount(3, $this->chats->ofMember($boris));
    }

    public function testOfMemberPutsTheNewestMessageFirst(): void {
        $anna = $this->member();
        $quiet = $this->chats->create(AppChat::PRIVATE, null, $anna, 'Тихий');
        $old = $this->chats->create(AppChat::PRIVATE, null, $anna, 'Старый');
        $new = $this->chats->create(AppChat::PRIVATE, null, $anna, 'Новый');
        $quieter = $this->chats->create(AppChat::PRIVATE, null, $anna, 'Тише');

        $this->chats->touch($old->id, new DateTimeImmutable('2026-12-01 10:00:00+00:00'));
        $this->chats->touch($new->id, new DateTimeImmutable('2026-12-02 10:00:00+00:00'));

        self::assertSame(
            [$new->id, $old->id, $quieter->id, $quiet->id],
            array_map(static fn(AppChat $c): int => $c->id, $this->chats->ofMember($anna)),
            'newest message first, chats without messages last, the newer of them first',
        );
        self::assertSame(
            (new DateTimeImmutable('2026-12-02 10:00:00+00:00'))->getTimestamp(),
            $this->chats->find($new->id)?->lastMessageAt?->getTimestamp(),
        );
    }

    public function testTouchNeverMovesTheTimeBack(): void {
        $chat = $this->chats->create(AppChat::PRIVATE, null, $this->member(), 'Чат');
        $this->chats->touch($chat->id, new DateTimeImmutable('2026-12-02 10:00:00+00:00'));
        $this->chats->touch($chat->id, new DateTimeImmutable('2026-12-01 10:00:00+00:00'));

        self::assertSame(
            (new DateTimeImmutable('2026-12-02 10:00:00+00:00'))->getTimestamp(),
            $this->chats->find($chat->id)?->lastMessageAt?->getTimestamp(),
        );
    }

    public function testArchivedChatsAreListedOnlyWhenAsked(): void {
        $anna = $this->member();
        $live = $this->chats->create(AppChat::PRIVATE, null, $anna, 'Живой');
        $gone = $this->chats->create(AppChat::PRIVATE, null, $anna, 'В архиве');

        $this->chats->archive($gone->id, true);

        self::assertNotNull($this->chats->find($gone->id)?->archivedAt);
        self::assertSame([$live->id], array_map(static fn(AppChat $c): int => $c->id, $this->chats->ofMember($anna)));
        self::assertSame([$gone->id], array_map(static fn(AppChat $c): int => $c->id, $this->chats->ofMember($anna, true)));

        $this->chats->archive($gone->id, false);
        self::assertNull($this->chats->find($gone->id)?->archivedAt);
        self::assertCount(2, $this->chats->ofMember($anna));
    }

    public function testJoinTwiceIsOneMembershipAndLeaveEndsIt(): void {
        $anna = $this->member();
        $boris = $this->member();
        $chat = $this->chats->create(AppChat::SHARED, $this->project(), $anna, 'Общий');

        $this->chats->join($chat->id, $boris);
        $this->chats->join($chat->id, $boris);
        $members = $this->chats->members($chat->id);
        sort($members);
        self::assertSame([$anna, $boris], $members);

        $this->chats->leave($chat->id, $boris);
        $this->chats->leave($chat->id, $boris);
        self::assertSame([$anna], $this->chats->members($chat->id));
        self::assertSame([], $this->chats->members($chat->id + 1000));
    }

    public function testAPrivateChatTakesNobodyElse(): void {
        $anna = $this->member();
        $chat = $this->chats->create(AppChat::PRIVATE, null, $anna, 'Личный');

        $this->chats->join($chat->id, $anna);
        self::assertSame([$anna], $this->chats->members($chat->id));
        $this->expectException(DomainException::class);
        $this->chats->join($chat->id, $this->member());
    }

    public function testRenameMentionOnlyAndDelete(): void {
        $chat = $this->chats->create(AppChat::SHARED, $this->project(), $this->member(), 'Было');

        $this->chats->rename($chat->id, 'Стало');
        $this->chats->setMentionOnly($chat->id, true);
        $found = $this->chats->find($chat->id);
        self::assertSame(['Стало', true], [$found?->title, $found?->mentionOnly]);

        $this->chats->setMentionOnly($chat->id, false);
        self::assertFalse($this->chats->find($chat->id)?->mentionOnly);

        $this->chats->delete($chat->id);
        self::assertNull($this->chats->find($chat->id));
        self::assertSame([], $this->chats->members($chat->id));
    }

    public function testOfProjectAndTheCounts(): void {
        $anna = $this->member();
        $boris = $this->member();
        $project = $this->project();
        $other = $this->project();

        $a = $this->chats->create(AppChat::SHARED, $project, $anna, 'Первый');
        $b = $this->chats->create(AppChat::PRIVATE, $project, $boris, 'Второй');
        $this->chats->create(AppChat::SHARED, $other, $boris, 'Другой проект');
        $this->chats->create(AppChat::PRIVATE, null, $anna, 'Вне проекта');
        $this->chats->archive($a->id, true);
        $this->chats->join($a->id, $boris);

        $ids = array_map(static fn(AppChat $c): int => $c->id, $this->chats->ofProject($project));
        sort($ids);
        self::assertSame([$a->id, $b->id], $ids, 'archived chats of a project are listed too');
        self::assertSame(2, $this->chats->countOfProject($project));
        self::assertSame(1, $this->chats->countOfProject($other));
        self::assertSame(2, $this->chats->countOfMember($anna), 'the chats a member created, archived ones too');
        self::assertSame(2, $this->chats->countOfMember($boris), 'a joined chat is not counted');
        $kinds = $this->chats->countByKind();
        ksort($kinds);
        self::assertSame([AppChat::PRIVATE => 2, AppChat::SHARED => 2], $kinds);
    }
}
