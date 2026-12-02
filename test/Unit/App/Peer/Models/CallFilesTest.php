<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer\Models;

use Amp\DeferredCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Peer\A2a;
use Mercurius\Peer\Models\ModelCallError;
use OpenCCK\App\Peer\Models\CallFiles;

use function Mercurius\I18n\t;

/**
 * The files of a model call at the giving side: they come in parts over a connection or as one stream over HTTP, go to
 * the disk as they come, and are held to the limit the owner set and to the free space of the disk.
 *
 * spec: brief/network.md#виды-моделей-и-файлы-соседа
 */
final class CallFilesTest extends AsyncTestCase {
    private string $root;
    private int $now = 1_000_000;
    private ?int $max = CallFiles::DEFAULT_MAX;
    private float $free = 1e12;

    protected function setUp(): void {
        parent::setUp();
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'call-files-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void {
        self::remove($this->root);
        parent::tearDown();
    }

    private static function remove(string $path): void {
        if (is_dir($path)) {
            $items = scandir($path);
            foreach ($items === false ? [] : $items as $item) {
                if ($item !== '.' && $item !== '..') {
                    self::remove($path . DIRECTORY_SEPARATOR . $item);
                }
            }
            rmdir($path);
        } elseif (is_file($path)) {
            unlink($path);
        }
    }

    private function files(): CallFiles {
        return new CallFiles($this->root, fn(): ?int => $this->max, fn(): float => $this->free, fn(): int => $this->now);
    }

    /** @return array<string, mixed> */
    private static function part(?string $file, int $n, bool $last, string $raw, int $size, string $name = 'a.txt'): array {
        return ['file' => $file, 'n' => $n, 'last' => $last, 'raw' => base64_encode($raw)] + ($n === 0 ? ['name' => $name, 'mime' => 'text/plain', 'size' => $size] : []);
    }

    /** @param array<array-key, mixed> $answer */
    private static function id(array $answer): string {
        $id = $answer['file'] ?? null;
        self::assertIsString($id);
        return $id;
    }

    public function testPartsBecomeOneFile(): void {
        $files = $this->files();
        $id = self::id($files->part(1, self::part(null, 0, false, 'abc', 6)));
        self::assertSame($id, self::id($files->part(1, self::part($id, 1, true, 'def', 6))));

        $file = $files->file(1, $id);
        self::assertNotNull($file);
        self::assertSame('abcdef', file_get_contents($file['path']));
        self::assertSame('a.txt', $file['name']);
        self::assertSame(['raw' => base64_encode('abcdef'), 'last' => true], $files->getPart(1, ['file' => $id, 'offset' => 0]));
        self::assertSame(['raw' => base64_encode('def'), 'last' => true], $files->getPart(1, ['file' => $id, 'offset' => 3]));
    }

    public function testFewOpenFilesPerParticipant(): void {
        // spec: brief/network.md#виды-моделей-и-файлы-соседа — a participant does not hold the disk with endless unfinished files
        $files = $this->files();
        for ($i = 0; $i < CallFiles::OPEN_MAX; $i++) {
            $files->part(1, self::part(null, 0, false, 'a', 10));
        }
        try {
            $files->part(1, self::part(null, 0, false, 'a', 10));
            self::fail('one more unfinished file is refused');
        } catch (ModelCallError $e) {
            self::assertSame('busy', $e->reason);
        }
        self::assertStringStartsWith('m-', self::id($files->part(2, self::part(null, 0, false, 'a', 10))), 'another participant is not held by it');
    }

    public function testFreeSpaceCountsTheUnfinished(): void {
        $this->free = (float) (1000 + CallFiles::SPARE);
        $files = $this->files();
        $files->part(1, self::part(null, 0, false, 'a', 600));
        try {
            $files->part(2, self::part(null, 0, false, 'a', 600));
            self::fail('two files that together do not fit');
        } catch (ModelCallError $e) {
            self::assertSame('too_large', $e->reason);
        }
    }

