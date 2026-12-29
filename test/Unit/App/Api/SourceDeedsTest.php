<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Sandbox\FolderGit;
use OpenCCK\App\Agent\Sandbox\GitDeed;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\FileExplorer;
use OpenCCK\App\Api\SourceDeeds;
use OpenCCK\App\Api\SourceGit;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Ssh\SshKey;
use OpenCCK\Sandbox\Workspace;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryGitPersonRepository;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\InMemorySshKeyRepository;
use Psr\Log\NullLogger;

/**
 * 1 owns project 5, 2 writes in it, 3 only reads it.
 *
 * spec: brief/client-app.md#действия-git-и-удалённые-репозитории
 */
final class SourceDeedsTest extends AsyncTestCase {
    private const SOURCE = 'sandbox:project:5';
    private const URL = 'https://git.test/o/r.git';
    private const STAGED = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';
    private const HEAD = '1111111111111111111111111111111111111111';
    private FakeSandbox $sandbox;
    private SourceDeeds $deeds;
    private Vault $vault;
    private InMemorySshKeyRepository $keys;
    private int $holder;
    /** @var list<string> */
    private array $changed = [];

    protected function setUp(): void {
        parent::setUp();
        $this->sandbox = new FakeSandbox();
        $this->holder = Workspace::projectHolder(5, 1);
        $limits = new SandboxLimits(100, 10, 5, 1000, 1);
        $explorer = new FileExplorer(
            $this->sandbox,
            static fn(Member $m, string $context): bool => $context === 'project:5' || $context === 'member:' . $m->id || ($context === 'global' && $m->id === 1),
            static fn(Member $m, string $context): bool => $m->id === 1 || $context === 'member:' . $m->id,
            fn(string $context): array => [$context === 'project:5' ? $this->holder : 2, $limits],
            new NullLogger(),
        );
        $may = static fn(Member $m, string $context): bool => ($context === 'project:5' && $m->id < 3) || $context === 'member:' . $m->id;
        $this->vault = new Vault(new InMemorySecretRepository(), random_bytes(32));
        $this->keys = new InMemorySshKeyRepository();
        $this->deeds = new SourceDeeds(
            $explorer,
            new SourceGit($explorer, new FolderGit($this->sandbox), $may, new NullLogger()),
            $this->sandbox,
            $this->vault,
            $this->keys,
            new InMemoryGitPersonRepository(),
            $may,
            function (string $source, string $context): void {
                $this->changed[] = $context;
            },
            new NullLogger(),
        );
    }

    /** @param positive-int $id */
    private static function member(int $id): Member {
        return new Member($id, MemberType::Human, Role::user(), null);
    }

    /** What the state of the repository is when a deed asks. */
    private function state(): void {
        $h = str_repeat('0', 40);
        $row = static fn(string $xy, string $path): string => "1 $xy N... 100644 100644 100644 $h $h $path\0";
        $this->sandbox->seen[] = ['exitCode' => 0, 'out' => "\0# branch.oid " . self::HEAD . "\0# branch.head main\0"
            . $row('.M', 'a.txt') . $row('M.', 'src/b.txt') . $row('.M', 'src/c.txt') . $row('.M', '.env') . "2 R. N... 100644 100644 100644 $h $h R100 new.txt\0old.txt\0? src/d.txt\0? inner/\0end0\0", 'cut' => false, 'timedOut' => false];
    }

    private function refusal(callable $call): string {
        try {
            $call();
        } catch (AppChatError $e) {
            return $e->reason;
        }
        self::fail('No refusal');
    }

    private function call(int $at): string {
        return array_slice($this->sandbox->calls, $at, 1)[0] ?? '';
    }

    /** The files the last command was given. */
    private function files(): string {
        self::assertSame(1, preg_match('/^f=\((.*)\)$/m', $this->call(-1), $m));
        return $m[1] ?? '';
    }

    public function testEverythingAndAFolderLeaveThePlacesOfSecretsOut(): void {
        $no = new NullCancellation();
        $this->state();
        self::assertSame(['state' => 'done', 'text' => '', 'skipped' => ['.env']], $this->deeds->index(self::member(2), self::SOURCE, '', true, null, true, $no));
        self::assertSame("'a.txt' 'src/c.txt' 'src/d.txt'", $this->files());
        self::assertStringStartsWith('exec ' . $this->holder . ' ', $this->sandbox->calls[1]);
        self::assertSame(['project:5'], $this->changed);

        $this->state();
        $this->deeds->index(self::member(2), self::SOURCE, '', true, ['src'], false, $no);
        self::assertSame("'src/c.txt' 'src/d.txt'", $this->files());

        $this->state();
        $this->deeds->index(self::member(2), self::SOURCE, '', false, null, false, $no);
        self::assertSame("'src/b.txt' 'new.txt' 'old.txt'", $this->files(), 'both names of a renamed file leave the index');
    }

