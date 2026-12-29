<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Sandbox;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ToolCall;
use OpenCCK\App\Agent\Sandbox\Checkpoints;
use OpenCCK\App\Agent\Tool\Files\CheckpointTool;
use OpenCCK\App\Agent\Tool\Files\WriteFileTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolExecutor;
use OpenCCK\App\Agent\Tool\ValidatedCall;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeSandbox;

/**
 * Snapshots of the working folder: one before the first change of a run, a list, a diff, a restore that can be undone.
 */
final class CheckpointsTest extends AsyncTestCase {
    private FakeSandbox $sandbox;

    protected function setUp(): void {
        parent::setUp();
        $this->sandbox = new FakeSandbox();
    }

    private static function context(int $run = 3): ToolContext {
        return new ToolContext($run, 9, new Member(1, MemberType::Human, Role::admin(), null), new NullCancellation(), new MemberPolicy(null, new RunLimits(30, 1000, 900, 120), new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), true));
    }

    /** @return list<string> */
    private function commands(): array {
        return array_values(array_filter($this->sandbox->calls, static fn(string $c): bool => str_starts_with($c, 'exec')));
    }

    public function testASnapshotBeforeTheFirstChangeOfARunOnly(): void {
        $checkpoints = new Checkpoints($this->sandbox);
        $executor = new ToolExecutor(sandbox: $this->sandbox, checkpoints: $checkpoints);
        $write = new WriteFileTool($this->sandbox);
        $call = static fn(string $path): ValidatedCall => new ValidatedCall(new ToolCall('c-' . $path, 'write_file', '{}'), $write, ['path' => $path, 'content' => 'x'], null, DangerClass::Write);

        $executor->run($call('a.txt'), self::context(), 10);
        $executor->run($call('b.txt'), self::context(), 10);
        $executor->run($call('c.txt'), self::context(4), 10);

        $snapshots = array_values(array_filter($this->commands(), static fn(string $c): bool => str_contains($c, 'commit-tree')));
        self::assertCount(2, $snapshots, 'one per run, before its first change');
        self::assertStringContainsString('.checkpoints', $snapshots[0]);
        self::assertStringContainsString('inbox/', $snapshots[0], 'incoming files are not copied into snapshots');
        $first = array_search($snapshots[0], $this->sandbox->calls, true);
        $written = array_search('write 1 a.txt', $this->sandbox->calls, true);
        self::assertIsInt($first);
        self::assertIsInt($written);
        self::assertLessThan($written, $first, 'the snapshot comes before the change');
    }

    /** spec: brief/client-app.md#протокол-обозревателя */
    public function testTheEndOfAChangingCallIsToldAndOfAReadingOneIsNot(): void {
        /** @var \ArrayObject<int, int> $told */
        $told = new \ArrayObject();
        $executor = new ToolExecutor(sandbox: $this->sandbox);
        $executor->onChanged(static function (int $holder) use ($told): void {
            $told->append($holder);
        });
        $write = new WriteFileTool($this->sandbox);
        $read = new \OpenCCK\App\Agent\Tool\Files\ReadFileTool($this->sandbox);

        $executor->run(new ValidatedCall(new ToolCall('c1', 'write_file', '{}'), $write, ['path' => 'a.txt', 'content' => 'x'], null, DangerClass::Write), self::context(), 10);
        $executor->run(new ValidatedCall(new ToolCall('c2', 'read_file', '{}'), $read, ['path' => 'a.txt'], null, DangerClass::Read), self::context(), 10);
        self::assertSame([1], $told->getArrayCopy());

        $this->sandbox->failure = 'gone';
        $executor->run(new ValidatedCall(new ToolCall('c3', 'write_file', '{}'), $write, ['path' => 'a.txt', 'content' => 'x'], null, DangerClass::Write), self::context(), 10);
        self::assertSame([1, 1], $told->getArrayCopy(), 'a call that failed may have changed something too');
    }

    public function testASkillWrittenIntoTheFolderGetsASnapshotFirst(): void {
        $checkpoints = new Checkpoints($this->sandbox);
        $executor = new ToolExecutor(sandbox: $this->sandbox, checkpoints: $checkpoints);
        $save = new class implements \OpenCCK\App\Agent\Tool\Tool, \OpenCCK\App\Agent\Tool\Sandbox\ChangesSandbox {
            public function definition(): \Mercurius\Llm\ToolDefinition {
                return new \Mercurius\Llm\ToolDefinition('skill_save', 'x', ['type' => 'object']);
            }

            public function danger(array $args): DangerClass {
                return DangerClass::Write;
            }

            public function untrusted(): bool {
                return false;
            }

            public function timeout(): int {
                return 10;
            }

            public function execute(array $args, \OpenCCK\App\Agent\Tool\ToolContext $context): \OpenCCK\App\Agent\Tool\ToolResult {
                return \OpenCCK\App\Agent\Tool\ToolResult::ok('saved');
            }
        };

        // spec: brief/scheduler.md#снимки-в-настоящем-репозитории — a snapshot before a skill is written
        $executor->run(new ValidatedCall(new ToolCall('s1', 'skill_save', '{}'), $save, [], null, DangerClass::Write), self::context(), 10);

        self::assertCount(1, array_filter($this->commands(), static fn(string $c): bool => str_contains($c, 'commit-tree')));
    }

    /** spec: brief/agent-loop.md#раскладка-каталогов — the owners' area is every member's folder: no snapshot of it */
    public function testAChangeInTheAgentOwnersAreaTakesNoSnapshot(): void {
        $checkpoints = new Checkpoints($this->sandbox);
        $executor = new ToolExecutor(sandbox: $this->sandbox, checkpoints: $checkpoints);
        $write = new WriteFileTool($this->sandbox);

        $executor->run(new ValidatedCall(new ToolCall('c1', 'write_file', '{}'), $write, ['path' => 'a.txt', 'content' => 'x', 'area' => 'owners'], null, DangerClass::Write), self::context(), 10);

        self::assertSame([], $this->commands());
        self::assertContains('write 0 a.txt', $this->sandbox->calls);
    }

    public function testReadsTakeNoSnapshot(): void {
        $checkpoints = new Checkpoints($this->sandbox);
        $executor = new ToolExecutor(sandbox: $this->sandbox, checkpoints: $checkpoints);
        $read = new \OpenCCK\App\Agent\Tool\Files\ReadFileTool($this->sandbox);
        $this->sandbox->files[1]['a.txt'] = 'x';

        $executor->run(new ValidatedCall(new ToolCall('c1', 'read_file', '{}'), $read, ['path' => 'a.txt'], null, DangerClass::Read), self::context(), 10);

        self::assertSame([], $this->commands());
    }

    public function testTheToolListsAndRestoresARepositoryByNumber(): void {
        $tool = new CheckpointTool($this->sandbox, new Checkpoints($this->sandbox));

        self::assertSame(DangerClass::Read, $tool->danger(['action' => 'list']));
        self::assertSame(DangerClass::Write, $tool->danger(['action' => 'restore', 'id' => '3']));
        self::assertFalse($tool->execute(['action' => 'list'], self::context())->isError);

        $result = $tool->execute(['action' => 'restore', 'repo' => './web/', 'id' => '#3', 'path' => 'src/app.php'], self::context());

        self::assertFalse($result->isError, $result->content);
        self::assertStringContainsString('web/src/app.php', $result->content);
        $command = $this->commands()[1];
        self::assertStringContainsString("enter 'web'", $command);
        self::assertStringContainsString('ref=refs/mercurius/snapshots/3;', $command);
        self::assertLessThan(strpos($command, 'g restore'), strpos($command, "snap 'before restore of 3'"), 'what is there now is kept first: the restore can be undone');
        self::assertStringContainsString("--source=\"\$c\" -- 'src/app.php'", $command);
    }

    /** spec: brief/scheduler.md#репозиторий-папки-проекта */
    public function testOnlyTheFolderOfAProjectGetsARepositoryByItself(): void {
        $checkpoints = new Checkpoints($this->sandbox);
        $limits = new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4);

        $checkpoints->take(1, $limits, 'x', new NullCancellation());
        $checkpoints->take(\OpenCCK\Sandbox\Workspace::AGENT_OWNERS, $limits, 'x', new NullCancellation());
        $checkpoints->take(\OpenCCK\Sandbox\Workspace::projectHolder(5, 1), $limits, 'x', new NullCancellation());

        $commands = $this->commands();
        self::assertStringNotContainsString('init -q', $commands[0]);
        self::assertStringNotContainsString('init -q', $commands[1]);
        self::assertStringContainsString('init -q', $commands[2]);
        self::assertStringContainsString('-path ./projects', $commands[0], 'the folders of projects are not the member\'s repositories');
    }

    public function testSnapshotsRunWithoutSettingsThatStartPrograms(): void {
        $tool = new CheckpointTool($this->sandbox, new Checkpoints($this->sandbox));

        $tool->execute(['action' => 'restore', 'id' => '3', 'path' => 'a.txt'], self::context());
        $tool->execute(['action' => 'list'], self::context());

        // spec: brief/scheduler.md#снимки-в-настоящем-репозитории — the member writes the settings of the repository
        foreach ($this->commands() as $command) {
            foreach (['GIT_CONFIG_NOSYSTEM=1', 'GIT_CONFIG_GLOBAL=/dev/null', "'core.fsmonitor=false'", "'core.hooksPath=/dev/null'", "'diff.external='", "'core.pager=cat'", '*.clean|*.smudge|*.process'] as $off) {
                self::assertStringContainsString($off, $command);
            }
        }
    }

    public function testABadIdOrPathIsRefused(): void {
        $tool = new CheckpointTool($this->sandbox, new Checkpoints($this->sandbox));

        foreach ([['id' => '1; rm -rf /'], ['id' => 'abc1234'], ['id' => '0'], ['id' => '1', 'path' => '../etc/passwd'], ['id' => '1', 'path' => '.git/config'], ['id' => '1', 'repo' => '../other']] as $args) {
            self::assertTrue($tool->execute(['action' => 'restore'] + $args, self::context())->isError, json_encode($args, JSON_THROW_ON_ERROR));
        }
        self::assertTrue($tool->execute(['action' => 'diff', 'id' => '--output=x'], self::context())->isError);
        self::assertSame([], $this->commands());
    }
}
