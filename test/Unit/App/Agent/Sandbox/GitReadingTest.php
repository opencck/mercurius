<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Sandbox;

use OpenCCK\App\Agent\Sandbox\GitReading;
use PHPUnit\Framework\TestCase;

/** spec: brief/client-app.md#чтение-git-в-песочнице */
final class GitReadingTest extends TestCase {
    public function testRepositoriesAreTold(): void {
        $told = GitReading::toldRepos("none\0rcreated\tabc1234\tmain\t\0rsubmodule\t\t\tlib/a b\0rrepository\tx\ty\t../out\0");

        self::assertTrue($told['none']);
        self::assertSame([
            ['path' => '', 'kind' => 'created', 'branch' => 'main', 'head' => 'abc1234'],
            ['path' => 'lib/a b', 'kind' => 'submodule', 'branch' => '', 'head' => ''],
        ], $told['items'], 'a path out of the folder is not told');
    }

    public function testAStateIsTold(): void {
        $h = str_repeat('a', 40);
        $told = GitReading::toldStatus("2\t1700000000\tbefore run 5\nx\t1\ty\n\0# branch.oid $h\0# branch.head main\0# branch.upstream origin/main\0# branch.ab +2 -1\0"
            . "1 MM N... 100644 100644 100644 $h $h a b.txt\0" . "2 R. N... 100644 100644 100644 $h $h R100 new.txt\0old.txt\0"
            . "1 .D N... 100644 100644 000000 $h $h gone\0" . "u UU N... 100644 100644 100644 100644 $h $h $h both.txt\0? fresh.txt\0! build/\0? bad\\name\0end0\0");

        self::assertNotNull($told);
        self::assertSame(['main', $h, 'origin/main', 2, 1, false], [$told['branch'], $told['head'], $told['upstream'], $told['ahead'], $told['behind'], $told['more']]);
        self::assertSame([['id' => 2, 'at' => 1700000000, 'reason' => 'before run 5']], $told['snapshots']);
        self::assertSame(['build/'], $told['ignored']);
        self::assertSame([
            ['path' => 'a b.txt', 'index' => 'modified', 'work' => 'modified'],
            ['path' => 'new.txt', 'index' => 'renamed', 'work' => null, 'from' => 'old.txt'],
            ['path' => 'gone', 'index' => null, 'work' => 'deleted'],
            ['path' => 'both.txt', 'index' => 'conflict', 'work' => 'conflict'],
            ['path' => 'fresh.txt', 'index' => null, 'work' => 'untracked'],
        ], $told['items']);
    }

    public function testAStateCutOrFailed(): void {
        self::assertNull(GitReading::toldStatus("\0end128\0"));
        self::assertTrue(GitReading::toldStatus("\0? a\0")['more'] ?? false, 'no end — the time or the bytes ran out');
        self::assertTrue(GitReading::toldStatus("\0? a\0end124\0")['more'] ?? false);
    }

    public function testChangesAreTold(): void {
        $head = "diff --git a/x b/x\nindex 1..2 100644\n--- a/x\n+++ b/x\n";
        self::assertSame(['state' => 'same', 'binary' => false, 'cut' => false, 'patch' => ''], GitReading::toldDiff(''));
        self::assertSame(['state' => 'modified', 'binary' => false, 'cut' => false, 'patch' => "@@ -1 +1 @@\n-a\n+b\n"], GitReading::toldDiff($head . "@@ -1 +1 @@\n-a\n+b\n"));
        self::assertSame('added', GitReading::toldDiff("diff --git a/x b/x\nnew file mode 100644\nindex 0..1\n")['state']);
        self::assertTrue(GitReading::toldDiff("diff --git a/x b/x\nindex 1..2\nBinary files a/x and b/x differ\n")['binary']);
        $long = GitReading::toldDiff($head . "@@ -1 +1 @@\n+" . str_repeat('x', GitReading::TEXT_MAX));
        self::assertSame([true, ''], [$long['cut'], $long['patch']], 'half a patch is not shown');
    }

    public function testAnOldFileIsTold(): void {
        self::assertSame(['size' => 4, 'text' => "a\nb\n"], GitReading::toldFile("4\na\nb\n"));
        self::assertSame(['size' => 2, 'text' => null], GitReading::toldFile("2\n\0x"));
        self::assertNull(GitReading::toldFile(''));
    }

