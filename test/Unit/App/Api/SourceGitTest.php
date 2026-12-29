<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Sandbox\FolderGit;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\FileExplorer;
use OpenCCK\App\Api\SourceGit;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Sandbox\Workspace;
use OpenCCK\Test\Support\FakeSandbox;
use Psr\Log\NullLogger;

/**
 * 1 owns project 5, 2 only reads it, 3 does not see it.
 *
 * spec: brief/client-app.md#чтение-git-в-песочнице
 */
final class SourceGitTest extends AsyncTestCase {
    private const SOURCE = 'sandbox:project:5';
    private FakeSandbox $sandbox;
    private SourceGit $git;

    protected function setUp(): void {
        parent::setUp();
        $this->sandbox = new FakeSandbox();
        $limits = new SandboxLimits(100, 10, 5, 1000, 1);
        $this->git = new SourceGit(
            new FileExplorer(
                $this->sandbox,
                static fn(Member $m, string $context): bool => ($context === 'project:5' && $m->id < 3) || $context === 'member:' . $m->id,
                static fn(Member $m, string $context): bool => $m->id === 1 || $context === 'member:' . $m->id,
                static fn(string $context): array => [$context === 'project:5' ? Workspace::projectHolder(5, 1) : 2, $limits],
                new NullLogger(),
            ),
            new FolderGit($this->sandbox),
            static fn(Member $m, string $context): bool => $m->id === 1,
            new NullLogger(),
        );
    }

    /** @param positive-int $id */
    private static function member(int $id): Member {
        return new Member($id, MemberType::Human, Role::user(), null);
    }

    private function sees(string $out, int $exit = 0): void {
        $this->sandbox->seen[] = ['exitCode' => $exit, 'out' => $out, 'cut' => false, 'timedOut' => false];
    }

    private function refusal(callable $call): string {
        try {
            $call();
        } catch (AppChatError $e) {
            return $e->reason;
        }
        self::fail('No refusal');
    }

    public function testRepositoriesSayWhoMayMakeOne(): void {
        $this->sees("none\0");
        $this->sees('');
        self::assertSame(['items' => [], 'off' => true, 'make' => true, 'act' => true, 'branches' => true], $this->git->repos(self::member(1), self::SOURCE, new NullCancellation()));
        self::assertSame(['items' => [], 'off' => false, 'make' => false, 'act' => false, 'branches' => true], $this->git->repos(self::member(2), self::SOURCE, new NullCancellation()));
        self::assertSame('not_found', $this->refusal(fn() => $this->git->repos(self::member(3), self::SOURCE, new NullCancellation())));
    }

    public function testChangesOfAPlaceOfSecretsWaitForTheKeeper(): void {
        $no = new NullCancellation();
        self::assertSame('forbidden', $this->refusal(fn() => $this->git->diff(self::member(2), self::SOURCE, 'web', '.env', 'index', true, $no)));
        self::assertSame('forbidden', $this->refusal(fn() => $this->git->file(self::member(2), self::SOURCE, '', '.env', 'HEAD', true, $no)));
        self::assertSame(['path' => '.env', 'base' => 'index', 'consent' => true], $this->git->diff(self::member(1), self::SOURCE, 'web', '.env', 'index', false, $no));
        self::assertSame([], $this->sandbox->looks, 'nothing is read before the word');

        $this->sees("diff --git a/.env b/.env\nindex 1..2\n--- a/.env\n+++ b/.env\n@@ -1 +1 @@\n-A=1\n+A=2\n");
        self::assertSame("@@ -1 +1 @@\n-A=1\n+A=2\n", $this->git->diff(self::member(1), self::SOURCE, 'web', '.env', 'index', true, $no)['patch']);
    }

    public function testAFormerNameThatIsAPlaceOfSecretsWaitsToo(): void {
        $no = new NullCancellation();
        $hash = str_repeat('a', 40);
        self::assertTrue($this->git->diff(self::member(1), self::SOURCE, '', 'a.txt', 'parent', false, $no, $hash, '.env')['consent']);
        self::assertSame('forbidden', $this->refusal(fn() => $this->git->diff(self::member(2), self::SOURCE, '', 'a.txt', 'parent', true, $no, $hash, '.env')));
        self::assertSame([], $this->sandbox->looks);
    }

