<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Sandbox;

use OpenCCK\App\Agent\Sandbox\GitDeed;
use OpenCCK\App\Agent\Sandbox\GitReading;
use PHPUnit\Framework\TestCase;

/**
 * The deeds of a person, run by a real git: a repository, another one that plays the remote side, and an `ssh` that runs
 * the asked command here and writes down what it was given.
 *
 * spec: brief/client-app.md#действия-git-и-удалённые-репозитории
 */
final class GitDeedTest extends TestCase {
    private const URL = 'git@there.test:o/r.git';
    private string $dir = '';

    protected function setUp(): void {
        $this->dir = str_replace('\\', '/', sys_get_temp_dir()) . '/git-deed-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/work', 0700, true);
        $this->sh('git init -q -b main . && git config user.name x && git config user.email x@x && git config core.autocrlf false && printf "one\n" > a.txt && printf "b\n" > b.txt && git add . && git commit -qm first'
            . ' && git init -q --bare -b main ../there.git');
        file_put_contents($this->dir . '/ssh', "#!/bin/sh\nfor last; do :; done\nenv > '{$this->dir}/ssh-env'\ncase \"\$last\" in *upload-pack*) exec git-upload-pack ../../there.git;; *) exec git-receive-pack ../../there.git;; esac\n");
    }

    protected function tearDown(): void {
        $this->sh('cd / && rm -rf -- ' . escapeshellarg($this->dir));
    }

    /**
     * @param array<string, string> $env
     * @return array{int, string}
     */
    private function sh(string $command, array $env = []): array {
        $process = proc_open(['sh', '-c', 'exec bash -c "$0" 2>&1', $command], [1 => ['pipe', 'w']], $pipes, $this->dir . '/work', $env + getenv());
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($process), $out];
    }

    /**
     * @param array<string, string> $env
     * @return array{string, string} the state and what git said
     */
    private function deed(string $command, array $env = []): array {
        // git of this machine may lie elsewhere than in the sandbox
        $command = str_replace('PATH=/usr/local/bin:/usr/bin:/bin', 'PATH="$PATH"', $command);
        if (PHP_OS_FAMILY === 'Windows') {
            // git of Windows writes and reads `C:/…`: let the shell name folders the same way
            $command = "pwd() { builtin pwd -W; }\n" . $command;
        }
        [$code, $out] = $this->sh($command, $env);
        return [GitDeed::state($code, $out), $out];
    }

    /** @return array{string, string} */
    private function net(string $command): array {
        // the temporary folder of the command is where the remote side is found from
        return $this->deed(str_replace(['mktemp -d', '../../there.git'], ["mktemp -d '{$this->dir}/tmp.XXXXXX'", $this->dir . '/there.git'], $command), [GitDeed::SSH => "sh '{$this->dir}/ssh'"]);
    }

    /** A commit of the index as it is now on `$branch`. */
    private function commit(string $branch, string $message, string $name, string $mail, string $head): string {
        return GitDeed::commit('', $message, $name, $mail, $head, $branch, $this->index());
    }

    private function index(): string {
        [, $out] = $this->deed(GitReading::status(''));
        return (GitReading::toldStatus($out) ?? self::fail($out))['staged'];
    }

    private function told(string $command): string {
        return trim($this->sh($command)[1]);
    }

    public function testFilesGoIntoTheIndexAndOutOfIt(): void {
        $this->sh('printf "two\n" >> a.txt; rm b.txt; mkdir -p "new dir"; echo n > "new dir/it'."'".'s"; echo k > .env');

        self::assertSame(['done', ''], $this->deed(GitDeed::stage('', ['a.txt', 'b.txt', "new dir/it's"])));
        self::assertSame("M  a.txt\nD  b.txt\nA  \"new dir/it's\"\n?? .env", $this->told('git status --porcelain'));
        self::assertSame(['done', ''], $this->deed(GitDeed::unstage('', ['b.txt', "new dir/it's"])));
        self::assertSame("M  a.txt\n D b.txt\n?? .env\n?? \"new dir/\"", $this->told('git status --porcelain'));
    }

    public function testAFolderWhereAFileWasBringsNothingUnasked(): void {
        $this->sh('rm a.txt && mkdir a.txt && echo KEY > a.txt/.env');

        self::assertSame('done', $this->deed(GitDeed::stage('', ['a.txt']))[0]);

        self::assertSame("D  a.txt\n?? a.txt/", $this->told('git status --porcelain'), 'the file is gone, the folder is not in');
    }

    public function testBeforeTheFirstCommit(): void {
        $this->sh('rm -rf .git && git init -q -b main . && git config core.autocrlf false');
        self::assertSame('done', $this->deed(GitDeed::stage('', ['a.txt', 'b.txt']))[0]);
        self::assertSame('done', $this->deed(GitDeed::unstage('', ['b.txt']))[0]);
        self::assertSame("A  a.txt\n?? b.txt", $this->told('git status --porcelain'));
        self::assertSame('done', $this->deed($this->commit('main', 'the first', 'Ann', 'ann@x.test', ''))[0]);
        self::assertSame('Ann <ann@x.test> Ann the first', $this->told('git log --format="%an <%ae> %cn %s"'));
    }

    public function testFilesAreTakenBack(): void {
        $this->sh('echo two >> a.txt; git add a.txt; echo three >> a.txt; echo n > n.txt; git add n.txt');

        self::assertSame('done', $this->deed(GitDeed::restore('', ['a.txt'], false, ''))[0]);
        self::assertSame("one\ntwo", $this->told('cat a.txt'));
        self::assertSame('done', $this->deed(GitDeed::restore('', ['a.txt', 'n.txt'], true, ''))[0]);
        self::assertSame("one\nn\n?? n.txt", $this->told('cat a.txt n.txt; git status --porcelain'), 'a new file stays, out of the index');
        $this->sh('echo two >> a.txt');
        self::assertNotSame('done', $this->deed(GitDeed::restore('', ['a.txt'], false, 'false || exit 8'))[0]);
        self::assertSame("one\ntwo", $this->told('cat a.txt'), 'nothing is taken back unless what is there was kept');
    }

    public function testACommitIsOfThePersonAndStartsNoProgram(): void {
        $this->sh('mkdir -p .git/hooks; printf "#!/bin/sh\ntouch ../hook\n" | tee .git/hooks/pre-commit .git/hooks/post-commit >/dev/null; chmod +x .git/hooks/*; git config commit.gpgSign true; git config gpg.program "touch ../gpg"; echo two >> a.txt');
        $head = $this->told('git rev-parse HEAD');

        self::assertSame('nothing', $this->deed($this->commit('main', 'x', 'Ann', 'ann@x.test', $head))[0], 'what is not in the index is not taken by itself');
        $this->sh('git add a.txt');
        self::assertSame('changed', $this->deed($this->commit('main', 'x', 'Ann', 'ann@x.test', str_repeat('1', 40)))[0]);
        self::assertSame('done', $this->deed($this->commit('main', "it's \$(touch ../sub)\n\n# a line\n", "O'Hara; id", 'ann@x.test', $head))[0]);

        self::assertSame("O'Hara; id|it's \$(touch ../sub)\n\n# a line", $this->told('git log -1 --format="%an|%B"'));
        self::assertSame('there.git', $this->told('ls .. | grep -v -e work -e ssh'), 'no hook, no signature');
        self::assertStringContainsString('commit', $this->told('git reflog -1'), 'it can be found again');
    }

    public function testACommitIsWhatThePersonSaw(): void {
        $this->sh('echo two >> a.txt; git add a.txt');
        $head = $this->told('git rev-parse HEAD');
        $asked = $this->commit('main', 'x', 'Ann', 'ann@x.test', $head);

        $this->sh('echo KEY > .env; git add .env');
        self::assertSame('changed', $this->deed($asked)[0], 'a file someone added meanwhile does not go in');
        $this->sh('git rm -q --cached .env; git checkout -q -b other');
        self::assertSame('changed', $this->deed($asked)[0], 'another branch');
        $this->sh('git checkout -q main');
        self::assertSame('done', $this->deed($asked)[0]);
    }

    public function testNothingButTheNamedFilesIsTakenBack(): void {
        $this->sh('mkdir d && echo x > d/x && git add d && git commit -qm d');
        $this->sh('rm a.txt && mkdir a.txt && echo KEY > a.txt/.env; rm -r d && echo mine > d');
        foreach ([true, false] as $head) {
            self::assertSame('changed', $this->deed(GitDeed::restore('', ['a.txt'], $head, ''))[0]);
            self::assertSame('changed', $this->deed(GitDeed::restore('', ['d/x'], $head, ''))[0]);
        }
        self::assertSame("KEY\nmine", $this->told('cat a.txt/.env d'));
        self::assertSame('done', $this->deed(GitDeed::stage('', ['d/x']))[0], 'a file whose folder is gone leaves the index');
        $this->sh('rm d a.txt/.env');
        self::assertSame('done', $this->deed(GitDeed::restore('', ['a.txt', 'd/x'], true, ''))[0]);
        self::assertSame("one\nx", $this->told('cat a.txt d/x'));
    }

    public function testAProgramInTheSettingsDoesNotStart(): void {
        $this->sh('for e in post-index-change reference-transaction pre-commit post-commit; do git config "hook.x y.$e.command" "touch ../hook; true"; git config "hook.x y.$e.event" $e; done; echo two >> a.txt');

        self::assertSame('done', $this->deed(GitDeed::stage('', ['a.txt']))[0]);
        self::assertSame('done', $this->deed($this->commit('main', 'x', 'Ann', 'ann@x.test', $this->told('git rev-parse HEAD')))[0]);
        $this->sh('echo two >> a.txt');
        self::assertSame('done', $this->deed(GitDeed::restore('', ['a.txt'], false, ''))[0]);
        self::assertFileDoesNotExist($this->dir . '/hook');
    }

    public function testAFilterAndAnotherGitStopADeed(): void {
        $this->sh('echo "*.bin filter=lfs" > .gitattributes; echo x > x.bin; echo y >> a.txt');

        self::assertSame('filters', $this->deed(GitDeed::stage('', ['a.txt', 'x.bin']))[0]);
        self::assertSame('done', $this->deed(GitDeed::stage('', ['a.txt']))[0]);
        $this->sh(': > .git/index.lock');
        self::assertSame('busy', $this->deed(GitDeed::stage('', ['a.txt']))[0]);
    }

    public function testRemoteRepositories(): void {
        self::assertSame('done', $this->deed(GitDeed::point('', 'origin', self::URL))[0]);
        $this->sh('git config remote.origin.pushurl git@else.test:o/r.git; git remote add old https://ann:pass@x.test/r.git');
        self::assertSame([['name' => 'old', 'url' => 'https://x.test/r.git', 'usable' => false], ['name' => 'origin', 'url' => self::URL, 'usable' => true]], GitDeed::toldRemotes($this->deed(GitDeed::remotes(''))[1]));
        self::assertSame('done', $this->deed(GitDeed::point('', 'origin', 'https://x.test/n.git'))[0]);
        self::assertSame("https://x.test/n.git\nhttps://x.test/n.git", $this->told('git remote get-url origin; git remote get-url --push origin'), 'no other address to push to is left');
        self::assertSame('done', $this->deed(GitDeed::forget('', 'old'))[0]);
        self::assertSame('origin', $this->told('git remote'));
    }

    public function testCommitsGoThereAndComeBack(): void {
        $this->deed(GitDeed::point('', 'origin', self::URL));
        $head = $this->told('git rev-parse HEAD');

        self::assertSame(['done', ''], $this->net(GitDeed::push('', 'origin', self::URL, 'main', $head)));
        self::assertSame($head, $this->told('git -C ../there.git rev-parse main'));
        self::assertSame('origin/main', $this->told('git rev-parse --abbrev-ref @{u}'), 'the branch follows it now');
        self::assertSame('changed', $this->net(GitDeed::push('', 'origin', 'git@evil.test:o/r.git', 'main', $head))[0], 'another address than was shown');
        self::assertSame('changed', $this->net(GitDeed::push('', 'origin', self::URL, 'main', str_repeat('1', 40)))[0]);

        // someone else pushes
        $this->sh('git clone -q ../there.git ../other && cd ../other && git config user.name y && git config user.email y@y && echo o > o.txt && git add . && git commit -qm other && git tag v1 && git push -q origin main v1');
        self::assertSame(['done', ''], $this->net(GitDeed::fetch('', 'origin', self::URL, false)));
        self::assertSame('0	1', $this->told('git rev-list --left-right --count HEAD...origin/main'));
        self::assertSame('v1', $this->told('git tag'));
        self::assertSame('done', $this->net(GitDeed::fetch('', 'origin', self::URL, true))[0]);
        self::assertSame('o', $this->told('cat o.txt'));
        self::assertSame('nothing', $this->net(GitDeed::fetch('', 'origin', self::URL, true))[0]);

        // what git does not track is not written over, .gitignore or not
        $this->sh('cd ../other && echo theirs > conf && git add -f . && git commit -qm conf && git push -q origin main');
        $this->sh('echo conf >> .git/info/exclude; echo mine > conf');
        self::assertSame('failed', $this->net(GitDeed::fetch('', 'origin', self::URL, true))[0]);
        self::assertSame('mine', $this->told('cat conf'));
        $this->sh('rm conf');
        self::assertSame('done', $this->net(GitDeed::fetch('', 'origin', self::URL, true))[0]);

        // both go on
        $this->sh('cd ../other && echo p > p.txt && git add . && git commit -qm p && git push -q origin main');
        $this->sh('echo q > q.txt && git add . && git commit -qm q');
        self::assertSame('rejected', $this->net(GitDeed::push('', 'origin', self::URL, 'main', $this->told('git rev-parse HEAD')))[0]);
        self::assertSame('diverged', $this->net(GitDeed::fetch('', 'origin', self::URL, true))[0]);
        self::assertSame('', $this->told('ls -d ../tmp.* 2>/dev/null'), 'nothing is left behind');
    }

    /** What a repository says about programs, proxies and addresses is not read by the git that holds the access. */
    public function testTheSettingsOfTheRepositoryDoNotReachTheAccess(): void {
        $this->deed(GitDeed::point('', 'origin', self::URL));
        $this->sh('git config core.sshCommand "touch ../taken;"; git config url.git@evil.test:.insteadOf git@there.test:; git config credential.helper "!touch ../taken;"; git config remote.origin.uploadpack "touch ../taken;";'
            . ' git config core.alternateRefsCommand "touch ../taken;"; mkdir sub; git init -q sub; echo "$(cd sub && (pwd -W 2>/dev/null || pwd))/.git/objects" > .git/objects/info/alternates; git config protocol.ext.allow always; git config filter.x.smudge "touch ../taken"');

        self::assertSame(['done', ''], $this->net(GitDeed::push('', 'origin', self::URL, 'main', $this->told('git rev-parse HEAD'))));
        self::assertSame(['done', ''], $this->net(GitDeed::fetch('', 'origin', self::URL, false)));

        self::assertFileDoesNotExist($this->dir . '/taken');
        self::assertFileExists($this->dir . '/ssh-env', 'it went by the given ssh');
    }

    public function testNames(): void {
        foreach (['https://github.com/o/r.git', 'https://git.x.test:8443/o/r', 'ssh://git@x.test:22/o/r.git', self::URL] as $good) {
            self::assertTrue(GitDeed::url($good), $good);
        }
        foreach (['http://x.test/r', 'https://ann:p@x.test/r', 'https://ann@x.test/r', 'ext::sh -c id', 'file:///etc', '/etc', '../r', '-oProxyCommand=id', 'ssh://-oProxyCommand=id/x', 'git@-oProxy:x', 'git@x.test:-x', "https://x.test/a\nb", 'https://x.test/r?a', 'https://x.test'] as $bad) {
            self::assertFalse(GitDeed::url($bad), $bad);
        }
        self::assertSame(['https://x.test:8443', 'ssh://x.test', 'ssh://x.test'], array_map(GitDeed::origin(...), ['https://X.test:8443/r', 'git@x.test:o/r', 'ssh://git@x.test:22/o']));
        foreach (['main', 'feature/one-two', 'ветка'] as $good) {
            self::assertTrue(GitDeed::branch($good), $good);
        }
        foreach (['-x', 'a..b', 'a b', '/a', 'a/', 'a.lock', '.a', 'a/.b', '@', 'HEAD', 'a:b', '+a^', 'a@{1', '', 'a//b'] as $bad) {
            self::assertFalse(GitDeed::branch($bad), $bad);
        }
        self::assertSame([true, false, false, false], array_map(GitDeed::name(...), ['origin', '-x', 'a/b', 'a..b']));
    }
}
