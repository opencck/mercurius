<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use OpenCCK\Domain\Repository\AppChatMarkRepository;

/** Behaviour every store of marks on chats must have: the in-memory fake locally, PostgreSQL on the server. */
abstract class AppChatMarkRepositoryContract extends AsyncTestCase {
    protected AppChatMarkRepository $marks;
    protected int $member = 1;
    protected int $other = 2;

    public function testAReadMarkAndAPinAreKeptPerMemberAndChat(): void {
        self::assertSame([], $this->marks->of($this->member));

        $this->marks->read($this->member, 'ws:c1', new DateTimeImmutable('2026-12-11 10:00:00+00:00'));
        self::assertTrue($this->marks->pin($this->member, 'ws:c2', true));
        $this->marks->read($this->other, 'ws:c1', new DateTimeImmutable('2026-12-11 11:00:00+00:00'));

        $mine = $this->marks->of($this->member);
        self::assertSame(['ws:c1', 'ws:c2'], self::sorted(array_keys($mine)));
        self::assertSame('2026-12-11T10:00:00+00:00', $mine['ws:c1']['readAt']?->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM));
        self::assertFalse($mine['ws:c1']['pinned']);
        self::assertNull($mine['ws:c2']['readAt']);
        self::assertTrue($mine['ws:c2']['pinned']);

        // a pin keeps the read mark, a read keeps the pin
        $this->marks->pin($this->member, 'ws:c1', true);
        $this->marks->read($this->member, 'ws:c2', new DateTimeImmutable('2026-12-11 12:00:00+00:00'));
        $mine = $this->marks->of($this->member);
        self::assertTrue($mine['ws:c1']['pinned']);
        self::assertNotNull($mine['ws:c1']['readAt']);
        self::assertTrue($mine['ws:c2']['pinned']);
        self::assertNotNull($mine['ws:c2']['readAt']);
    }

    public function testSeedMarksReadOnlyTheChatsWithoutAMarkAndWithinTheBound(): void {
        $old = new DateTimeImmutable('2026-12-11 09:00:00+00:00');
        $now = new DateTimeImmutable('2026-12-11 10:00:00+00:00');
        $this->marks->read($this->member, 'ws:c1', $old);
        self::assertTrue($this->marks->pin($this->member, 'ws:c2', true));

        $this->marks->seed($this->member, ['ws:c1', 'ws:c2', 'ws:c3'], $now);

        $mine = $this->marks->of($this->member);
        $utc = new \DateTimeZone('UTC');
        self::assertSame('09:00', $mine['ws:c1']['readAt']?->setTimezone($utc)->format('H:i'), 'a mark is kept');
        self::assertNull($mine['ws:c2']['readAt'], 'a pin without a read mark is a mark too');
        self::assertTrue($mine['ws:c2']['pinned']);
        self::assertSame('10:00', $mine['ws:c3']['readAt']?->setTimezone($utc)->format('H:i'));
        self::assertFalse($mine['ws:c3']['pinned']);
        $this->marks->seed($this->member, [], $now);

        // no more than the bound: what does not fit stays without a mark
        $many = [];
        for ($i = 10; $i < AppChatMarkRepository::MARKS_MAX + 20; $i++) {
            $many[] = 'ws:c' . $i;
        }
        $this->marks->seed($this->member, $many, $now);
        $mine = $this->marks->of($this->member);
        self::assertCount(AppChatMarkRepository::MARKS_MAX, $mine);
        self::assertArrayHasKey('ws:c10', $mine, 'in the order given');
        self::assertArrayNotHasKey('ws:c' . (AppChatMarkRepository::MARKS_MAX + 19), $mine);
        self::assertSame([], $this->marks->of($this->other));
    }

    public function testAtMostFiftyPinned(): void {
        for ($i = 1; $i <= AppChatMarkRepository::PINNED_MAX; $i++) {
            self::assertTrue($this->marks->pin($this->member, 'ws:c' . $i, true));
        }
        self::assertFalse($this->marks->pin($this->member, 'ws:c999', true));
        // pinning one already pinned and unpinning are always taken
        self::assertTrue($this->marks->pin($this->member, 'ws:c1', true));
        self::assertTrue($this->marks->pin($this->member, 'ws:c1', false));
        self::assertTrue($this->marks->pin($this->member, 'ws:c999', true));
        self::assertTrue($this->marks->pin($this->other, 'ws:c1', true));
    }

    public function testPastTheBoundTheOldestUnpinnedMarkGoes(): void {
        $this->marks->pin($this->member, 'ws:c0', true);
        $at = new DateTimeImmutable('2026-12-11 10:00:00+00:00');
        for ($i = 1; $i < AppChatMarkRepository::MARKS_MAX; $i++) {
            $this->marks->read($this->member, 'ws:c' . $i, $at);
        }
        self::assertCount(AppChatMarkRepository::MARKS_MAX, $this->marks->of($this->member));

        $this->marks->read($this->member, 'ws:c5000', $at);

        $mine = $this->marks->of($this->member);
        self::assertCount(AppChatMarkRepository::MARKS_MAX, $mine);
        self::assertArrayHasKey('ws:c0', $mine, 'a pinned mark stays');
        self::assertArrayHasKey('ws:c5000', $mine);
        self::assertArrayNotHasKey('ws:c1', $mine, 'the oldest unpinned goes');
    }

    public function testMarksGoWithTheChatAndWithTheMemberLeaving(): void {
        $at = new DateTimeImmutable('2026-12-11 10:00:00+00:00');
        $this->marks->read($this->member, 'ws:c1', $at);
        $this->marks->read($this->other, 'ws:c1', $at);
        $this->marks->read($this->member, 'ws:c2', $at);

        $this->marks->forget($this->member, 'ws:c2');
        self::assertSame(['ws:c1'], array_keys($this->marks->of($this->member)));

        $this->marks->forgetChat('ws:c1');
        self::assertSame([], $this->marks->of($this->member));
        self::assertSame([], $this->marks->of($this->other));
    }

    /**
     * @param list<string> $keys
     * @return list<string>
     */
    private static function sorted(array $keys): array {
        sort($keys);
        return $keys;
    }
}