    public function testAPlaceOfSecretsIsAskedForByItsNameByTheKeeper(): void {
        $no = new NullCancellation();
        $this->state();
        self::assertSame('asks', $this->deeds->index(self::member(1), self::SOURCE, '', true, ['.env'], false, $no)['state']);
        self::assertCount(1, $this->sandbox->calls, 'only the state was read');
        $this->state();
        self::assertSame('done', $this->deeds->index(self::member(1), self::SOURCE, '', true, ['.env'], true, $no)['state']);
        $this->state();
        self::assertSame('forbidden', $this->refusal(fn() => $this->deeds->index(self::member(2), self::SOURCE, '', true, ['.env'], true, $no)));
    }

    public function testWhoMayNotChangeTheFolderDoesNothing(): void {
        $no = new NullCancellation();
        $reader = self::member(3);
        foreach ([
            fn(): array => $this->deeds->index($reader, self::SOURCE, '', true, null, true, $no),
            fn(): array => $this->deeds->restore($reader, self::SOURCE, '', ['a.txt'], true, true, $no),
            fn(): array => $this->deeds->commit($reader, self::SOURCE, '', 'x', self::HEAD, 'main', self::STAGED, true, $no),
            fn(): array => $this->deeds->remotes($reader, self::SOURCE, '', $no),
            fn(): array => $this->deeds->setRemote($reader, self::SOURCE, '', 'origin', self::URL, $no),
            fn(): array => $this->deeds->accesses($reader, self::SOURCE),
            fn(): array => $this->deeds->net($reader, self::SOURCE, '', 'fetch', 'origin', self::URL, '', '', false, $no),
            fn(): array => $this->deeds->index(self::member(1), 'sandbox:global', '', true, null, true, $no),
            // what cannot be undone waits for a yes
            fn(): array => $this->deeds->restore(self::member(1), self::SOURCE, '', ['a.txt'], true, false, $no),
            fn(): array => $this->deeds->commit(self::member(1), self::SOURCE, '', 'x', self::HEAD, 'main', self::STAGED, false, $no),
            fn(): array => $this->deeds->dropRemote(self::member(1), self::SOURCE, '', 'origin', false, $no),
            fn(): array => $this->deeds->net(self::member(1), self::SOURCE, '', 'push', 'origin', self::URL, 'main', self::HEAD, false, $no),
        ] as $i => $call) {
            self::assertSame('forbidden', $this->refusal($call), (string) $i);
        }
        self::assertSame('not_found', $this->refusal(fn() => $this->deeds->index(self::member(2), 'sandbox:member:1', '', true, null, true, $no)));
        self::assertSame([], $this->sandbox->calls);
    }

    public function testARestoreKeepsWhatIsThereFirstAndNeverTouchesNewFiles(): void {
        $this->state();
        self::assertSame('done', $this->deeds->restore(self::member(2), self::SOURCE, '', ['src'], false, true, new NullCancellation())['state']);
        self::assertSame("'src/c.txt'", $this->files());
        $command = $this->call(1);
        self::assertLessThan(strpos($command, 'ch restore --worktree'), strpos($command, "snap 'before restore in the app' >/dev/null || exit 8"));
        $this->state();
        self::assertSame('nothing', $this->deeds->restore(self::member(2), self::SOURCE, '', ['src/d.txt'], true, true, new NullCancellation())['state']);
    }

    public function testACommitNeedsANameOfItsPerson(): void {
        $no = new NullCancellation();
        self::assertSame('author', $this->deeds->commit(self::member(2), self::SOURCE, '', 'x', self::HEAD, 'main', self::STAGED, true, $no)['state']);
        self::assertSame([], $this->sandbox->calls);
        self::assertSame('title', $this->refusal(fn() => $this->deeds->setAuthor(self::member(2), 'Ann', 'not a mail')));
        self::assertSame('title', $this->refusal(fn() => $this->deeds->setAuthor(self::member(2), 'Ann <x>', 'ann@x.test')));
        self::assertSame(['name' => 'Ann', 'mail' => 'ann@x.test'], $this->deeds->setAuthor(self::member(2), ' Ann ', 'ann@x.test'));
        self::assertSame(['name' => '', 'mail' => ''], $this->deeds->author(self::member(1)), 'each has their own');

        self::assertSame('done', $this->deeds->commit(self::member(2), self::SOURCE, 'web', 'x', self::HEAD, 'main', self::STAGED, true, $no)['state']);
        self::assertStringContainsString("GIT_AUTHOR_NAME='Ann' GIT_AUTHOR_EMAIL='ann@x.test' GIT_COMMITTER_NAME='Ann'", $this->call(0));
        self::assertSame('title', $this->refusal(fn() => $this->deeds->commit(self::member(2), self::SOURCE, '', " \n", self::HEAD, 'main', self::STAGED, true, $no)));
    }

