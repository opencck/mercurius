<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use OpenCCK\App\Api\FileShelf;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/** spec: brief/client-app.md#большие-файлы-чатов */
final class FileShelfTest extends TestCase {
    private string $root;

    protected function setUp(): void {
        parent::setUp();
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'shelf-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void {
        foreach (array_merge(self::paths($this->root . '/*/*'), self::paths($this->root . '/*.src')) as $file) {
            unlink($file);
        }
        array_map('rmdir', self::paths($this->root . '/*'));
        rmdir($this->root);
        parent::tearDown();
    }

    /** @return list<string> */
    private static function paths(string $pattern): array {
        $found = glob($pattern);
        return $found === false ? [] : $found;
    }

    private function shelf(int $total = 100, ?float $free = null): FileShelf {
        return new FileShelf($this->root, $total, new NullLogger(), static fn(): ?float => $free);
    }

    private function source(string $bytes): string {
        $path = $this->root . '/' . bin2hex(random_bytes(4)) . '.src';
        file_put_contents($path, $bytes);
        return $path;
    }

    public function testAFileIsCopiedAndGivenWithItsName(): void {
        $source = $this->source('VIDEO');
        self::assertTrue($this->shelf()->keep('ws:c1', 'm1', 'серия 1.mp4', $source));
        unlink($source);

        $file = $this->shelf()->find('ws:c1', 'm1');
        self::assertNotNull($file, 'another process finds it');
        self::assertSame(['серия 1.mp4', 5, 'VIDEO'], [$file['name'], $file['size'], file_get_contents($file['path'])]);
        self::assertNull($this->shelf()->find('ws:c2', 'm1'), 'a file belongs to its chat');
        self::assertNull($this->shelf()->find('ws:c1', '../../m1'));
    }

    public function testTheOldestFilesLeaveForANewOneAndWhatCannotFitIsNotTaken(): void {
        $shelf = $this->shelf(10);
        self::assertTrue($shelf->keep('a', '1', 'x', $this->source('12345')));
        self::assertTrue($shelf->keep('b', '2', 'x', $this->source('12345')));
        foreach (self::paths($this->root . '/' . sha1('a') . '/*') as $file) {
            touch($file, time() - 100);
        }

        self::assertTrue($shelf->keep('c', '3', 'x', $this->source('123')));
        self::assertSame([false, true, true], [$shelf->has('a', '1'), $shelf->has('b', '2'), $shelf->has('c', '3')]);
        self::assertFalse($shelf->keep('c', '4', 'x', $this->source('12345678901')), 'bigger than the shelf');
        self::assertTrue($shelf->has('b', '2'), 'nothing leaves for a file that is not taken');
        self::assertFalse($this->shelf(100, 1000.0)->keep('c', '5', 'x', $this->source('1')), 'the disk is nearly full');
    }

    public function testFilesGoWithTheirMessageTheirChatAndTheirAge(): void {
        $shelf = $this->shelf();
        foreach (['1', '2', '3'] as $id) {
            $shelf->keep('ws:c1', $id, 'x', $this->source('x'));
        }
        $shelf->forget('ws:c1', '1');
        self::assertSame([false, true], [$shelf->has('ws:c1', '1'), $shelf->has('ws:c1', '2')]);
        $shelf->forgetChat('ws:c1');
        self::assertSame([false, false], [$shelf->has('ws:c1', '2'), $shelf->has('ws:c1', '3')]);

        $shelf->keep(FileShelf::FEED, '7:0', 'x', $this->source('x'));
        $shelf->keep('ws:c2', '1', 'x', $this->source('x'));
        foreach (self::paths($this->root . '/*/*') as $file) {
            touch($file, time() - 3 * 86_400);
        }
        $shelf->prune(0);
        self::assertTrue($shelf->has(FileShelf::FEED, '7:0'));
        $shelf->prune(2);
        self::assertSame([false, true], [$shelf->has(FileShelf::FEED, '7:0'), $shelf->has('ws:c2', '1')], 'the age is of the feed only');
    }

