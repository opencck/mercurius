<?php

declare(strict_types=1);

namespace OpenCCK\Test\Sandbox;

use OpenCCK\App\Agent\Sandbox\GitReading;

/**
 * The questions to git in a real sandbox, as the member.
 *
 * spec: brief/client-app.md#чтение-git-в-песочнице
 *
 * @group sandbox
 */
final class GitReadingShellTest extends SandboxTestCase {
    /** @return array{exitCode: int, out: string, cut: bool, timedOut: bool} */
    private function look(string $command): array {
        return $this->files->look(7, self::limits(), $command, '.', 30, 8_000_000);
    }

    private function made(): void {
        $made = $this->sh(7, "git init -q -b main . && git config user.name a && git config user.email a@a && printf 'one\ntwo\n' > a.txt && echo d > gone.txt && echo '*.log' > .gitignore && git add . && git commit -qm first"
            . " && printf 'one\n2\n' > a.txt && git add a.txt && printf 'one\n2\nthree\n' > a.txt && rm gone.txt && echo n > 'new file' && echo l > x.log && mkdir -p web/api && git -C web/api init -q");
        self::assertSame(0, $made->exitCode, $made->stderr);
    }

    public function testRepositoriesStateAndChanges(): void {
        $this->made();

        self::assertSame(['', 'web/api'], array_column(GitReading::toldRepos($this->look(GitReading::repos())['out'])['items'], 'path'));
        $status = GitReading::toldStatus($this->look(GitReading::status(''))['out']);
        self::assertNotNull($status);
        self::assertSame(['main', false, ['x.log']], [$status['branch'], $status['more'], $status['ignored']]);
        self::assertSame([['a.txt', 'modified', 'modified'], ['gone.txt', null, 'deleted'], ['new file', null, 'untracked']], array_map(static fn(array $i): array => [$i['path'], $i['index'], $i['work']], array_slice($status['items'], 0, 3)));
        self::assertStringContainsString('+three', GitReading::toldDiff($this->look(GitReading::diff('', 'a.txt', 'index'))['out'])['patch']);
        self::assertStringNotContainsString('three', GitReading::toldDiff($this->look(GitReading::diff('', 'a.txt', 'staged'))['out'])['patch']);
        self::assertSame('deleted', GitReading::toldDiff($this->look(GitReading::diff('', 'gone.txt', 'head'))['out'])['state']);
        self::assertSame("one\ntwo\n", GitReading::toldFile($this->look(GitReading::file('', 'a.txt', 'HEAD'))['out'])['text'] ?? null);
        self::assertSame(4, $this->look(GitReading::file('', 'none', 'HEAD'))['exitCode']);
        self::assertSame(4, $this->look(GitReading::diff('', 'a.txt', '9'))['exitCode'], 'no such snapshot');
        self::assertSame(3, $this->look(GitReading::status('web'))['exitCode'], 'a folder of a repository is not one');
    }

