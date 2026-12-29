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

    public function testAHostileRepositoryStartsNothingAndLeadsNowhere(): void {
        $this->made();
        $this->sh(7, "git config filter.x.clean 'touch PWNED; cat' && git config diff.x.textconv 'touch PWNED; cat' && git config diff.x.command 'touch PWNED' && git config core.fsmonitor 'touch PWNED' && git config core.pager 'touch PWNED'"
            . " && printf '* filter=x diff=x\n' > .gitattributes && ln -s web/api link && mkdir out && printf 'gitdir: /etc\n' > out/.git && mkdir tree && git -C tree init -q && git -C tree config core.worktree /");

        foreach ([GitReading::repos(), GitReading::status(''), GitReading::diff('', 'a.txt', 'index'), GitReading::diff('', 'a.txt', 'head'), GitReading::file('', 'a.txt', 'HEAD')] as $command) {
            $this->look($command);
        }
        self::assertSame("no\n", $this->sh(7, '[ -e PWNED ] && echo yes || echo no')->stdout);
        foreach (['link', 'out', 'tree'] as $repo) {
            self::assertSame(3, $this->look(GitReading::status($repo))['exitCode'], $repo);
        }
    }
}
