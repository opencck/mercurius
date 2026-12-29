<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\FileExplorer;
use OpenCCK\App\Api\SourceShell;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeSandbox;
use Psr\Log\AbstractLogger;

use function Amp\ByteStream\buffer;

/**
 * spec: brief/client-app.md#права-обозревателя
 * spec: brief/client-app.md#места-секретов-в-обозревателе
 */
final class FileExplorerTest extends AsyncTestCase {
    private const SOURCE = 'sandbox:project:5';
    private FakeSandbox $sandbox;
    private FileExplorer $explorer;
    /** @var list<string> contexts members see and keep, `<member> <context>` */
    private array $sees = ['1 project:5', '2 project:5', '2 member:2'];
    /** @var list<string> */
    private array $keeps = ['1 project:5', '2 member:2'];
    /** @var \ArrayObject<int, string> */
    private \ArrayObject $log;

    protected function setUp(): void {
        parent::setUp();
        $this->sandbox = new FakeSandbox();
        $this->log = new \ArrayObject();
        $log = $this->log;
        $this->explorer = new FileExplorer(
            $this->sandbox,
            fn(Member $m, string $context): bool => in_array($m->id . ' ' . $context, $this->sees, true),
            fn(Member $m, string $context): bool => in_array($m->id . ' ' . $context, $this->keeps, true),
            static fn(string $context): ?array => $context === 'project:5' ? [-900, new SandboxLimits(100, 10, 5, 1000, 1)] : null,
            new class($log) extends AbstractLogger {
                /** @param \ArrayObject<int, string> $log */
                public function __construct(private readonly \ArrayObject $log) {}

                /** @param mixed $level */
                public function log($level, string|\Stringable $message, array $context = []): void {
                    $this->log->append((string) $message . ' ' . json_encode($context, JSON_THROW_ON_ERROR));
                }
            },
        );
    }

    private static function member(int $id, MemberStatus $status = MemberStatus::Active): Member {
        return new Member(max(1, $id), MemberType::Human, Role::user(), null, status: $status);
    }

    private function sees(string $out, bool $cut = false): void {
        $this->sandbox->seen[] = ['exitCode' => 0, 'out' => $out, 'cut' => $cut, 'timedOut' => false];
    }

    private function refusal(callable $call): string {
        try {
            $call();
        } catch (AppChatError $e) {
            return $e->reason;
        }
        self::fail('No refusal');
    }

    public function testSourcesOfAContext(): void {
        self::assertSame([['id' => self::SOURCE, 'kind' => 'sandbox', 'online' => true]], $this->explorer->sources(self::member(2), 'project:5'));
        self::assertSame([], $this->explorer->sources(self::member(2), 'member:2'), 'no folder — no source');
        foreach (['project:6', 'member:1', 'global', "project:5\n", ''] as $context) {
            self::assertSame('not_found', $this->refusal(fn() => $this->explorer->sources(self::member(2), $context)), $context);
        }
        self::assertSame('not_found', $this->refusal(fn() => $this->explorer->sources(self::member(2, MemberStatus::Pending), 'project:5')));
    }

    public function testFoldersAreGivenByTheOrderAsked(): void {
        $this->sees("r\0d\tsrc\t0\t100.5\0f\t.env\t3\t7.0\0l\tto\t1\t7.0\0f\ta\tb\t1\t7.0\0f\tbad\\name\t1\t7.0\0n9\0gsrc\0\0" . "x\0");

        $folders = $this->explorer->list(self::member(2), self::SOURCE, ['', 'none', 'late'], new NullCancellation());

        self::assertSame([
            ['path' => '', 'state' => 'ready', 'repo' => true, 'more' => 6, 'items' => [
                ['name' => 'src', 'kind' => 'folder', 'size' => 0, 'modified' => 100, 'repo' => true],
                ['name' => '.env', 'kind' => 'file', 'size' => 3, 'modified' => 7, 'secret' => true],
                ['name' => 'to', 'kind' => 'link', 'size' => 1, 'modified' => 7],
            ]],
            ['path' => 'none', 'state' => 'failed'],
            ['path' => 'late', 'state' => 'later'],
        ], $folders);
        self::assertSame(-900, $this->sandbox->looks[0][0]);
    }

    public function testAPathOutOfTheSourceNeverReachesTheSandbox(): void {
        foreach (['../x', '/etc', 'a/../b', 'a//b', "a\nb", 'a\\b', str_repeat('a/', 16) . 'a', str_repeat('a', 1025)] as $path) {
            self::assertSame('path', $this->refusal(fn() => $this->explorer->list(self::member(2), self::SOURCE, [$path], new NullCancellation())), $path);
            self::assertSame('path', $this->refusal(fn() => $this->explorer->about(self::member(2), self::SOURCE, $path, false, new NullCancellation())), $path);
        }
        self::assertSame('path', $this->refusal(fn() => $this->explorer->list(self::member(2), self::SOURCE, array_fill(0, 17, 'a'), new NullCancellation())));
        self::assertSame('path', $this->refusal(fn() => $this->explorer->list(self::member(2), self::SOURCE, [], new NullCancellation())));
        self::assertSame('not_found', $this->refusal(fn() => $this->explorer->list(self::member(3), self::SOURCE, ['a'], new NullCancellation())));
        self::assertSame('not_found', $this->refusal(fn() => $this->explorer->list(self::member(2), 'machine:1:project:5', ['a'], new NullCancellation())));
        self::assertSame([], $this->sandbox->looks);
    }

