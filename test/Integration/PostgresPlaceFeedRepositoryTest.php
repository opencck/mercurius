<?php

declare(strict_types=1);

namespace OpenCCK\Test\Integration;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\Infrastructure\Repository\PostgresPlaceFeedRepository;
use OpenCCK\Test\Support\TestDatabase;

/**
 * @group integration
 */
final class PostgresPlaceFeedRepositoryTest extends AsyncTestCase {
    public function testTheFeedOfAPlaceIsPagedEditedAndKeepsTheFilesOfTheBot(): void {
        $db = TestDatabase::connect();
        $feed = new PostgresPlaceFeedRepository($db);
        $chat = '-feed' . bin2hex(random_bytes(4));
        $file = ['kind' => 'photo', 'name' => 'photo-1.jpg', 'mime' => 'image/jpeg', 'size' => 3, 'fileId' => 'AgAC', 'duration' => null, 'width' => 10, 'height' => 20, 'kept' => false];
        foreach (['1' => '2026-12-01T10:00:00Z', '2' => '2026-12-02T10:00:00Z', '3' => '2026-12-03T10:00:00Z'] as $id => $at) {
            $feed->put(new PlaceFeedEntry(0, 'telegram', $chat, '7', (string) $id, PlaceFeedEntry::PERSON, 'Аня', 'm' . $id, $id === 3 ? '2' : null, $id === 3 ? [$file] : [], new DateTimeImmutable($at)));
        }

        $page = $feed->page('telegram', $chat, '7', null, null, null, 2);
        self::assertSame(['m2', 'm3'], array_map(static fn(PlaceFeedEntry $e): string => $e->text, $page));
        self::assertSame([$file], $page[1]->files);
        self::assertSame('2', $page[1]->replyTo);
        self::assertSame(['m1'], array_map(static fn(PlaceFeedEntry $e): string => $e->text, $feed->page('telegram', $chat, '7', null, null, $page[0]->id, 5)));
        self::assertSame(['m2'], array_map(static fn(PlaceFeedEntry $e): string => $e->text, $feed->page('telegram', $chat, '7', new DateTimeImmutable('2026-12-02T00:00:00Z'), new DateTimeImmutable('2026-12-02T23:00:00Z'), null, 5)));

        $feed->put(new PlaceFeedEntry(0, 'telegram', $chat, '8', '4', PlaceFeedEntry::PERSON, 'Аня', 'другая тема', null, [], new DateTimeImmutable('2026-12-03T11:00:00Z'), '777'));
        self::assertSame(['m3', 'другая тема'], array_map(static fn(PlaceFeedEntry $e): string => $e->text, $feed->page('telegram', $chat, '*', null, null, null, 2)), 'the thread * reads every thread');
        self::assertCount(3, $feed->page('telegram', $chat, '7', null, null, null, 10), 'one thread is only its own');
        self::assertSame('777', $feed->page('telegram', $chat, '8', null, null, null, 1)[0]->userId);

        self::assertSame([$page[1]->id, 'Готово', '7'], [$feed->edit('telegram', $chat, '3', 'Готово')?->id, $feed->find($page[1]->id)?->text, $feed->find($page[1]->id)?->threadId]);
        self::assertNull($feed->edit('telegram', $chat, 'nope', 'x'));
        $plain = $feed->find($page[1]->id);
        self::assertNotNull($plain);
        self::assertFalse($plain->fixed);
        self::assertNull($plain->parts);
        $long = $feed->put(new PlaceFeedEntry(0, 'telegram', $chat, '9', '90', PlaceFeedEntry::BOT, '', 'длинное', null, [], new DateTimeImmutable('2026-12-04T11:00:00Z'), parts: ['91', '92']));
        self::assertSame(['91', '92'], $feed->find($long)?->parts);
        self::assertTrue($feed->edit('telegram', $chat, '3', 'Готово', true)?->fixed);
        self::assertTrue($feed->edit('telegram', $chat, '3', 'Готово')?->fixed, 'a card stays one');
        $feed->keep($page[1]->id, 0, "\x89PNG\x00");
        self::assertSame('Готово', $feed->find($page[1]->id)?->text);
        self::assertSame("\x89PNG\x00", $feed->kept($page[1]->id, 0));

        self::assertSame($page[1]->id, $feed->remove('telegram', $chat, '3')?->id);
        self::assertNull($feed->find($page[1]->id));
        self::assertNull($feed->kept($page[1]->id, 0));
        $db->execute('DELETE FROM place_feed WHERE chat_id = ?', [$chat]);
        $db->close();
    }

