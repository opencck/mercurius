<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Sandbox;

use OpenCCK\App\Agent\Sandbox\Checkpoints;
use PHPUnit\Framework\TestCase;

/**
 * At most so many snapshots of a working folder (20 in use, 5 here to keep the test short): the oldest go, the rest
 * keep their files, messages and dates.
 *
 * spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — the limit of snapshots, as hermes max_snapshots = 20
 */
final class CheckpointTrimTest extends TestCase {
    use \OpenCCK\Test\Support\TempDirs;

    private string $dir = "";

    private function sh(string $command): string {
        $process = proc_open(['sh', '-c', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->dir);
        if (!is_resource($process)) {
            self::markTestSkipped('no sh');
        }
        $out = (string) stream_get_contents($pipes[1]);
        proc_close($process);
        return trim($out);
    }

    public function testOnlyTheNewestSnapshotsStay(): void {
        $this->dir = $this->tempDir('checkpoint-trim');
        mkdir($this->dir);
        if ($this->sh('command -v git') === '') {
            self::markTestSkipped('no git');
        }
        $g = Checkpoints::GIT;
        // as the store is made in use: the store itself is never part of a snapshot
        $this->sh("git init -q --bare --template= .checkpoints && mkdir -p .checkpoints/info && printf '.checkpoints/\n' > .checkpoints/info/exclude");
        for ($i = 1; $i <= 8; $i++) {
            $date = sprintf('2026-11-%02dT10:00:00+00:00', $i);
            $this->sh("echo $i > f && $g add -A && GIT_AUTHOR_DATE=$date GIT_COMMITTER_DATE=$date $g -c user.name=m -c user.email=m@m commit -q -m 'snap $i'");
        }
        self::assertSame('8', $this->sh("$g rev-list --count HEAD"));

        $this->sh(Checkpoints::trimScript(5));

        self::assertSame('5', $this->sh("$g rev-list --count HEAD"));
        self::assertStringStartsWith('snap 4|2026-11-04T10:00:00', $this->sh("$g log --reverse --format='%s|%cI' HEAD | head -n 1"), 'the oldest kept, with its date');
        self::assertSame('snap 8', $this->sh("$g log -1 --format=%s HEAD"));
        self::assertSame('8', $this->sh("$g show HEAD:f"), 'the files of a snapshot stay');
        $this->sh(Checkpoints::trimScript(5));
        self::assertSame('5', $this->sh("$g rev-list --count HEAD"), 'at the limit nothing changes');
    }

    private function store(): string {
        $this->dir = $this->tempDir('checkpoint-size');
        mkdir($this->dir);
        if ($this->sh('command -v git') === '') {
            self::markTestSkipped('no git');
        }
        $this->sh("git init -q --bare --template= .checkpoints && mkdir -p .checkpoints/info && printf '" . Checkpoints::excludes() . "\n' > .checkpoints/info/exclude");
        return Checkpoints::GIT;
    }

    private function snap(string $message, int $maxKb = 100): void {
        $g = Checkpoints::GIT;
        $this->sh("$g add -A && { " . Checkpoints::dropScript($maxKb) . "; $g -c user.name=m -c user.email=m@m commit -q -m '$message'; }");
    }

    /**
     * spec: brief/scheduler.md#снимки-рабочего-каталога — a large file and an excluded one are not part of a snapshot
     */
    public function testALargeFileAndAnExcludedOneLeaveTheSnapshot(): void {
        $g = $this->store();
        $this->sh("mkdir -p 'sub dir' .local/lib && echo code > 'sub dir/a.txt' && echo small > grows.bin && echo x > .local/lib/m.py && echo k > .env && head -c 300000 /dev/urandom > 'sub dir/big one.bin'");
        $this->snap('first');

        self::assertSame("grows.bin
sub dir/a.txt", $this->sh("$g -c core.quotePath=false ls-tree -r --name-only HEAD"));

        // a file that was small in a snapshot and grew is not carried on
        $this->sh("head -c 300000 /dev/urandom > grows.bin && echo more >> 'sub dir/a.txt'");
        $this->snap('second');

        self::assertSame('sub dir/a.txt', $this->sh("$g -c core.quotePath=false ls-tree -r --name-only HEAD"));
        self::assertFileExists($this->dir . '/grows.bin', 'the file itself stays in the folder');
    }

    /**
     * spec: brief/scheduler.md#снимки-рабочего-каталога — a store above its cap loses the older half of its snapshots
     */
    public function testAStoreAboveItsCapLosesTheOlderHalf(): void {
        $g = $this->store();
        for ($i = 1; $i <= 5; $i++) {
            $this->sh("head -c 90000 /dev/urandom > f$i.bin");
            $this->snap("snap $i");
            $this->sh("rm f$i.bin");
        }
        $this->sh(Checkpoints::capScript(100_000));
        self::assertSame('5', $this->sh("$g rev-list --count HEAD"), 'under the cap nothing changes');
        $before = (int) $this->sh("du -sk .checkpoints | cut -f1");

        $this->sh(Checkpoints::capScript(300));

        self::assertSame('3', $this->sh("$g rev-list --count HEAD"));
        self::assertSame('snap 5', $this->sh("$g log -1 --format=%s HEAD"));
        // two snapshots of 90 KB that do not compress are gone; the blocks of the file system vary, so no exact size
        self::assertLessThan($before - 150, (int) $this->sh("du -sk .checkpoints | cut -f1"), 'the space is given back at once');

        $this->sh(Checkpoints::capScript(1));
        $this->sh(Checkpoints::capScript(1));
        $this->sh(Checkpoints::capScript(1));
        self::assertSame('1', $this->sh("$g rev-list --count HEAD"), 'the last snapshot always stays');
    }
}