    public function testWhatDoesNotFitTheAnswerIsForLater(): void {
        $row = '';
        for ($i = 0; $i < 1000; $i++) {
            $row .= sprintf("f\t%s%04d\t1\t7.0\0", str_repeat('n', 240), $i);
        }
        $this->sees(str_repeat("d\0" . $row . "n1000\0\0", 4));

        $folders = $this->explorer->list(self::member(2), self::SOURCE, ['a', 'b', 'c', 'd'], new NullCancellation());

        self::assertSame(['ready', 'ready', 'later', 'later'], array_column($folders, 'state'));
        self::assertLessThan(\Mercurius\Device\LinkParams::MAX_TEXT, strlen((string) json_encode($folders)));
    }

    public function testAFileIsTextOrNot(): void {
        $kind = function (string $head, int $size): string {
            $this->sees("a.txt\0" . $size . " 7\n" . $head);
            return $this->explorer->about(self::member(2), self::SOURCE, 'a.txt', false, new NullCancellation())['kind'];
        };
        self::assertSame('text', $kind("one\ntwo", 7));
        self::assertSame('text', $kind('', 0));
        self::assertSame('binary', $kind("a\0b", 3));
        self::assertSame('binary', $kind("\xff\xfe", 2));
        self::assertSame('text', $kind(substr('приве', 0, 9), 10), 'the last character is cut by the bound of the beginning');
        self::assertSame('binary', $kind(substr('приве', 0, 9), 9), 'the file itself ends so');
        $this->sees('');
        self::assertSame('file', $this->refusal(fn() => $this->explorer->about(self::member(2), self::SOURCE, 'none', false, new NullCancellation())));
    }

    public function testASecretWaitsForTheWordOfItsKeeper(): void {
        // an ordinary name that leads to a key
        $about = function (int $member, bool $consent): array {
            $this->sees(".ssh/id_rsa\0" . "4 7\nkey\n");
            return $this->explorer->about(self::member(max(1, $member)), self::SOURCE, 'notes.txt', $consent, new NullCancellation());
        };

        self::assertSame('forbidden', $this->refusal(fn() => $about(2, true)));
        self::assertSame(['path' => 'notes.txt', 'size' => 4, 'modified' => 7, 'kind' => 'unknown', 'secret' => true, 'consent' => true, 'file' => null], $about(1, false));
        self::assertStringNotContainsString('secret file read', implode("\n", $this->log->getArrayCopy()));
        self::assertSame('.ssh/id_rsa', $about(1, true)['file']);
        self::assertStringContainsString('App secret file read {"member":1', implode("\n", $this->log->getArrayCopy()));
    }

    public function testTheContentGoesByTheRightsOfNow(): void {
        $this->sandbox->files[-900] = ['a.txt' => 'text', '.env' => 'KEY=1'];
        $open = fn(int $member, string $path): ?array => $this->explorer->open(self::member(max(1, $member)), self::SOURCE, $path, new NullCancellation());

        $opened = $open(2, 'a.txt');
        self::assertNotNull($opened);
        self::assertSame(['text', 4, 'a.txt'], [buffer($opened[0]), $opened[1], $opened[2]]);
        self::assertNull($open(2, '.env'));
        self::assertNotNull($open(1, '.env'));
        self::assertNull($open(2, 'none'));
        $this->sees = [];
        self::assertNull($open(2, 'a.txt'));
    }

    public function testNamesAreFound(): void {
        $this->sees("f\ta/main.php\0f\t.env.local\0f\tbad\nname\0\0" . '124');

        self::assertSame(
            ['items' => [['path' => 'a/main.php', 'kind' => 'file'], ['path' => '.env.local', 'kind' => 'file', 'secret' => true]], 'more' => true],
            $this->explorer->find(self::member(2), self::SOURCE, ' ma*n ', new NullCancellation()),
        );
        self::assertStringContainsString("-iname '*ma\\*n*'", $this->sandbox->looks[0][1]);
        self::assertSame('path', $this->refusal(fn() => $this->explorer->find(self::member(2), self::SOURCE, " \t", new NullCancellation())));
    }

    public function testAWordOfTheShellStaysOneWord(): void {
        self::assertSame("'a'\\''; rm -rf \$HOME `id` \\'", SourceShell::word("a'; rm -rf \$HOME `id` \\"));
    }

    public function testSecretsByName(): void {
        foreach (['.env', 'a/.env.local', '.env.production', '.ssh/config', 'k.PEM', '.git-credentials'] as $path) {
            self::assertTrue(FileExplorer::secret($path), $path);
        }
        foreach (['.env.example', '.env.dist', 'env.php', 'src/key.ts', 'README.md'] as $path) {
            self::assertFalse(FileExplorer::secret($path), $path);
        }
    }

    public function testAChangeIsSeenInTheFoldersAround(): void {
        self::assertSame(['project:3', 'member:7', 'global'], FileExplorer::contextsOf(\OpenCCK\Sandbox\Workspace::projectHolder(3, 7)));
        self::assertSame(['member:7', 'global'], FileExplorer::contextsOf(7));
        self::assertSame(['global'], FileExplorer::contextsOf(0));
    }
}