    public function testBranchesComparisonAndAuthorsAreReadByWhoSeesTheFolder(): void {
        $no = new NullCancellation();
        [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
        $token = 'ghp_' . str_repeat('a1B2', 9);
        $this->sees("refs/heads/main\0$a\0commit\0" . "17\0key $token\0*\0\nend0\0");
        $told = $this->git->branches(self::member(2), self::SOURCE, '', $no);
        self::assertStringNotContainsString($token, json_encode($told, JSON_THROW_ON_ERROR));
        $this->sees("$a\0" . "0\t1\0:000000 100644 $a $b A\0.env\0" . "1\t0\t.env\0");
        self::assertSame(['.env'], array_column((array) $this->git->compare(self::member(2), self::SOURCE, '', $a, $b, $no)['files'], 'path'), 'a name is no secret');
        $this->sees("$a 1 1 1\nauthor Ann\nsummary $token\nend0\n");
        $blame = $this->git->blame(self::member(2), self::SOURCE, '', 'a.txt', false, $no);
        self::assertSame([[1, 1, 0]], $blame['lines']);
        self::assertStringNotContainsString($token, json_encode($blame, JSON_THROW_ON_ERROR));

        $asked = count($this->sandbox->looks);
        self::assertSame(['consent' => true], $this->git->blame(self::member(1), self::SOURCE, '', '.env', false, $no));
        self::assertSame('forbidden', $this->refusal(fn() => $this->git->blame(self::member(2), self::SOURCE, '', '.env', true, $no)));
        self::assertSame('forbidden', $this->refusal(fn() => $this->git->diff(self::member(2), self::SOURCE, '', '.env', $a, true, $no, $b)));
        foreach ([fn(): array => $this->git->compare(self::member(1), self::SOURCE, '', '--output=x', $b, $no), fn(): array => $this->git->compare(self::member(1), self::SOURCE, '', $a, 'main', $no), fn(): array => $this->git->blame(self::member(1), self::SOURCE, '', '../x', false, $no),
            fn(): array => $this->git->diff(self::member(1), self::SOURCE, '', 'a', 'head', false, $no, $b), fn(): array => $this->git->log(self::member(1), self::SOURCE, '', ['without' => 'main'], $no), fn(): array => $this->git->log(self::member(1), self::SOURCE, '', ['all' => true, 'path' => 'a'], $no)] as $bad) {
            self::assertSame('path', $this->refusal($bad));
        }
        self::assertSame('not_found', $this->refusal(fn() => $this->git->branches(self::member(3), self::SOURCE, '', $no)));
        self::assertCount($asked, $this->sandbox->looks, 'nothing of these was asked');
    }

    public function testCommitsAreReadByWhoSeesTheFolder(): void {
        $no = new NullCancellation();
        $hash = str_repeat('a', 40);
        $token = 'ghp_' . str_repeat('a1B2', 9);
        $this->sees("from$hash\0$hash\0\0Ann\0ann@x\0" . "17\0\0key $token\0end0\0");
        $log = $this->git->log(self::member(2), self::SOURCE, '', [], $no);
        self::assertSame($hash, $log['from']);
        self::assertStringNotContainsString($token, json_encode($log, JSON_THROW_ON_ERROR), 'a secret in a message is masked');
        $this->sees("$hash\0\0Ann\0ann@x\0" . "17\0\0s\0" . "s\n\n$token\n\0");
        self::assertStringNotContainsString($token, json_encode($this->git->commit(self::member(2), self::SOURCE, '', $hash, $no), JSON_THROW_ON_ERROR));
        self::assertSame('not_found', $this->refusal(fn() => $this->git->log(self::member(3), self::SOURCE, '', [], $no)));
        self::assertSame('not_found', $this->refusal(fn() => $this->git->commit(self::member(3), self::SOURCE, '', $hash, $no)));
        foreach ([['from' => 'main'], ['from' => '--all'], ['path' => '../x'], ['skip' => 100_001], ['skip' => -1], ['query' => "a\nb"], ['query' => str_repeat('a', 201)]] as $bad) {
            self::assertSame('path', $this->refusal(fn() => $this->git->log(self::member(1), self::SOURCE, '', $bad, $no)));
        }
        foreach (['HEAD', 'main', 'abcdef1', ''] as $bad) {
            self::assertSame('path', $this->refusal(fn() => $this->git->commit(self::member(1), self::SOURCE, '', $bad, $no)));
        }
        self::assertSame('path', $this->refusal(fn() => $this->git->diff(self::member(1), self::SOURCE, '', 'a', 'parent', false, $no)), 'the parent of no commit');
    }

    public function testWhatIsNotAPathOrARevisionIsRefused(): void {
        $no = new NullCancellation();
        self::assertSame('path', $this->refusal(fn() => $this->git->diff(self::member(1), self::SOURCE, '../x', 'a', 'index', false, $no)));
        self::assertSame('path', $this->refusal(fn() => $this->git->diff(self::member(1), self::SOURCE, '', '', 'index', false, $no)));
        self::assertSame('path', $this->refusal(fn() => $this->git->diff(self::member(1), self::SOURCE, '', 'a', '--output=x', false, $no)));
        self::assertSame('path', $this->refusal(fn() => $this->git->file(self::member(1), self::SOURCE, '', 'a', 'main', false, $no)));
        self::assertSame([], $this->sandbox->looks);
        $this->sees('', 3);
        self::assertSame('file', $this->refusal(fn() => $this->git->status(self::member(1), self::SOURCE, 'none', $no)), 'no repository there');
    }

    /** spec: brief/scheduler.md#репозиторий-папки-проекта */
    public function testOnlyWhoWritesTheProjectMakesAndTakesAwayItsRepository(): void {
        $no = new NullCancellation();
        self::assertSame('forbidden', $this->refusal(fn() => $this->git->create(self::member(2), self::SOURCE, $no)));
        self::assertSame('forbidden', $this->refusal(fn() => $this->git->drop(self::member(2), self::SOURCE, true, $no)));
        self::assertSame([], $this->sandbox->calls);

        self::assertSame(['state' => 'done'], $this->git->create(self::member(1), self::SOURCE, $no));
        $this->sandbox->outcomes = [new CommandOutcome(5, '3 1', '', false, false, 1)];
        self::assertSame(['state' => 'asks', 'commits' => 3, 'remotes' => 1], $this->git->drop(self::member(1), self::SOURCE, false, $no));
    }
}