    public function testRoomForAComingFileIsTakenAtOnceAndGivenBack(): void {
        $shelf = $this->shelf(10);
        $first = $shelf->begin(6);
        self::assertNotNull($first);
        self::assertNull($shelf->begin(6), 'two coming files do not both count on the same room');
        file_put_contents($first, '123456');
        $shelf->abandon($first);
        self::assertFileDoesNotExist($first);
        $second = $shelf->begin(6);
        self::assertNotNull($second);
        file_put_contents($second, '123456');
        self::assertTrue($shelf->adopt($second, FileShelf::UPLOAD, 'u1', 'film.mp4'));

        self::assertTrue($shelf->settle('u1', 'ws:c1'));
        self::assertFalse($shelf->settle('u1', 'ws:c2'), 'once');
        self::assertSame(['film.mp4', 6], [$shelf->find('ws:c1', 'u1')['name'] ?? null, $shelf->find('ws:c1', 'u1')['size'] ?? null]);
        self::assertFalse($shelf->has(FileShelf::UPLOAD, 'u1'));
        self::assertSame([], self::paths($this->root . '/' . sha1(FileShelf::UPLOAD) . '/*'), 'its name goes too');
    }

    public function testAnUploadNoMessageNamedLeaves(): void {
        $shelf = $this->shelf();
        $shelf->put(FileShelf::UPLOAD, 'u1', 'x', 'x');
        foreach (self::paths($this->root . '/' . sha1(FileShelf::UPLOAD) . '/*') as $file) {
            touch($file, time() - 13 * 3600);
        }
        $dead = $this->root . '/parts/dead';
        file_put_contents($dead, 'x');
        $part = $shelf->begin(1);
        self::assertNotNull($part);
        $shelf->abandon($part);
        self::assertFalse($shelf->has(FileShelf::UPLOAD, 'u1'));
        self::assertFileDoesNotExist($dead, 'what a process that died was writing');
    }

    public function testTheBoundComesFromTheEnvironment(): void {
        self::assertSame([4096 * 1_048_576, 4096 * 1_048_576, 10 * 1_048_576, 0],
            array_map(FileShelf::totalOf(...), [null, 'много', '10', '0']));
    }

    /** spec: brief/operations.md#файлы-ленты-вне-базы — what is carried over pushes nothing off a full shelf */
    public function testWithoutEvictionAFullShelfRefusesAndKeepsWhatItHas(): void {
        $shelf = $this->shelf(100);
        self::assertTrue($shelf->put('c', '1', 'a', str_repeat('a', 60)));
        self::assertFalse($shelf->put('c', '2', 'b', str_repeat('b', 50), evict: false));
        self::assertTrue($shelf->has('c', '1'));
        self::assertTrue($shelf->put('c', '3', 'c', str_repeat('c', 40), evict: false), 'what fits is taken');
        self::assertSame(100, $shelf->used());
    }

    public function testAStampedFileLeavesInItsOwnTurnAndTheLogSaysHowMany(): void {
        $log = new \OpenCCK\Test\Support\RecordingLogger();
        $shelf = new FileShelf($this->root, 100, $log, static fn(): ?float => null);
        $shelf->put('c', 'new', 'n', str_repeat('n', 50));
        $shelf->put('c', 'old', 'o', str_repeat('o', 50));
        $shelf->stamp('c', 'old', time() - 10 * 86_400);
        $shelf->put('c', 'next', 'x', str_repeat('x', 30));
        self::assertSame([true, false, true], [$shelf->has('c', 'new'), $shelf->has('c', 'old'), $shelf->has('c', 'next')]);
        self::assertSame([['files' => 1, 'bytes' => 50, 'oldest_days' => 10]], array_column($log->records, 'context'));
    }
}