    public function testCommitsAreRead(): void {
        $this->made();
        $done = $this->sh(7, "git stash -q -u && git mv a.txt b.txt && git commit -qm 'move it' && echo more >> b.txt && git commit -qam 'Third [x' -m 'the body' && git tag v1 && git checkout -qb side HEAD~1"
            . " && echo z > z && git add z && git commit -qm side && git checkout -q main && git merge -q -m merged side && git update-ref refs/mercurius/snapshots/3 \$(git commit-tree -m snap HEAD^{tree}) && git rev-parse HEAD HEAD^1");
        self::assertSame(0, $done->exitCode, $done->stderr);
        [$merge, $third] = explode("\n", trim($done->stdout));

        $log = GitReading::toldLog($this->look(GitReading::log('', '', '', 0, '', 'text'))['out']);
        self::assertNotNull($log);
        self::assertSame([$merge, false, 5, 'merged'], [$log['from'], $log['more'], count($log['items']), $log['items'][0]['subject']]);
        self::assertSame([['kind' => 'head', 'name' => 'main']], $log['items'][0]['refs'], 'a snapshot is no mark');
        self::assertCount(2, $log['items'][0]['parents']);
        $next = GitReading::toldLog($this->look(GitReading::log('', '', $third, 1, '', 'text'))['out']);
        self::assertSame(['move it', 'first'], array_column($next['items'] ?? [], 'subject'));
        $file = GitReading::toldLog($this->look(GitReading::log('', 'b.txt', '', 0, '', 'text'))['out']);
        self::assertSame(['b.txt', 'b.txt', 'a.txt'], array_column($file['items'] ?? [], 'path'), 'the names it had');
        foreach ([['THIRD [', 'text', 1], ['the body', 'text', 1], ['A@A', 'author', 5], ['nobody', 'author', 0], [substr($third, 0, 8), 'text', 1], ['--all', 'text', 0]] as [$query, $by, $count]) {
            self::assertCount($count, GitReading::toldLog($this->look(GitReading::log('', '', '', 0, $query, $by))['out'])['items'] ?? [0, 0, 0, 0, 0, 0, 0], $query);
        }

        $commit = GitReading::toldCommit($this->look(GitReading::show('', $third))['out']);
        self::assertNotNull($commit);
        self::assertSame("Third [x\n\nthe body", $commit['message']);
        self::assertSame([['path' => 'b.txt', 'state' => 'modified', 'added' => 1, 'removed' => 0]], $commit['files']);
        $moved = GitReading::toldCommit($this->look(GitReading::show('', $file['items'][1]['hash'] ?? ''))['out']);
        self::assertSame(['renamed', 'a.txt'], [$moved['files'][0]['state'] ?? '', $moved['files'][0]['from'] ?? '']);
        self::assertSame(['added', 'added', 'added'], array_column(GitReading::toldCommit($this->look(GitReading::show('', $file['items'][2]['hash'] ?? ''))['out'])['files'] ?? [], 'state'), 'the first one, against nothing');
        self::assertSame(['z'], array_column(GitReading::toldCommit($this->look(GitReading::show('', $merge))['out'])['files'] ?? [], 'path'), 'a merge — against its first parent');
        self::assertSame(4, $this->look(GitReading::show('', str_repeat('1', 40)))['exitCode']);

        self::assertSame("@@ -1,2 +1,3 @@\n one\n two\n+more\n", GitReading::toldDiff($this->look(GitReading::diff('', 'b.txt', 'parent', $third))['out'])['patch']);
        $since = GitReading::toldDiff($this->look(GitReading::diff('', 'b.txt', $file['items'][2]['hash'] ?? '', '', 'a.txt'))['out']);
        self::assertSame(['modified', "@@ -1,2 +1,3 @@\n one\n two\n+more\n"], [$since['state'], $since['patch']], 'the file of now against one under a former name');
        $second = GitReading::toldLog($this->look(GitReading::log('', 'b.txt', '', 1, '', 'text'))['out'], 1);
        self::assertSame(['b.txt', 'a.txt'], array_column($second['items'] ?? [], 'path'), 'the next page goes on where the first one ended');
        self::assertSame([], GitReading::toldLog($this->look(GitReading::log('', 'b.txt', '', 0, substr($merge, 0, 12), 'text'))['out'])['items'] ?? [0], 'a commit that did not change the file');
    }

    public function testBranchesAreReadAndCompared(): void {
        $this->made();
        $done = $this->sh(7, "git stash -q -u && git checkout -qb side && printf 'one\ntwo\nthree\n' > a.txt && git commit -qam on-side && git checkout -q main && echo m > m && git add m && git commit -qm on-main && git tag -a -m note v1 && git tag tree HEAD^{tree} && git update-ref refs/mercurius/snapshots/1 HEAD && git rev-parse main side main~1");
        self::assertSame(0, $done->exitCode, $done->stderr);
        [$main, $side, $first] = explode("\n", trim($done->stdout));

        $told = GitReading::toldBranches($this->look(GitReading::branches(''))['out']);
        $names = array_map(static fn(array $b): array => [$b['kind'], $b['name'], $b['hash'], $b['head']], $told['items'] ?? []);
        sort($names);
        self::assertSame([['branch', 'main', $main, true], ['branch', 'side', $side, false], ['tag', 'v1', $main, false]], $names);
        $compared = GitReading::toldCompare($this->look(GitReading::compare('', $main, $side))['out']);
        self::assertSame(['base' => $first, 'ahead' => 1, 'behind' => 1, 'more' => false, 'files' => [['path' => 'a.txt', 'state' => 'modified', 'added' => 1, 'removed' => 0]]], $compared);
        self::assertSame("@@ -1,2 +1,3 @@\n one\n two\n+three\n", GitReading::toldDiff($this->look(GitReading::diff('', 'a.txt', $first, $side))['out'])['patch']);
        self::assertSame(['on-side'], array_column(GitReading::toldLog($this->look(GitReading::log('', '', $side, 0, '', 'text', false, $main))['out'])['items'] ?? [], 'subject'));
        self::assertSame([$first], array_column(GitReading::toldLog($this->look(GitReading::log('', '', '', 0, $first, 'text', true))['out'])['items'] ?? [], 'hash'));
        self::assertSame([$first], array_column(GitReading::toldLog($this->look(GitReading::log('', '', $side, 0, $first, 'text', false, $main))['out'])['items'] ?? [], 'hash'));
        self::assertCount(3, GitReading::toldLog($this->look(GitReading::log('', '', '', 0, '', 'text', true))['out'])['items'] ?? [], 'every branch, no snapshot and no stash');
        self::assertSame(4, $this->look(GitReading::compare('', $main, str_repeat('1', 40)))['exitCode']);
    }

