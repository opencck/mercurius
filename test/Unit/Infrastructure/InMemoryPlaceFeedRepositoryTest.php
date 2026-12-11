<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure;

use DateTimeImmutable;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\Infrastructure\Repository\InMemoryPlaceFeedRepository;
use PHPUnit\Framework\TestCase;

final class InMemoryPlaceFeedRepositoryTest extends TestCase {
    private static function entry(string $messageId, string $text, string $at, string $thread = '7'): PlaceFeedEntry {
        return new PlaceFeedEntry(0, 'telegram', '-100', $thread, $messageId, PlaceFeedEntry::PERSON, 'Аня', $text, null, [], new DateTimeImmutable($at));
    }

    public function testAPageIsTheNewestOfThePeriodOldestFirst(): void {
        $feed = new InMemoryPlaceFeedRepository();
        foreach (['1' => '2026-12-01T10:00:00Z', '2' => '2026-12-02T10:00:00Z', '3' => '2026-12-03T10:00:00Z', '4' => '2026-12-04T10:00:00Z'] as $id => $at) {
            $feed->put(self::entry((string) $id, 'm' . $id, $at));
        }
        $feed->put(self::entry('9', 'другая тема', '2026-12-04T11:00:00Z', '8'));

        $page = $feed->page('telegram', '-100', '7', null, null, null, 2);
        self::assertSame(['m3', 'm4'], array_map(static fn(PlaceFeedEntry $e): string => $e->text, $page));
        $older = $feed->page('telegram', '-100', '7', null, null, $page[0]->id, 10);
        self::assertSame(['m1', 'm2'], array_map(static fn(PlaceFeedEntry $e): string => $e->text, $older), 'before pages back');
        $period = $feed->page('telegram', '-100', '7', new DateTimeImmutable('2026-12-02T00:00:00Z'), new DateTimeImmutable('2026-12-03T23:00:00Z'), null, 10);
        self::assertSame(['m2', 'm3'], array_map(static fn(PlaceFeedEntry $e): string => $e->text, $period));
    }

    /** spec: brief/client-app.md#отметки-чатов */
    public function testActivityGivesTheNewestEntryAndTheUnreadCountOfEachPlace(): void {
        $feed = new InMemoryPlaceFeedRepository();
        $feed->put(self::entry('1', 'a', '2026-12-01T10:00:00Z'));
        $feed->put(self::entry('2', 'b', '2026-12-02T10:00:00Z'));
        $feed->put(self::entry('3', 'c', '2026-12-03T10:00:00Z', '8'));

        $got = $feed->activity([
            'topic' => ['messenger' => 'telegram', 'chatId' => '-100', 'threadId' => '7', 'since' => new DateTimeImmutable('2026-12-01T12:00:00Z')],
            'all' => ['messenger' => 'telegram', 'chatId' => '-100', 'threadId' => '*', 'since' => null],
            'none' => ['messenger' => 'slack', 'chatId' => 'C1', 'threadId' => '', 'since' => null],
        ], 2);

        self::assertSame(1, $got['topic']['unread']);
        self::assertSame('2026-12-02', $got['topic']['last']?->format('Y-m-d'));
        self::assertSame(2, $got['all']['unread'], 'at most the max');
        self::assertSame('2026-12-03', $got['all']['last']?->format('Y-m-d'));
        self::assertSame(['last' => null, 'unread' => 0], $got['none']);
    }

    public function testTheSameMessageIsOneEntryAndAnEditOrADeletionFollowsIt(): void {
        $feed = new InMemoryPlaceFeedRepository();
        $id = $feed->put(self::entry('5', 'Выполняю…', '2026-12-04T10:00:00Z'));
        self::assertSame($id, $feed->put(self::entry('5', 'ещё раз', '2026-12-04T10:00:01Z')));
        self::assertSame('Готово', $feed->edit('telegram', '-100', '5', 'Готово')?->text, 'an edit gives the entry as it is now');
        self::assertNull($feed->edit('telegram', '-200', '5', 'x'));

        self::assertSame('Готово', $feed->find($id)?->text);
        self::assertSame($id, $feed->remove('telegram', '-100', '5')?->id, 'a removal gives the entry that left');
        self::assertNull($feed->find($id));
        self::assertNull($feed->remove('telegram', '-100', '5'));
    }

    public function testAKeptFileIsGivenBackAndGoesWithItsEntry(): void {
        $feed = new InMemoryPlaceFeedRepository();
        $id = $feed->put(self::entry('5', 'кадр', '2026-12-04T10:00:00Z'));
        $feed->keep($id, 0, 'PNG');

        self::assertSame('PNG', $feed->kept($id, 0));
        self::assertNull($feed->kept($id, 1));
        $feed->remove('telegram', '-100', '5');
        self::assertNull($feed->kept($id, 0));
    }

    public function testOldEntriesArePrunedAndZeroDaysKeepsAll(): void {
        $feed = new InMemoryPlaceFeedRepository(static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-04T12:00:00Z'));
        $feed->put(self::entry('1', 'старое', '2026-11-01T10:00:00Z'));
        $feed->put(self::entry('2', 'новое', '2026-12-04T10:00:00Z'));

        $feed->prune(0);
        self::assertCount(2, $feed->page('telegram', '-100', '7', null, null, null, 10));
        $feed->prune(7);
        self::assertSame(['новое'], array_map(static fn(PlaceFeedEntry $e): string => $e->text, $feed->page('telegram', '-100', '7', null, null, null, 10)));
    }
}
