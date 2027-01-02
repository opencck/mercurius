<?php

declare(strict_types=1);

namespace OpenCCK\Test\Sandbox;

use OpenCCK\Sandbox\SandboxError;

/**
 * @group sandbox
 */
final class FilesTest extends SandboxTestCase {
    public function testWriteThenReadWithLineRange(): void {
        $this->files->write(7, self::limits(), 'dir/a.txt', "one\ntwo\nthree\n");
        $read = $this->files->read(7, self::limits(), 'dir/a.txt', 2, 1);

        self::assertSame("two\n", $read['text']);
        self::assertSame(3, $read['totalLines']);
        self::assertSame('20007', trim($this->sh(7, 'stat -c %u dir/a.txt')->stdout));
    }

    public function testTheEndOfAFileIsReadAndTheLastLineWithoutABreakCounts(): void {
        $this->files->write(7, self::limits(), 'log', "one\ntwo\nthree");

        self::assertSame(['text' => "two\nthree", 'totalLines' => 3, 'startLine' => 2], $this->files->read(7, self::limits(), 'log', -2, 2000));
        self::assertSame(1, $this->files->read(7, self::limits(), 'log', -50, 1)['startLine']);
        $this->files->write(7, self::limits(), 'empty', '');
        self::assertSame(['text' => '', 'totalLines' => 0, 'startLine' => 1], $this->files->read(7, self::limits(), 'empty', 1, 10));
    }

    /** spec: brief/agent-loop.md#файлы-результатов */
    public function testTheCleanerTakesOldResultsOnlyAndFollowsNoLink(): void {
        $this->sh(7, 'mkdir -p .mercurius/results/5 projects/3/.mercurius/results keep && touch -d "20 days ago" .mercurius/results/old.txt .mercurius/results/5/c1.txt projects/3/.mercurius/results/old.txt keep/old.txt .mercurius/old.txt'
            . ' && touch .mercurius/results/new.txt && touch -d "20 days ago" .mercurius/results/.gitignore && mkdir -p projects/4/.mercurius && ln -s "$HOME/keep" projects/4/.mercurius/results');

        $this->sh(7, \OpenCCK\App\Agent\Tool\ResultCleaner::command());

        self::assertSame(['.mercurius/old.txt', '.mercurius/results/.gitignore', '.mercurius/results/new.txt', 'keep/old.txt'],
            explode("\n", trim($this->sh(7, 'find .mercurius projects keep -type f | sort')->stdout)));
    }

    /**
     * spec: brief/channels.md#личные-сообщения-участникам — a file larger than any read window goes in and out whole as a
     *       stream, as the member, and a fetch over its limit is refused before reading (such as a video of 7.8 MB)
     */
    public function testALargeFileGoesInAndOutAsAStream(): void {
        $bytes = random_bytes(30 * 1024 * 1024);
        $in = new \Amp\ByteStream\ReadableBuffer($bytes);
        $this->files->writeFrom(7, self::limits(100 * 1024 * 1024), 'video/big.bin', $in, strlen($bytes));
        self::assertSame('20007', trim($this->sh(7, 'stat -c %u video/big.bin')->stdout));

        [$process, $size] = $this->files->openRead(7, self::limits(100 * 1024 * 1024), 'video/big.bin', 40 * 1024 * 1024);
        $out = \Amp\ByteStream\buffer($process->getStdout());
        $process->join();
        self::assertSame(strlen($bytes), $size);
        self::assertSame(hash('sha256', $bytes), hash('sha256', $out), 'whole, not cut in the middle');

        $this->expectException(SandboxError::class);
        $this->files->openRead(7, self::limits(100 * 1024 * 1024), 'video/big.bin', 1024);
    }

    public function testSymlinkEscapeIsRefusedByKernel(): void {
        $this->files->write(8, self::limits(), 'f', 'secret');
        $this->sh(7, 'ln -s ' . $this->workspace->home(8) . '/f link');

        $this->expectException(SandboxError::class);
        $this->files->read(7, self::limits(), 'link', 1, 10);
    }

    public function testWriteBeyondQuotaIsRefused(): void {
        try {
            $this->files->write(7, self::limits(disk: 1024), 'big', str_repeat('x', 2048));
            self::fail('No quota error');
        } catch (SandboxError $e) {
            self::assertSame(413, $e->status);
        }
    }

    public function testReplaceNeedsExactlyOneMatch(): void {
        $this->files->write(7, self::limits(), 'r.txt', 'a b a');
        try {
            $this->files->replace(7, self::limits(), 'r.txt', 'a', 'c');
            self::fail('No error');
        } catch (SandboxError $e) {
            self::assertSame(409, $e->status);
        }
        $this->files->replace(7, self::limits(), 'r.txt', 'b', 'B');
        self::assertSame('a B a', $this->files->read(7, self::limits(), 'r.txt', 1, 10)['text']);
    }

