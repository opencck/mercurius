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
}