    public function testIdleUnfinishedFileIsSwept(): void {
        $files = $this->files();
        $id = self::id($files->part(1, self::part(null, 0, false, 'abc', 6)));
        $this->now += CallFiles::OPEN_IDLE + 1;

        self::assertSame(1, $files->sweep());
        try {
            $files->part(1, self::part($id, 1, true, 'def', 6));
            self::fail('a file dropped for silence takes no more parts');
        } catch (ModelCallError) {
            // dropped
        }
        self::assertSame([], self::listed($this->root . '/1'));
    }

    /** the bytes of the files of a folder, by the disk */
    private static function written(string $dir): int {
        clearstatcache();
        $sum = 0;
        foreach (self::listed($dir) as $name) {
            $sum += (int) filesize($dir . '/' . $name);
        }
        return $sum;
    }

    /** @return list<string> */
    private static function listed(string $dir): array {
        $items = is_dir($dir) ? scandir($dir) : false;
        return $items === false ? [] : array_values(array_diff($items, ['.', '..']));
    }

    public function testHttpBodyStillComingIsNotSwept(): void {
        // a slow body over HTTP is held by the timeouts of the server, not by the sweep: a file swept under it would be
        // answered as taken
        $files = $this->files();
        $body = new \Amp\ByteStream\Pipe(1024);
        $sink = $body->getSink();
        $receiving = \Amp\async(fn(): array => $files->receive(1, $body->getSource(), 'a.txt', 'text/plain', 6));
        $sink->write('abc');
        for ($i = 0; $i < 200 && self::written($this->root . '/1') < 3; $i++) {
            \Amp\delay(0.02);
        }
        self::assertSame(3, self::written($this->root . '/1'), 'the first bytes are on the disk');
        $this->now += CallFiles::OPEN_IDLE + 1;
        self::assertSame(0, $files->sweep());
        $sink->write('def');
        $sink->close();
        /** @var array{0: string, 1: string} $answer */
        $answer = $receiving->await();
        $id = $answer[0];
        self::assertSame('abcdef', file_get_contents($files->file(1, $id)['path'] ?? ''));
    }

    public function testWrongOrderIsRefused(): void {
        $files = $this->files();
        $id = self::id($files->part(1, self::part(null, 0, false, 'abc', 9)));
        try {
            $files->part(1, self::part($id, 2, true, 'ghi', 9));
            self::fail('a part out of its order is refused');
        } catch (ModelCallError $e) {
            self::assertSame('bad_request', $e->kind);
        }
        self::assertNull($files->file(1, $id), 'what was taken is dropped');
    }

    public function testForeignFileIsNotReadable(): void {
        $files = $this->files();
        $id = self::id($files->part(1, self::part(null, 0, true, 'abc', 3)));
        self::assertNull($files->file(2, $id));
        $this->expectException(ModelCallError::class);
        $files->getPart(2, ['file' => $id, 'offset' => 0]);
    }

    public function testLimitOfTheReceivingSide(): void {
        $this->max = 1_000_000;
        $files = $this->files();
        try {
            $files->part(1, self::part(null, 0, false, 'x', 1_500_000));
            self::fail('a file said to be over the limit is refused at once');
        } catch (ModelCallError $e) {
            self::assertSame('too_large', $e->reason);
        }

        // a sender that said less than it sends is stopped at the part past the limit
        $part = str_repeat('a', A2a::FILE_PART);
        $id = self::id($files->part(1, self::part(null, 0, false, $part, 900_000)));
        $n = 1;
        try {
            for ($n = 1; $n < 10; ++$n) {
                $files->part(1, self::part($id, $n, false, $part, 900_000));
            }
            self::fail('more than the limit is refused');
        } catch (ModelCallError $e) {
            self::assertSame('too_large', $e->reason);
            self::assertSame(5, $n, 'the part that went past is the one refused');
        }
        self::assertNull($files->file(1, $id));
        self::assertSame([], self::glob($this->root . '/1/*'), 'nothing stays on the disk');
    }

