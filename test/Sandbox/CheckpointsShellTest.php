<?php

declare(strict_types=1);

namespace OpenCCK\Test\Sandbox;

use Amp\Cancellation;
use Amp\NullCancellation;
use OpenCCK\App\Agent\Sandbox\Checkpoints;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Sandbox\FolderGit;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\Domain\Agent\SandboxLimits;

/**
 * The commands of the snapshots run in a real sandbox as the member: a snapshot, a change, a restore of one file
 * and of the snapshot taken before the restore.
 *
 * @group sandbox
 */
final class CheckpointsShellTest extends SandboxTestCase {
    public function testASnapshotIsTakenComparedAndRestored(): void {
        $checkpoints = new Checkpoints($this->shell());
        $limits = self::limits();
        $cancel = new NullCancellation();
        self::assertSame(0, $this->sh(7, 'git init -q . && mkdir -p src inbox lib/.x && echo one > src/a.txt && echo big > inbox/photo.jpg && echo k > .env && head -c 11000000 /dev/zero > "big [1]" && git -C lib init -q && echo l > lib/l.txt')->exitCode);

        self::assertSame("1 .\n1 lib\n", $checkpoints->take(7, $limits, 'first', $cancel)->stdout);
        self::assertSame("1 .\n1 lib\n", $checkpoints->take(7, $limits, 'again', $cancel)->stdout, 'nothing changed — no new one');
        self::assertSame("src/a.txt\n", $this->sh(7, 'git ls-tree -r --name-only refs/mercurius/snapshots/1')->stdout);
        self::assertSame('', $this->sh(7, 'git branch -a; git stash list; git ls-files')->stdout, 'branches and the index are as they were');

        self::assertSame(0, $this->sh(7, 'echo two > src/a.txt && echo n > new.txt && git add new.txt')->exitCode);
        self::assertStringContainsString('src/a.txt', $checkpoints->diff(7, $limits, '', 1, $cancel)->stdout);
        self::assertSame(0, $checkpoints->restore(7, $limits, '', 1, 'src/a.txt', $cancel)->exitCode);
        self::assertSame("one\nnew.txt\n", $this->sh(7, 'cat src/a.txt; git ls-files')->stdout);
        self::assertStringContainsString('2 ', $checkpoints->list(7, $limits, $cancel)->stdout, 'the restore kept what was there first');
        self::assertSame(0, $checkpoints->restore(7, $limits, '', 2, null, $cancel)->exitCode);
        self::assertSame("two\n", $this->sh(7, 'cat src/a.txt')->stdout, 'and the restore is undone');
        self::assertSame(3, $checkpoints->restore(7, $limits, 'none', 1, null, $cancel)->exitCode);
    }

    public function testNoMoreThanTheCapIsKept(): void {
        $checkpoints = new Checkpoints($this->shell());
        $this->sh(7, 'git init -q . && git commit-tree $(git hash-object -t tree -w /dev/null) -m x >/dev/null 2>&1; echo a > a; '
            . 't=$(git hash-object -t tree -w /dev/null); for i in $(seq 1 25); do git update-ref refs/mercurius/snapshots/$i $(git -c user.name=a -c user.email=a@a commit-tree $t -m $i); done');

        self::assertSame("26 .\n", $checkpoints->take(7, self::limits(), 'x', new NullCancellation())->stdout);
        self::assertSame((string) Checkpoints::KEEP, trim($this->sh(7, 'git for-each-ref refs/mercurius | wc -l')->stdout));
    }

    public function testASnapshotStartsNoProgramOfTheRepository(): void {
        $checkpoints = new Checkpoints($this->shell());
        $this->sh(7, "git init -q . && git config filter.x.clean 'touch PWNED; cat' && git config filter.x.required true && git config core.fsmonitor 'touch PWNED' && printf '* filter=x\n' > .gitattributes"
            . " && mkdir -p .git/hooks && printf '#!/bin/sh\ntouch PWNED\n' > .git/hooks/reference-transaction && chmod +x .git/hooks/reference-transaction && echo a > a.txt");

        self::assertSame("1 .\n", $checkpoints->take(7, self::limits(), 'x', new NullCancellation())->stdout);
        $checkpoints->restore(7, self::limits(), '', 1, null, new NullCancellation());
        self::assertSame("no\n", $this->sh(7, '[ -e PWNED ] && echo yes || echo no')->stdout);
    }