    /** spec: brief/agent-loop.md#точечная-правка-файла-песочницы */
    public function testAFileIsEditedAllAtOnceAndKeepsItsMode(): void {
        $this->sh(7, "printf 'one\\r\\ntwo\\r\\ntwo\\r\\n' > e.sh; chmod 750 e.sh");
        $edit = static fn(string $old, string $new, bool $all = false): \OpenCCK\TextEdit\Edit => new \OpenCCK\TextEdit\Edit($old, $new, $all);

        $done = $this->files->edit(7, self::limits(), 'e.sh', [$edit('one', '1'), $edit('two', '2', true)]);
        self::assertSame([true, [1, 2]], [$done['changed'], array_column($done['spots'], 'count')]);
        self::assertSame("1\r\n2\r\n2\r\n", $this->files->fetch(7, self::limits(), 'e.sh', 100));
        self::assertSame('750', trim($this->sh(7, 'stat -c %a e.sh')->stdout));
        try {
            $this->files->edit(7, self::limits(), 'e.sh', [$edit('1', 'x'), $edit('none', 'y')]);
            self::fail('No error');
        } catch (SandboxError $e) {
            self::assertSame(409, $e->status);
        }
        self::assertStringStartsWith('1', $this->files->fetch(7, self::limits(), 'e.sh', 100), 'none of a failed call is made');
    }

    public function testListIsCapped(): void {
        $this->sh(7, 'mkdir many && cd many && for i in $(seq 600); do : > f$i; done');
        $entries = $this->files->list(7, self::limits(), 'many', 1);

        self::assertCount(500, $entries);
        self::assertSame('file', $entries[0]['type']);
        // spec: brief/client-app.md#страница-проекта — each entry tells when it changed
        self::assertGreaterThan(time() - 3600, $entries[0]['modified'] ?? 0);
    }

    /** Review I2: writing into a FIFO nobody reads must fail by timeout, not hang. */
    public function testWriteIntoFifoDoesNotHang(): void {
        $this->sh(7, 'mkfifo pipe');
        $started = microtime(true);
        try {
            $this->files->write(7, self::limits(), 'pipe', str_repeat('x', 200_000));
        } catch (SandboxError) {
        }
        self::assertLessThan(70, microtime(true) - $started);
    }

    /** Review I3: replace must refuse a file it cannot hold whole instead of truncating it. */
    public function testReplaceRefusesLargeFile(): void {
        $this->sh(7, 'head -c 5000000 /dev/zero | tr "\0" a > large; echo X >> large');
        try {
            $this->files->replace(7, self::limits(), 'large', 'X', 'Y');
            self::fail('No error');
        } catch (SandboxError $e) {
            self::assertSame(413, $e->status);
        }
        self::assertSame('5000002', trim($this->sh(7, 'stat -c %s large')->stdout));
    }

    /** spec: brief/agent-loop.md#раскладка-каталогов — a new file is the member's and, by ACL, the owners' area's only */
    public function testNewFilesAreTheMembersAndTheAgentOwnersOnly(): void {
        $this->files->write(7, self::limits(), 'private.txt', 'x');

        $acl = $this->sh(7, 'getfacl -ncp private.txt')->stdout;
        self::assertStringContainsString('other::---', $acl, 'nobody else');
        self::assertStringContainsString('user:19999:rw', $acl, 'the owners\' area');
        preg_match_all('~^user:(\d+):~m', $acl, $named);
        self::assertSame(['19999', (string) $this->workspace->uid(7)], $named[1], 'the area and the member, nobody else');
    }

    public function testPathOutsideHomeIsRefused(): void {
        $this->expectException(SandboxError::class);
        $this->files->read(7, self::limits(), '/etc/passwd', 1, 10);
    }

    public function testAFileComesWholeAsBytesUpToTheLimit(): void {
        $this->sh(11, "printf '\\000\\377\\001PK' > bin.dat");

        self::assertSame("\x00\xff\x01PK", $this->files->fetch(11, self::limits(), 'bin.dat', 100));
        try {
            $this->files->fetch(11, self::limits(), 'bin.dat', 3);
            self::fail('a file over the limit came');
        } catch (SandboxError $e) {
            self::assertSame(413, $e->status);
        }
        $this->expectException(SandboxError::class);
        $this->files->fetch(11, self::limits(), '/etc/passwd', 100);
    }
}
