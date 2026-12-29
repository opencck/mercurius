<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\FileExplorer;
use OpenCCK\App\Api\SourceEdits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Sandbox\Workspace;
use OpenCCK\Test\Support\FakeSandbox;
use Psr\Log\NullLogger;

/**
 * 1 owns project 5, 2 writes in it, 3 only reads it.
 *
 * spec: brief/client-app.md#правка-файлов
 */
final class SourceEditsTest extends AsyncTestCase {
    private const SOURCE = 'sandbox:project:5';
    private FakeSandbox $sandbox;
    private SourceEdits $edits;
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
            static fn(Member $m, string $context): bool => $context === 'project:5',
            static fn(Member $m, string $context): bool => $m->id === 1,
            fn(string $context): array => [$this->holder, $limits],
            new NullLogger(),
        );
        $this->edits = new SourceEdits($explorer, $this->sandbox, static fn(Member $m, string $context): bool => $context === 'project:5' && $m->id < 3, function (string $source, string $context): void {
            $this->changed[] = $context;
        }, new NullLogger());
    }

    /** @param positive-int $id */
    private static function member(int $id): Member {
        return new Member($id, MemberType::Human, Role::user(), null);
    }

    private function refusal(callable $call): string {
        try {
            $call();
        } catch (AppChatError $e) {
            return $e->reason;
        }
        self::fail('No refusal');
    }

    private function ends(int $code): void {
        $this->sandbox->outcomes[] = new CommandOutcome($code, '', '', false, false, 1);
    }

    public function testATextGoesToATemporaryFileAndThenToItsPlace(): void {
        $sum = hash('sha256', 'old');
        $this->ends(0);
        self::assertSame(['state' => 'done', 'sha256' => hash('sha256', "new\n")], $this->edits->write(self::member(2), self::SOURCE, 'src/a.txt', "new\n", $sum, false, new NullCancellation()));
        self::assertMatchesRegularExpression('/^put ' . $this->holder . ' \.cache\/mercurius-edit-[0-9a-f]{16} 4$/D', $this->sandbox->calls[0]);
        self::assertStringContainsString($sum, $this->sandbox->calls[1]);
        self::assertStringNotContainsString("new\n", $this->sandbox->calls[1], 'the text is no part of a command');
        self::assertSame(['project:5'], $this->changed);

        $this->ends(9);
        self::assertSame(['state' => 'changed'], $this->edits->write(self::member(2), self::SOURCE, 'src/a.txt', 'x', $sum, false, new NullCancellation()));
        self::assertCount(1, $this->changed, 'nothing changed, so nothing is told');
    }

    public function testWhoOnlyReadsChangesNothing(): void {
        $no = new NullCancellation();
        foreach ([
            fn(): array => $this->edits->write(self::member(3), self::SOURCE, 'a', 'x', '', false, $no),
            fn(): array => $this->edits->folder(self::member(3), self::SOURCE, 'a', $no),
            fn(): array => $this->edits->move(self::member(3), self::SOURCE, 'a', 'b', false, $no),
            fn(): array => $this->edits->drop(self::member(3), self::SOURCE, 'a', true, true, $no),
        ] as $call) {
            self::assertSame('forbidden', $this->refusal($call));
        }
        self::assertSame('not_found', $this->refusal(fn() => $this->edits->folder(self::member(1), 'sandbox:project:6', 'a', $no)));
        self::assertSame('forbidden', $this->refusal(fn() => $this->edits->drop(self::member(1), self::SOURCE, 'a', false, true, $no)), 'without a consent');
        self::assertSame([], $this->sandbox->calls);
        self::assertTrue($this->edits->may(self::member(2), self::SOURCE, 'project:5'));
        self::assertFalse($this->edits->may(self::member(3), self::SOURCE, 'project:5'));
    }

    /** @return array<string, array{string}> */
    public static function pathsOfGit(): array {
        $out = [];
        foreach (['', '.', '..', 'a/../b', '/a', '.git', '.git/hooks/pre-commit', 'sub/.GIT/config', '.git ', '.git./x', ".git\u{200c}/x", 'git~1/x', 'GI7E29~1', '.git::$INDEX_ALLOCATION/x'] as $path) {
            $out['«' . $path . '»'] = [$path];
        }
        return $out;
    }

    /** @dataProvider pathsOfGit */
    public function testNothingOfGitIsEditedByItsPath(string $path): void {
        $no = new NullCancellation();
        foreach ([
            fn(): array => $this->edits->write(self::member(1), self::SOURCE, $path, 'x', '', true, $no),
            fn(): array => $this->edits->folder(self::member(1), self::SOURCE, $path, $no),
            fn(): array => $this->edits->move(self::member(1), self::SOURCE, $path, 'b', true, $no),
            fn(): array => $this->edits->move(self::member(1), self::SOURCE, 'b', $path, true, $no),
            fn(): array => $this->edits->drop(self::member(1), self::SOURCE, $path, true, true, $no),
        ] as $call) {
            self::assertSame('path', $this->refusal($call));
        }
        self::assertSame([], $this->sandbox->calls);
    }

    public function testAPlaceOfSecretsIsOfItsKeeperAfterAQuestion(): void {
        $no = new NullCancellation();
        self::assertSame(['state' => 'asks'], $this->edits->write(self::member(1), self::SOURCE, '.env', 'A=1', '', false, $no));
        self::assertSame(['state' => 'asks'], $this->edits->move(self::member(1), self::SOURCE, '.env', 'shown.txt', false, $no));
        self::assertSame(['state' => 'asks'], $this->edits->move(self::member(1), self::SOURCE, 'a', '.env', false, $no));
        self::assertSame([], $this->sandbox->calls);
        self::assertSame('forbidden', $this->refusal(fn() => $this->edits->write(self::member(2), self::SOURCE, '.env', 'A=1', '', true, $no)));
        self::assertSame('forbidden', $this->refusal(fn() => $this->edits->move(self::member(2), self::SOURCE, '.env', 'shown.txt', true, $no)));
        self::assertSame('forbidden', $this->refusal(fn() => $this->edits->drop(self::member(2), self::SOURCE, '.env', true, true, $no)));
        $this->ends(0);
        self::assertSame('done', $this->edits->write(self::member(1), self::SOURCE, '.env', 'A=1', '', true, $no)['state']);
    }

    public function testWhatIsNoTextIsNotWritten(): void {
        foreach (["a\0b", "\xff", str_repeat('x', SourceEdits::TEXT_MAX + 1)] as $text) {
            self::assertSame('limit', $this->refusal(fn() => $this->edits->write(self::member(1), self::SOURCE, 'a', $text, '', false, new NullCancellation())));
        }
        self::assertSame('limit', $this->refusal(fn() => $this->edits->write(self::member(1), self::SOURCE, 'a', 'x', 'nope', false, new NullCancellation())));
    }

    public function testAnUnkeptDeletionIsSaidAndASandboxThatIsAwayIsARefusal(): void {
        $no = new NullCancellation();
        $this->ends(8);
        self::assertSame(['state' => 'unkept'], $this->edits->drop(self::member(2), self::SOURCE, 'a', true, false, $no));
        $this->ends(6);
        self::assertSame(['state' => 'repository'], $this->edits->drop(self::member(2), self::SOURCE, 'a', true, true, $no));
        self::assertSame([], $this->changed);
        $this->sandbox->failure = 'away';
        self::assertSame('folder', $this->refusal(fn() => $this->edits->folder(self::member(2), self::SOURCE, 'a', $no)));
    }
}