    public function testCommitsAreTold(): void {
        [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
        $told = GitReading::toldLog("from$a\0$a\0$b $a\0Ann\0ann@x\0" . "1700000000\0HEAD -> refs/heads/main, tag: refs/tags/v1, refs/remotes/origin/main, refs/mercurius/snapshots/1\0one\u{202e}\0\nold name.txt\0"
            . "$b\0\0Bob\0\0" . "1600000000\0\0\0end0\0");

        self::assertNotNull($told);
        self::assertSame([$a, false], [$told['from'], $told['more']]);
        self::assertSame(['hash' => $a, 'parents' => [$b, $a], 'author' => 'Ann', 'mail' => 'ann@x', 'at' => 1700000000,
            'refs' => [['kind' => 'head', 'name' => 'main'], ['kind' => 'tag', 'name' => 'v1'], ['kind' => 'remote', 'name' => 'origin/main']], 'subject' => 'one ', 'path' => 'old name.txt'], $told['items'][0]);
        self::assertSame([$b, [], '', ''], [$told['items'][1]['hash'], $told['items'][1]['parents'], $told['items'][1]['mail'], $told['items'][1]['subject']]);
        self::assertArrayNotHasKey('path', $told['items'][1]);
    }

    public function testCommitsCutOrFailed(): void {
        $a = str_repeat('a', 40);
        $one = "$a\0\0A\0a\0" . "1\0\0s\0";
        self::assertNull(GitReading::toldLog("from$a\0end128\0"));
        self::assertSame(['from' => '', 'more' => false, 'late' => false, 'items' => []], GitReading::toldLog("from\0end0\0"), 'no commits yet');
        $late = GitReading::toldLog("from$a\0$one$one" . 'end124' . "\0");
        self::assertSame([true, 1], [$late['more'] ?? false, count($late['items'] ?? [])], 'the last one may be half told');
        $many = GitReading::toldLog("from$a\0" . str_repeat($one, GitReading::PAGE + 1) . "end0\0");
        self::assertSame([true, GitReading::PAGE], [$many['more'] ?? false, count($many['items'] ?? [])]);
    }

    public function testACommitIsTold(): void {
        [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
        $told = GitReading::toldCommit("$a\0$b\0Ann\0ann@x\0" . "17\0\0subject\0" . "subject\n\nbody\u{202e}\n\tmore\n\0"
            . ":100644 100644 $a $b M\0a.txt\0:100644 100644 $a $b R090\0old\0new\0:000000 100644 $a $b A\0bin\0:100644 000000 $a $b D\0.env\0"
            . "3\t1\ta.txt\0" . "1\t0\t\0old\0new\0" . "-\t-\tbin\0" . "0\t9\t.env\0");

        self::assertNotNull($told);
        self::assertSame(["subject\n\nbody\n\tmore", false, false], [$told['message'], $told['cut'], $told['more']]);
        self::assertSame([
            ['path' => 'a.txt', 'state' => 'modified', 'added' => 3, 'removed' => 1],
            ['path' => 'new', 'state' => 'renamed', 'from' => 'old', 'added' => 1, 'removed' => 0],
            ['path' => 'bin', 'state' => 'added', 'added' => null, 'removed' => null],
            ['path' => '.env', 'state' => 'deleted', 'added' => 0, 'removed' => 9],
        ], $told['files']);
        self::assertNull(GitReading::toldCommit(''));
    }

    public function testAPageUnderAPathLeavesOutTheFirstOnes(): void {
        $row = static fn(string $c, string $at): string => str_repeat($c, 40) . "\0\0A\0a@x\0$at\0\0s$c\0\nname $c\0";
        $told = GitReading::toldLog('from' . str_repeat('a', 40) . "\0" . $row('a', '1') . $row('b', '99999999999999') . $row('c', '-5') . "end0\0", 1);

        self::assertNotNull($told);
        self::assertSame(['name b', 'name c'], array_column($told['items'], 'path'));
        self::assertSame([8_640_000_000_000, 0], array_column($told['items'], 'at'), 'a date every client can show');
    }

    public function testALogCutByItsRoomIsLate(): void {
        self::assertSame([true, true, []], array_values(array_diff_key(GitReading::toldLog("from\0end141\0") ?? [], ['from' => 0])));
    }

    public function testBranchesAreTold(): void {
        [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
        $one = static fn(string $ref, string $type = 'commit', string $head = ' '): string => "$ref\0$a\0$type\0" . "17\0s\u{202e}\0$head\0\n";
        $out = $one('refs/heads/main', head: '*') . $one('refs/remotes/origin/HEAD') . $one('refs/remotes/origin/x') . $one('refs/tags/v1') . $one('refs/tags/tree', 'tree') . $one('refs/mercurius/snapshots/1');
        $told = GitReading::toldBranches($out . "end0\0");
        self::assertNotNull($told);
        self::assertSame([false, [['branch', 'main', true], ['remote', 'origin/x', false], ['tag', 'v1', false]]], [$told['more'], array_map(static fn(array $i): array => [$i['kind'], $i['name'], $i['head']], $told['items'])]);
        self::assertSame([$a, 17, 's '], [$told['items'][0]['hash'], $told['items'][0]['at'], $told['items'][0]['subject']]);
        self::assertTrue(GitReading::toldBranches($one('refs/heads/a') . "refs/heads/b\0$b")['more'] ?? false, 'cut');
        self::assertCount(1, GitReading::toldBranches($one('refs/heads/a') . "refs/heads/b\0$b\0commit")['items'] ?? [], 'half a branch is none');
        self::assertNull(GitReading::toldBranches("end128\0"));
        self::assertTrue(GitReading::toldBranches(str_repeat($one('refs/heads/a'), GitReading::BRANCHES_MAX + 1) . "end0\0")['more'] ?? false);
    }

    public function testAComparisonIsTold(): void {
        [$a, $b] = [str_repeat('a', 40), str_repeat('b', 40)];
        $told = GitReading::toldCompare("$a\0" . "2\t5\0:100644 100644 $a $b M\0a.txt\0" . "1\t2\ta.txt\0");
        self::assertSame(['base' => $a, 'ahead' => 5, 'behind' => 2, 'more' => false, 'files' => [['path' => 'a.txt', 'state' => 'modified', 'added' => 1, 'removed' => 2]]], $told);
        self::assertSame([null, null], [GitReading::toldCompare("\0\0")['base'] ?? null, GitReading::toldCompare("\0\0")['ahead'] ?? null], 'nothing in common, not counted');
        self::assertNull(GitReading::toldCompare("fatal\0\0"));
    }

    public function testAuthorsOfLinesAreTold(): void {
        [$a, $b, $new] = [str_repeat('a', 40), str_repeat('b', 40), str_repeat('0', 40)];
        $out = "$new 3 3 1\nauthor Not Committed Yet\nsummary x\nfilename a\n$a 1 1 2\nauthor Ann\u{202e}\nauthor-mail <ann@x>\nauthor-time 17\nsummary one\nfilename a\n"
            . "$b 9 4 1\nauthor Bob\nauthor-mail <b@x>\nauthor-time 18\nsummary $a 1 1 1\nfilename a\n$a 7 5 1\nfilename a\nend0\n";
        $told = GitReading::toldBlame($out);
        self::assertNotNull($told);
        self::assertSame([false, [[1, 2, 0], [3, 1, -1], [4, 1, 1], [5, 1, 0]]], [$told['late'], $told['lines']]);
        self::assertSame(['hash' => $a, 'author' => 'Ann ', 'mail' => 'ann@x', 'at' => 17, 'subject' => 'one'], $told['commits'][0]);
        self::assertCount(2, $told['commits']);
        self::assertNull(GitReading::toldBlame("end128\n"));
        self::assertTrue(GitReading::toldBlame("$a 1 1 2\nend124\n")['late'] ?? false);
    }

    public function testARevisionIsAHashOrANumber(): void {
        self::assertTrue(GitReading::commit('HEAD'));
        self::assertTrue(GitReading::commit(str_repeat('a', 40)));
        foreach (['main', '--all', 'HEAD~1', "HEAD\n", 'abc'] as $bad) {
            self::assertFalse(GitReading::commit($bad), $bad);
        }
        self::assertNull(GitReading::snapshot('01'));
        self::assertNull(GitReading::snapshot("1\n"));
    }
}