    /** spec: brief/client-app.md#отметки-чатов */
    public function testActivityGivesTheNewestEntryAndTheUnreadCountOfEachPlace(): void {
        $db = TestDatabase::connect();
        $feed = new PostgresPlaceFeedRepository($db);
        $chat = '-act' . bin2hex(random_bytes(4));
        foreach ([['1', '7', '2026-12-01T10:00:00Z'], ['2', '7', '2026-12-02T10:00:00Z'], ['3', '8', '2026-12-03T10:00:00Z']] as [$id, $thread, $at]) {
            $feed->put(new PlaceFeedEntry(0, 'telegram', $chat, $thread, $id, PlaceFeedEntry::PERSON, 'Аня', 'm' . $id, null, [], new DateTimeImmutable($at)));
        }

        $got = $feed->activity([
            'topic' => ['messenger' => 'telegram', 'chatId' => $chat, 'threadId' => '7', 'since' => new DateTimeImmutable('2026-12-01T12:00:00Z')],
            'all' => ['messenger' => 'telegram', 'chatId' => $chat, 'threadId' => '*', 'since' => null],
            'none' => ['messenger' => 'slack', 'chatId' => $chat, 'threadId' => '', 'since' => null],
        ], 2);

        self::assertSame(1, $got['topic']['unread']);
        self::assertSame('2026-12-02', $got['topic']['last']?->format('Y-m-d'));
        self::assertSame(2, $got['all']['unread']);
        self::assertSame('2026-12-03', $got['all']['last']?->format('Y-m-d'));
        self::assertSame(['last' => null, 'unread' => 0], $got['none']);
        $db->execute('DELETE FROM place_feed WHERE chat_id = ?', [$chat]);
        $db->close();
    }

    /** spec: brief/operations.md#файлы-ленты-вне-базы */
    public function testBigCopiesAreListedWithoutTheirBytes(): void {
        $db = TestDatabase::connect();
        $feed = new PostgresPlaceFeedRepository($db);
        $file = ['kind' => 'document', 'name' => 'big.bin', 'mime' => 'application/octet-stream', 'size' => 300, 'fileId' => '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => true];
        $at = new DateTimeImmutable('2026-12-20T00:00:00Z');
        $before = $feed->weight(200);
        $id = $feed->put(new PlaceFeedEntry(0, 'telegram', '-bulk' . bin2hex(random_bytes(4)), '', '1', PlaceFeedEntry::BOT, 'bot', '', null, [$file, ['name' => 'small.bin'] + $file], $at));
        $feed->keep($id, 0, str_repeat('b', 300));
        $feed->keep($id, 1, 'small');
        self::assertSame([['entry' => $id, 'no' => 0, 'size' => 300, 'at' => $at->getTimestamp(), 'name' => 'big.bin']], $feed->bulky(200, $id - 1, 99, 10));
        self::assertSame([], $feed->bulky(200, $id, 0, 10), 'after that one');
        $after = $feed->weight(200);
        self::assertSame([2, 305, 1, 300], [$after['files'] - $before['files'], $after['bytes'] - $before['bytes'], $after['over'] - $before['over'], $after['overBytes'] - $before['overBytes']]);

        self::assertTrue($feed->release($id, 0));
        self::assertFalse($feed->release($id, 0), 'its copy is gone already');
        self::assertFalse($feed->release($id, 7));
        self::assertNull($feed->kept($id, 0));
        self::assertSame('small', $feed->kept($id, 1));
        self::assertSame([false, true], array_column($feed->find($id)->files ?? [], 'kept'));
        $db->execute('DELETE FROM place_feed WHERE id = ?', [$id]);
        $db->close();
    }
}
