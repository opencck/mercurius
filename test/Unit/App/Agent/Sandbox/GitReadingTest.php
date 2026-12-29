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