    public function testATokenGoesOnlyToItsAddressAndIsNeverTold(): void {
        $no = new NullCancellation();
        $m = self::member(2);
        $this->vault->put('git', 'token', 'tok-abcdefgh', $m);
        $this->vault->put('theirs', 'token', 'tok-other', self::member(3));
        $this->vault->put('setting.KEY', 'token', 'tok-setting', $m);
        self::assertSame(['secrets' => ['git'], 'keys' => []], $this->deeds->accesses($m, self::SOURCE));
        foreach (['theirs', 'setting.KEY', 'none'] as $name) {
            self::assertSame('not_found', $this->refusal(fn() => $this->deeds->setAccess($m, self::SOURCE, self::URL, 'secret', $name, '')), $name);
        }
        self::assertSame('not_found', $this->refusal(fn() => $this->deeds->setAccess($m, self::SOURCE, 'git@git.test:o/r', 'secret', 'git', '')), 'a token has no use there');
        $this->deeds->setAccess($m, self::SOURCE, self::URL, 'secret', 'git', '');

        $basic = base64_encode('x-access-token:tok-abcdefgh');
        $this->sandbox->outcome = new CommandOutcome(1, "fatal: tok-abcdefgh $basic no", '', false, false, 1);
        $told = $this->deeds->net($m, self::SOURCE, '', 'push', 'origin', self::URL, 'main', self::HEAD, true, $no);
        self::assertSame([GitDeed::AUTH => $basic, GitDeed::AUTH_FOR => 'https://git.test'], $this->sandbox->env);
        self::assertSame('failed', $told['state']);
        self::assertStringNotContainsString('tok-abcdefgh', $told['text']);
        self::assertStringNotContainsString($basic, $told['text']);
        self::assertStringNotContainsString($basic, implode("\n", $this->sandbox->calls));

        $this->deeds->net($m, self::SOURCE, '', 'fetch', 'origin', 'https://else.test/r.git', '', '', false, $no);
        self::assertSame([], $this->sandbox->env, 'another address gets nothing');
        $this->deeds->net(self::member(1), self::SOURCE, '', 'fetch', 'origin', self::URL, '', '', false, $no);
        self::assertSame([], $this->sandbox->env, 'nor does another member');
        $this->vault->remove('git', $m);
        self::assertSame('access', $this->deeds->net($m, self::SOURCE, '', 'fetch', 'origin', self::URL, '', '', false, $no)['state']);
    }

    public function testAKeyIsOfTheFolder(): void {
        $m = self::member(2);
        $this->keys->save(new SshKey(2, 'mine', 'SHA256:m', 'ssh-ed25519 M'));
        $this->keys->save(new SshKey($this->holder, 'deploy', 'SHA256:d', 'ssh-ed25519 D'));
        self::assertSame(['deploy'], $this->deeds->accesses($m, self::SOURCE)['keys']);
        self::assertSame('not_found', $this->refusal(fn() => $this->deeds->setAccess($m, self::SOURCE, 'git@git.test:o/r', 'key', 'mine', '')));
        $this->deeds->setAccess($m, self::SOURCE, 'git@git.test:o/r', 'key', 'deploy', '');
        $this->deeds->net($m, self::SOURCE, '', 'fetch', 'origin', 'git@git.test:o/r', '', '', false, new NullCancellation());
        self::assertStringContainsString('-i "$HOME/.ssh/deploy"', $this->sandbox->env[GitDeed::SSH] ?? '');

        $this->sandbox->outcome = new CommandOutcome(0, "origin\0git@git.test:o/r\0odd\0https://a:b@x.test/r\0", '', false, false, 1);
        self::assertSame(['items' => [
            ['name' => 'origin', 'url' => 'git@git.test:o/r', 'usable' => true, 'origin' => 'ssh://git.test', 'access' => ['kind' => 'key', 'name' => 'deploy', 'user' => '']],
            ['name' => 'odd', 'url' => 'https://x.test/r', 'usable' => false, 'origin' => '', 'access' => null],
        ], 'own' => false], $this->deeds->remotes($m, self::SOURCE, '', new NullCancellation()));
    }

    public function testNamesAndAddressesAreChecked(): void {
        $no = new NullCancellation();
        $m = self::member(1);
        foreach ([
            fn(): array => $this->deeds->setRemote($m, self::SOURCE, '', '--x', self::URL, $no),
            fn(): array => $this->deeds->setRemote($m, self::SOURCE, '', 'origin', 'ext::sh', $no),
            fn(): array => $this->deeds->setRemote($m, self::SOURCE, '../x', 'origin', self::URL, $no),
            fn(): array => $this->deeds->net($m, self::SOURCE, '', 'push', 'origin', self::URL, '-f', self::HEAD, true, $no),
            fn(): array => $this->deeds->net($m, self::SOURCE, '', 'push', 'origin', self::URL, 'main', 'HEAD', true, $no),
            fn(): array => $this->deeds->index($m, self::SOURCE, '', true, ['../x'], true, $no),
        ] as $i => $call) {
            self::assertSame('path', $this->refusal($call), (string) $i);
        }
        self::assertSame([], $this->sandbox->calls);
    }
}
