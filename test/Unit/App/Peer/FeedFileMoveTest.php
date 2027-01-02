<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use OpenCCK\App\Api\FileShelf;
use OpenCCK\App\Peer\FeedFileMove;
use OpenCCK\App\Peer\PeerPlaceAccess;
use OpenCCK\App\Peer\PlaceFeed;
use OpenCCK\App\Peer\PlaceFiles;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\Infrastructure\Repository\InMemoryPlaceFeedRepository;
use Psr\Log\NullLogger;

/**
 * spec: brief/operations.md#файлы-ленты-вне-базы — big copies go to the shelf and lose nothing on the way
 * spec: brief/network.md#чтение-мест-агентами — and a new big file goes there at once
 */
final class FeedFileMoveTest extends AsyncTestCase {
    private InMemoryPlaceFeedRepository $rows;
    private string $root;

    protected function setUp(): void {
        parent::setUp();
        $this->rows = new InMemoryPlaceFeedRepository();
        $this->root = sys_get_temp_dir() . '/move-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void {
        /** @var mixed $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }
        rmdir($this->root);
        parent::tearDown();
    }

    private function shelf(int $total = 100_000_000): FileShelf {
        return new FileShelf($this->root, $total, new NullLogger(), static fn(): ?float => null);
    }

    private function kept(string $bytes, string $message): int {
        $file = ['kind' => 'document', 'name' => $message . '.bin', 'mime' => 'application/octet-stream', 'size' => strlen($bytes), 'fileId' => '', 'duration' => null, 'width' => null, 'height' => null, 'kept' => true];
        $id = $this->rows->put(new PlaceFeedEntry(0, 'telegram', '-100', '', $message, PlaceFeedEntry::BOT, 'bot', '', null, [$file], new DateTimeImmutable('2026-12-20T00:00:00Z'), ''));
        $this->rows->keep($id, 0, $bytes);
        return $id;
    }

    public function testCopyLeavesTheBaseAsItWasAndMayBeRepeated(): void {
        $big = $this->kept(str_repeat('b', 300), 'big');
        $small = $this->kept('small', 'small');
        $shelf = $this->shelf();
        $shelf->put('chat', '1', 'own', 'of a chat');
        $move = new FeedFileMove($this->rows, $shelf, 100);

        self::assertSame(['copied' => 1, 'bytes' => 300, 'there' => 0, 'wrong' => 0, 'full' => false], $move->copy());
        self::assertSame(['copied' => 0, 'bytes' => 0, 'there' => 1, 'wrong' => 0, 'full' => false], $move->copy());
        self::assertSame(str_repeat('b', 300), $this->rows->kept($big, 0));
        self::assertTrue($this->rows->entries[$big]->files[0]['kept']);
        self::assertFalse($shelf->has(FileShelf::FEED, $small . ':0'));
        $there = $shelf->find(FileShelf::FEED, $big . ':0');
        self::assertSame(['big.bin', 300], [$there['name'] ?? null, $there['size'] ?? null]);
        self::assertSame(strtotime('2026-12-20T00:00:00Z'), filemtime($there['path'] ?? ''), 'its age is that of the message');
        $check = $move->check();
        self::assertSame([2, 1, 300, 1, 300], [$check['files'], $check['over'], $check['overBytes'], $check['whole'], $check['wholeBytes']]);
    }

    public function testCopyStopsWhenTheShelfIsFullAndPushesNothingOff(): void {
        $this->kept(str_repeat('a', 300), 'a');
        $this->kept(str_repeat('b', 300), 'b');
        $shelf = $this->shelf(700);
        $shelf->put('chat', '1', 'own', str_repeat('o', 300));
        $did = (new FeedFileMove($this->rows, $shelf, 100))->copy();
        self::assertSame([1, true], [$did['copied'], $did['full']]);
        self::assertTrue($shelf->has('chat', '1'));
    }

    public function testAFileThatDiffersIsNotCountedWhole(): void {
        $id = $this->kept(str_repeat('a', 300), 'a');
        $shelf = $this->shelf();
        $shelf->put(FileShelf::FEED, $id . ':0', 'a', str_repeat('x', 300));
        $move = new FeedFileMove($this->rows, $shelf, 100);
        self::assertSame(0, $move->check()['whole']);
        self::assertSame(1, $move->copy()['copied'], 'it is written anew');
        self::assertSame(1, $move->check()['whole']);
    }

    public function testABigFileOfTheBotGoesToTheShelfAndAPeerReadsItThere(): void {
        $shelf = $this->shelf();
        $feed = new PlaceFeed($this->rows, static fn(): bool => true, static fn(): string => 'telegram', static fn(): DateTimeImmutable => new DateTimeImmutable());
        $feed->useShelf($shelf);
        $big = str_repeat('z', PlaceFeed::BASE_MAX + 1);
        $feed->sentFile('-100', null, '1', 'big.bin', $big, 'document', null);
        $feed->sentFile('-100', null, '2', 'small.bin', 'small', 'document', null);
        $feed->asked(7, 'peer', 'ctx', 'task', 'возьми', [['name' => 'in.bin', 'bytes' => $big]]);
        $feed->answerFile(7, 'ctx', 'task', 'out.bin', $big);
        self::assertSame([false, true, false, false], array_values(array_map(static fn(PlaceFeedEntry $e): bool => $e->files[0]['kept'], $this->rows->entries)));
        foreach ([1, 3, 4] as $id) {
            self::assertNull($this->rows->kept($id, 0));
            self::assertTrue($shelf->has(FileShelf::FEED, $id . ':0'), (string) $id);
        }

        $files = new PlaceFiles($this->rows, static fn(): ?string => null, str_repeat('k', 32), null, static fn(): int => time(), shelved: static fn(int $entry, int $no): ?array => $shelf->find(FileShelf::FEED, $entry . ':' . $no));
        $place = static fn(string $chat): PeerPlaceAccess => new PeerPlaceAccess('p', 'Дом', 'telegram', $chat, '', null, PeerPlaceAccess::VIA_STREAM);
        $got = $files->file($place('-100'), 1, 0);
        self::assertIsArray($got);
        self::assertSame(strlen($big), $got['size']);
        self::assertIsString($files->file($place('-200'), 1, 0), 'a file of another place is refused before the disk is read');
        $shelf->forget(FileShelf::FEED, '1:0');
        self::assertIsString($files->file($place('-100'), 1, 0), 'it left the shelf and no messenger has it');
    }

    public function testWithoutAShelfABigFileIsOnlyNamed(): void {
        $feed = new PlaceFeed($this->rows, static fn(): bool => true, static fn(): string => 'telegram', static fn(): DateTimeImmutable => new DateTimeImmutable());
        $feed->sentFile('-100', null, '1', 'big.bin', str_repeat('z', PlaceFeed::BASE_MAX + 1), 'document', null);
        self::assertSame(['big.bin', false], [$this->rows->entries[1]->files[0]['name'], $this->rows->entries[1]->files[0]['kept']]);
        self::assertNull($this->rows->kept(1, 0));
    }
}