    public function testZeroMeansNoLimit(): void {
        self::assertNull(CallFiles::modelFilesMax('0'));
        self::assertSame(1000, CallFiles::modelFilesMax('1000'));
        $this->max = null;
        $files = $this->files();
        self::id($files->part(1, self::part(null, 0, true, 'abc', 3)));
    }

    public function testDefaultIsTwoGigabytes(): void {
        self::assertSame(2_147_483_648, CallFiles::modelFilesMax(null));
        self::assertSame(2_147_483_648, CallFiles::modelFilesMax(''));
        self::assertSame(2_147_483_648, CallFiles::modelFilesMax('lots'));
        self::assertSame(2_147_483_648, CallFiles::DEFAULT_MAX);
    }

    public function testBrokenTransferIsDiscarded(): void {
        $files = $this->files();
        $gone = new DeferredCancellation();
        $id = self::id($files->part(1, self::part(null, 0, false, 'abc', 6), $gone->getCancellation()));
        $gone->cancel();
        \Amp\delay(0.01);
        self::assertNull($files->file(1, $id));
        $this->expectException(ModelCallError::class);
        $files->part(1, self::part($id, 1, true, 'def', 6));
    }

    public function testFinishedFileOutlivesTheConnection(): void {
        $files = $this->files();
        $gone = new DeferredCancellation();
        $id = self::id($files->part(1, self::part(null, 0, true, 'abc', 3), $gone->getCancellation()));
        $gone->cancel();
        \Amp\delay(0.01);
        self::assertNotNull($files->file(1, $id), 'the call that uses it may come later');
    }

    public function testNoDiskSpace(): void {
        $this->free = 10_000_000.0;
        try {
            $this->files()->part(1, self::part(null, 0, false, 'x', 50_000_000));
            self::fail('a file the disk cannot hold is refused');
        } catch (ModelCallError $e) {
            self::assertSame('too_large', $e->reason);
            self::assertSame(t('peer.models.no_space'), $e->getMessage());
        }
    }

    public function testUnclaimedResultLivesAnHour(): void {
        $files = $this->files();
        $id = $files->keep(1, 'pic.png', 'image/png', 'PNG');
        self::assertStringStartsWith(A2a::SCHEME, CallFiles::ref($id));
        $this->now += CallFiles::KEEP - 1;
        self::assertSame(0, $files->sweep());
        self::assertNotNull($files->file(1, $id));
        $this->now += 2;
        self::assertSame(1, $files->sweep());
        self::assertNull($files->file(1, $id));
    }

    public function testFileNameFromNeighbourIsNotAPath(): void {
        $files = $this->files();
        $id = self::id($files->part(1, self::part(null, 0, true, 'x', 1, '../../etc/passwd')));
        $file = $files->file(1, $id);
        self::assertNotNull($file);
        self::assertSame('passwd', $file['name']);
        $folder = realpath($this->root . '/1');
        $real = realpath($file['path']);
        self::assertIsString($folder);
        self::assertIsString($real);
        self::assertStringStartsWith($folder, $real);
        self::assertFileDoesNotExist($this->root . '/etc/passwd');
    }

    public function testHttpBodyGoesToTheDiskAsItComes(): void {
        $files = $this->files();
        [$id, $hash] = $files->receive(1, new \Amp\ByteStream\ReadableIterableStream(['ab', 'cd', 'ef']), 'b.bin', 'application/octet-stream', 6);
        self::assertSame(hash('sha256', 'abcdef'), $hash);
        self::assertSame('abcdef', file_get_contents($files->file(1, $id)['path'] ?? ''));

        $this->max = 4;
        try {
            $files->receive(1, new \Amp\ByteStream\ReadableIterableStream(['ab', 'cd', 'ef']), 'b.bin', 'application/octet-stream', 3);
            self::fail('a body past the limit is cut off');
        } catch (ModelCallError $e) {
            self::assertSame('too_large', $e->reason);
        }
        self::assertCount(1, self::glob($this->root . '/1/m-*.meta'));
    }

    /** @return list<string> */
    private static function glob(string $pattern): array {
        $found = glob($pattern);
        return $found === false ? [] : $found;
    }
}