    public function testAuthorsOfLinesAreRead(): void {
        $this->made();
        $this->sh(7, "git commit -qam second && printf 'one\n2\nthree\nfour\n' > a.txt && ln -s a.txt link; echo o > other; git config mailmap.file /etc/passwd");
        $told = GitReading::toldBlame($this->look(GitReading::blame('', 'a.txt'))['out']);
        $names = array_map(/** @param array{int, int, int} $run */ static fn(array $run): string => $told['commits'][$run[2]]['subject'] ?? '', $told['lines'] ?? []);
        self::assertSame([false, [[1, 1], [2, 2], [4, 1]]], [$told['late'] ?? true, array_map(static fn(array $l): array => [$l[0], $l[1]], $told['lines'] ?? [])]);
        self::assertSame(-1, $told['lines'][2][2] ?? 0);
        self::assertSame(['first', 'second'], array_slice($names, 0, 2));
        foreach (['link', 'other', 'none', 'web'] as $path) {
            self::assertSame(4, $this->look(GitReading::blame('', $path))['exitCode'], $path);
        }
    }

    public function testChangesAreThoseOfOneFileAlone(): void {
        $this->made();
        $done = $this->sh(7, 'mkdir conf && echo KEY=1 > conf/.env && echo o > conf/o && git add conf && git commit -qm conf && git rev-parse HEAD && git mv a.txt c.txt && git commit -qm move && echo other > a.txt && git add a.txt && git commit -qm other');
        self::assertSame(0, $done->exitCode, $done->stderr);
        $conf = trim($done->stdout);

        foreach ([GitReading::diff('', 'conf', 'parent', $conf), GitReading::diff('', 'conf/o', 'parent', $conf, 'conf'), GitReading::diff('', 'conf', $conf . '')] as $i => $command) {
            $told = $this->look($command);
            self::assertStringNotContainsString('KEY', $told['out'], (string) $i);
        }
        self::assertSame(4, $this->look(GitReading::diff('', 'conf', 'parent', $conf))['exitCode'], 'a folder is no file');
        // a.txt is another file by now: what is told is c.txt
        self::assertStringNotContainsString('other', $this->look(GitReading::diff('', 'c.txt', $conf, '', 'a.txt'))['out']);
    }

    public function testAHostileRepositoryStartsNothingAndLeadsNowhere(): void {
        $this->made();
        $this->sh(7, "git config filter.x.clean 'touch PWNED; cat' && git config diff.x.textconv 'touch PWNED; cat' && git config diff.x.command 'touch PWNED' && git config core.fsmonitor 'touch PWNED' && git config core.pager 'touch PWNED' && git config log.showSignature true && git config gpg.program 'touch PWNED'"
            . " && printf '* filter=x diff=x\n' > .gitattributes && ln -s web/api link && mkdir out && printf 'gitdir: /etc\n' > out/.git && mkdir tree && git -C tree init -q && git -C tree config core.worktree /");

        foreach ([GitReading::repos(), GitReading::status(''), GitReading::diff('', 'a.txt', 'index'), GitReading::diff('', 'a.txt', 'head'), GitReading::log('', '', '', 0, '', 'text'), GitReading::log('', 'a.txt', '', 0, 'x', 'author'), GitReading::file('', 'a.txt', 'HEAD')] as $command) {
            $this->look($command);
        }
        self::assertSame("no\n", $this->sh(7, '[ -e PWNED ] && echo yes || echo no')->stdout);
        foreach (['link', 'out', 'tree'] as $repo) {
            self::assertSame(3, $this->look(GitReading::status($repo))['exitCode'], $repo);
        }
    }
}
