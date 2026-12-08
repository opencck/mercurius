<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use OpenCCK\Domain\Group\PublicChannelPost;
use OpenCCK\Domain\Group\PublicChannel;
use OpenCCK\Domain\Repository\PublicChannelRepository;

/**
 * Behaviour every channel store must have: the in-memory fake locally, PostgreSQL on the server.
 */
abstract class PublicChannelRepositoryContract extends AsyncTestCase {
    protected PublicChannelRepository $publicChannels;

    public function testAChannelKeepsItsRightsAndReturnsWhatWasBefore(): void {
        self::assertNull($this->publicChannels->save(new PublicChannel('telegram', '-1002', 'Блог', true, true, false, true)));
        $before = $this->publicChannels->save(new PublicChannel('telegram', '-1002', 'Блог 2', false, false, false, false));

        self::assertSame([true, true], [$before?->canPost, $before?->available]);
        self::assertSame(['Блог 2', false], [$this->publicChannels->find('telegram', '-1002')?->title, $this->publicChannels->find('telegram', '-1002')?->available]);
        $this->publicChannels->save(new PublicChannel('telegram', '-1003', 'Афиша', true, false, false, true));
        self::assertSame(['Афиша', 'Блог 2'], array_map(static fn(PublicChannel $c): string => $c->title, $this->publicChannels->all()));
    }

    public function testPostsAreKeptEditedAndDeleted(): void {
        $this->publicChannels->save(new PublicChannel('telegram', '-1002', 'Блог', true, true, true, true));
        $this->publicChannels->savePost('telegram', '-1002', '1', 'первый', new DateTimeImmutable('2026-11-17 10:00 UTC'), false);
        $this->publicChannels->savePost('telegram', '-1002', '2', 'второй', new DateTimeImmutable('2026-11-17 11:00 UTC'), false);
        $this->publicChannels->savePost('telegram', '-1002', '1', 'первый, исправлен', new DateTimeImmutable('2026-11-17 12:00 UTC'), true);
        $this->publicChannels->savePost('telegram', '-9999', '1', 'чужой', new DateTimeImmutable(), false);

        self::assertSame(['второй', 'первый, исправлен'], array_map(static fn(PublicChannelPost $p): string => $p->text, $this->publicChannels->posts('telegram', '-1002', 10)));
        $first = $this->publicChannels->post('telegram', '-1002', '1');
        self::assertEquals(new DateTimeImmutable('2026-11-17 10:00 UTC'), $first?->postedAt, 'an edit keeps the time of the post');
        self::assertEquals(new DateTimeImmutable('2026-11-17 12:00 UTC'), $first?->editedAt);
        self::assertSame([], $this->publicChannels->posts('telegram', '-9999', 10), 'posts of an unknown channel are not kept');

        $this->publicChannels->deletePost('telegram', '-1002', '2');
        self::assertCount(1, $this->publicChannels->posts('telegram', '-1002', 10));
    }
}
