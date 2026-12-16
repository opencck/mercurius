<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Agent\Step\FileChange;
use OpenCCK\App\Agent\Step\StepDetail;
use OpenCCK\App\Api\AppSteps;
use OpenCCK\App\Service\DiffCommands;
use OpenCCK\App\Service\RunLinks;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryAppChatRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\InMemoryRunStepRepository;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/**
 * spec: brief/channels.md#команда-diff
 */
final class DiffCommandsTest extends TestCase {
    private InMemoryRunStepRepository $kept;
    private FakeMessenger $messenger;
    private DiffCommands $commands;

    protected function setUp(): void {
        $this->kept = new InMemoryRunStepRepository();
        $this->messenger = new FakeMessenger(maxLength: 400);
        $steps = new AppSteps($this->kept, new InMemoryAppChatRepository(), new InMemoryProjectRepository());
        $steps->useRuns(static fn(int $run): int => 5, static fn(): bool => false);
        $this->commands = new DiffCommands($this->kept, $steps, $this->messenger, new RunLinks(null, 'https://a.example'));
    }

    /** @param positive-int $member */
    private function ask(string $argument, string $chat = '42', int $member = 5): string {
        $private = !str_starts_with($chat, '-');
        $this->commands->handle(new Member($member, MemberType::Human, Role::user(), null, MemberStatus::Active), new IncomingMessage('telegram', $chat, '42', null, 'Ann', '/diff', '1', null, $private, new \DateTimeImmutable(), 'u1'), $argument);
        return array_slice($this->messenger->log, -1)[0][2] ?? '';
    }

    private function changed(int $run, string $chat, string $path, string $before, string $after): void {
        $detail = StepDetail::files('member:5', FileChange::of($path, $before, $after));
        $this->kept->add($run, 'c', $chat, '', false, ['tool' => 'write_file', 'kind' => 'edit'], $detail->scope, $detail->toArray());
    }

    public function testItListsTheFilesOfTheLastRunThatChangedSome(): void {
        self::assertSame(t('diff.none'), $this->ask(''));
        $this->changed(7, 'telegram:42', 'src/a.ts', 'x', 'y');
        $this->changed(7, 'telegram:42', 'src/b.ts', '', 'z');
        $this->kept->add(8, 'c', 'telegram:42', '', false, ['tool' => 'read_file'], null, null);
        $list = $this->ask('');
        self::assertStringContainsString('1. [a.ts](https://a.example/?run=7&step=1) +1 −1', $list);
        self::assertStringContainsString('2. [b.ts](https://a.example/?run=7&step=2) +1 −0', $list);
    }

    public function testADifferenceIsShownInAPrivateChatOnly(): void {
        $this->changed(7, 'telegram:42', 'src/a.ts', "one\ntwo", "one\n2");
        $shown = $this->ask('1');
        self::assertStringContainsString("```diff\n@@ -1 +1 @@\n one\n-two\n+2\n```", $shown);
        self::assertSame($shown, $this->ask(' A.TS '), 'by its name too');
        self::assertSame(t('diff.no_file'), $this->ask('9'));
        self::assertSame(t('diff.none'), $this->ask('1', member: 6), 'the run of another');

        $this->changed(9, 'telegram:-100500', 'src/secret-plan.md', 'x', 'the plan');
        foreach (['', '1', 'secret-plan.md'] as $argument) {
            $line = $this->ask($argument, '-100500');
            self::assertStringNotContainsString('plan', $line, 'no name and no content in a group');
            self::assertStringContainsString('https://a.example/?run=9', $line);
        }
    }

    public function testEachPieceOfADifferenceSaysWhereItIs(): void {
        $before = range(1, 30);
        $after = $before;
        $after[1] = 'two';
        $after[24] = 'x';
        $this->changed(7, 'telegram:42', 'a.txt', implode("\n", $before), implode("\n", $after));
        self::assertSame(['@@ -1 +1 @@', '@@ -22 +22 @@'], array_values(array_filter(explode("\n", $this->ask('1')), static fn(string $l): bool => str_starts_with($l, '@@'))));
    }

    public function testALongOneOrOneWithAFenceGoesAsAFile(): void {
        $this->changed(7, 'telegram:42', 'a.md', 'x', "```\ncode\n```");
        $this->changed(7, 'telegram:42', 'b.md', 'x', implode("\n", range(1, 300)));
        $this->changed(7, 'telegram:42', '.env', 'A=1', 'A=2');
        $this->ask('1');
        $this->ask('2');
        self::assertSame(['a.md.diff', 'b.md.diff'], array_column($this->messenger->files, 1));
        // 400 characters of ASCII is the limit here: 450 do not fit, however they are counted
        $this->changed(7, 'telegram:42', 'c.md', 'x', rtrim(str_repeat('word ', 90)));
        $this->ask('4');
        self::assertSame('c.md.diff', $this->messenger->files[2][1] ?? null);
        self::assertSame(t('diff.hidden'), $this->ask('3'), 'the content of a place of secrets is kept nowhere');
    }
}