    /** spec: brief/scheduler.md#репозиторий-папки-проекта */
    public function testTheRepositoryOfAProjectIsMadeAndTakenAway(): void {
        $sandbox = $this->shell();
        $checkpoints = new Checkpoints($sandbox);
        $folders = new FolderGit($sandbox);
        $limits = self::limits();
        $no = new NullCancellation();
        $project = \OpenCCK\Sandbox\Workspace::projectHolder(12, 7);
        $this->files->write($project, $limits, 'a.txt', 'one');

        self::assertSame("1 .\n", $checkpoints->take($project, $limits, 'x', $no)->stdout);
        self::assertSame(FolderGit::NOT_HERE, $folders->create($project, $limits, $no));
        self::assertSame(FolderGit::DONE, $folders->drop($project, $limits, false, $no)['state'], 'snapshots alone ask nothing');
        self::assertSame('', $checkpoints->take($project, $limits, 'x', $no)->stdout, 'marked: no new one');
        self::assertSame("a.txt\n", $this->sh($project, 'ls')->stdout);

        self::assertSame(FolderGit::DONE, $folders->create($project, $limits, $no));
        $this->sh($project, 'git add a.txt && git -c user.name=a -c user.email=a@a commit -qm mine && git remote add origin https://example.com/x.git');
        self::assertSame(['state' => FolderGit::ASKS, 'commits' => 1, 'remotes' => 1], $folders->drop($project, $limits, false, $no));
        self::assertSame(FolderGit::DONE, $folders->drop($project, $limits, true, $no)['state']);

        $this->sh($project, 'git init -q .');
        self::assertSame(FolderGit::NOT_HERE, $folders->drop($project, $limits, true, $no)['state'], 'one made by a person stays');
        self::assertSame(FolderGit::NOT_HERE, $folders->drop(7, $limits, true, $no)['state'], 'only in the folder of a project');
    }

    /** The sandbox interface over the executor's command runner, for exec only. */
    private function shell(): Sandbox {
        $sh = fn(int $id, string $command, int $timeout): \OpenCCK\Sandbox\CommandResult => $this->sh($id, $command, max(1, $timeout));
        return new class ($sh) implements Sandbox {
            /** @param \Closure(int, string, int): \OpenCCK\Sandbox\CommandResult $sh */
            public function __construct(private readonly \Closure $sh) {}

            public function exec(int $memberId, SandboxLimits $limits, string $callId, string $command, string $cwd, int $timeoutSeconds, Cancellation $cancellation): CommandOutcome {
                $result = ($this->sh)($memberId, $command, $timeoutSeconds);
                return new CommandOutcome($result->exitCode, $result->stdout, $result->stderr, $result->timedOut, $result->overQuota, $result->durationMs);
            }

            public function read(int $memberId, SandboxLimits $limits, string $path, int $startLine, int $maxLines, Cancellation $cancellation): array {
                throw new \LogicException('not used');
            }

            public function write(int $memberId, SandboxLimits $limits, string $path, string $content, Cancellation $cancellation): void {
                throw new \LogicException('not used');
            }

            public function put(int $memberId, SandboxLimits $limits, string $path, string $bytes, Cancellation $cancellation): void {
                throw new \LogicException('not used');
            }

            public function edit(int $memberId, SandboxLimits $limits, string $path, array $edits, Cancellation $cancellation): array {
                throw new \LogicException('not used');
            }

            public function replace(int $memberId, SandboxLimits $limits, string $path, string $old, string $new, Cancellation $cancellation): void {
                throw new \LogicException('not used');
            }

            public function list(int $memberId, SandboxLimits $limits, string $path, int $depth, Cancellation $cancellation): array {
                throw new \LogicException('not used');
            }

            public function fetch(int $memberId, SandboxLimits $limits, string $path, int $maxBytes, Cancellation $cancellation): string {
                throw new \LogicException('not used');
            }
        };
    }
}
