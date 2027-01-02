<?php

declare(strict_types=1);

namespace OpenCCK\Test\Sandbox;

use Amp\DeferredCancellation;
use OpenCCK\Sandbox\CommandResult;
use OpenCCK\Sandbox\SandboxError;

use function Amp\async;
use function Amp\delay;

/**
 * @group sandbox
 */
final class CommandRunnerTest extends SandboxTestCase {
    public function testCommandRunsAsMember(): void {
        $result = $this->sh(7, 'id -u; pwd');

        self::assertSame(0, $result->exitCode);
        self::assertSame("20007\n" . $this->workspace->home(7) . "\n", $result->stdout);
    }

    public function testAddressSpaceIsLimitedOnlyWhenSet(): void {
        // spec: brief/agent-loop.md#участники-и-лимиты-в-песочнице — no address-space limit by default: WebAssembly in Node reserves ~10 GB of addresses
        $none = new \OpenCCK\Domain\Agent\SandboxLimits(1024 ** 3, 64, 60, 0, 2);
        self::assertSame("unlimited
", $this->sh(7, 'ulimit -v', limits: $none)->stdout);
        self::assertSame((string) (8 * 1024 ** 2) . "
", $this->sh(7, 'ulimit -v')->stdout, '8 GB in KB when set');
    }

    public function testOtherHomeIsUnreadable(): void {
        $this->sh(8, 'echo secret > f');
        $result = $this->sh(7, 'cat ' . $this->workspace->home(8) . '/f');

        self::assertNotSame(0, $result->exitCode);
        self::assertStringNotContainsString('secret', $result->stdout);
    }

    public function testEnvironmentIsClean(): void {
        putenv('SANDBOX_TOKEN=should-not-leak');
        $result = $this->sh(7, 'env');

        self::assertStringNotContainsString('SANDBOX_TOKEN', $result->stdout);
        self::assertStringContainsString('HOME=' . $this->workspace->home(7), $result->stdout);
    }

    public function testEnvironmentOfOneCommandReachesItButNotItsArguments(): void {
        $result = $this->runner->run(7, self::limits(), 'echo "$GIT_TOKEN_TEST"; tr "\0" " " < /proc/$$/cmdline', $this->workspace->home(7), 10, null, new \Amp\NullCancellation(), ['GIT_TOKEN_TEST' => 'tok-123']);

        self::assertSame(0, $result->exitCode, $result->stderr);
        $lines = explode("\n", $result->stdout, 2);
        [$value, $cmdline] = [$lines[0], $lines[1] ?? ''];
        self::assertSame('tok-123', $value);
        self::assertStringNotContainsString('tok-123', $cmdline, 'the value is not in the arguments other users see');
        putenv('SANDBOX_TOKEN=should-not-leak');
        self::assertStringNotContainsString('SANDBOX_TOKEN', $this->runner->run(7, self::limits(), 'env', $this->workspace->home(7), 10, null, new \Amp\NullCancellation(), ['A_B' => '1'])->stdout);
    }

    public function testTheTextOfACommandIsNotInTheArgumentsOtherUsersSee(): void {
        // spec: brief/agent-loop.md#исполнитель — the command goes to the shell on stdin, not as an argument
        $result = $this->sh(7, 'echo marker-of-the-command; tr "\0" " " < /proc/$$/cmdline');
        self::assertSame(0, $result->exitCode, $result->stderr);
        [$said, $cmdline] = explode("\n", $result->stdout, 2) + [1 => ''];
        self::assertSame('marker-of-the-command', $said);
        self::assertStringNotContainsString('marker-of-the-command', $cmdline);

        $fed = $this->runner->run(7, self::limits(), 'cat', $this->workspace->home(7), 10, 'what the command reads', new \Amp\NullCancellation());
        self::assertSame('what the command reads', $fed->stdout, 'the stdin of a command is still its own');
        $this->expectException(SandboxError::class);
        $this->runner->run(7, self::limits(), "echo a\0b", $this->workspace->home(7), 10, null, new \Amp\NullCancellation());
    }

    /** spec: brief/agent-loop.md#файлы-результатов — the file of a result has no hole in it */
    public function testALongOutputComesWhole(): void {
        $result = $this->sh(7, 'seq 1 200000');

        self::assertSame(implode("\n", range(1, 200_000)) . "\n", $result->stdout);
    }

    public function testAMemberDoesNotSeeTheProcessesOfOthers(): void {
        // spec: brief/agent-loop.md#mcp-в-песочнице-и-скрытые-процессы — /proc with hidepid: the executor and other members are hidden
        $result = $this->sh(7, '[ -d /proc/1 ] && echo SEES || echo HIDDEN');
        self::assertSame("HIDDEN\n", $result->stdout);
    }

    public function testTimeoutKillsBackgroundProcesses(): void {
        $result = $this->sh(7, 'sleep 300 & nohup sleep 301 >/dev/null 2>&1 & sleep 302', 1);

        self::assertTrue($result->timedOut);
        delay(0.3);
        self::assertSame('', trim($this->sh(9, 'pgrep -u 20007 sleep || true')->stdout));
    }

    /** spec: brief/agent-loop.md#исполнитель — the executor ends a command before the limit of its call does */
    public function testPartialOutputComesBackBeforeTheCallIsCut(): void {
        $sandbox = $this->createStub(\OpenCCK\App\Agent\Sandbox\Sandbox::class);
        $sandbox->method('exec')->willReturnCallback(function (int $holder, \OpenCCK\Domain\Agent\SandboxLimits $limits, string $callId, string $command, string $cwd, int $seconds): \OpenCCK\App\Agent\Sandbox\CommandOutcome {
            $done = $this->sh($holder, $command, max(1, $seconds), $limits);
            return new \OpenCCK\App\Agent\Sandbox\CommandOutcome($done->exitCode, $done->stdout, $done->stderr, $done->timedOut, $done->overQuota, $done->durationMs);
        });
        $tool = new \OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool($sandbox, 60);
        $policy = new \OpenCCK\Domain\Agent\MemberPolicy(null, new \OpenCCK\Domain\Agent\RunLimits(30, 1000, 900, 120), self::limits(), true);
        $member = new \OpenCCK\Domain\Entity\Member(7, \OpenCCK\Domain\Entity\MemberType::Human, \OpenCCK\Domain\Entity\Role::admin(), null);
        $args = ['command' => 'echo first; sleep 60; echo last'];

        $result = (new \OpenCCK\App\Agent\Tool\ToolExecutor())->run(
            new \OpenCCK\App\Agent\Tool\ValidatedCall(new \Mercurius\Llm\ToolCall('c1', 'run_command'), $tool, $args, null, \OpenCCK\Domain\Agent\DangerClass::Write),
            new \OpenCCK\App\Agent\Tool\ToolContext(1, 1, $member, new \Amp\NullCancellation(), $policy),
            6,
        );

        self::assertTrue($result->isError);
        self::assertStringContainsString("stdout:\nfirst", $result->content);
        self::assertStringNotContainsString('last', $result->content);
        self::assertStringContainsString('не уложилась в 3 с', $result->content);
    }

    public function testCancelKillsCommand(): void {
        $deferred = new DeferredCancellation();
        $future = async(fn() => $this->runner->run(7, self::limits(), 'sleep 300', $this->workspace->home(7), 60, null, $deferred->getCancellation()));
        delay(0.3);
        $deferred->cancel();

        $result = $future->await();
        self::assertInstanceOf(CommandResult::class, $result);
        self::assertTrue($result->cancelled);
    }

    public function testProcessLimitStopsForkBomb(): void {
        $result = $this->sh(7, 'for i in $(seq 60); do sleep 3 & done; wait', 10, self::limits(processes: 20));

        self::assertStringContainsString('fork', $result->stderr . $result->stdout);
    }

    public function testConcurrentCommandsAreLimited(): void {
        $first = async(fn() => $this->sh(7, 'sleep 1', 5, self::limits(concurrent: 1)));
        delay(0.2);
        try {
            $this->sh(7, 'true', 5, self::limits(concurrent: 1));
            self::fail('No limit');
        } catch (SandboxError $e) {
            self::assertSame(429, $e->status);
        }
        $first->await();
    }

    /** Review C1: cwd through a symlink must not start the command inside another member's tree. */
    public function testCwdThroughSymlinkCannotReachOtherHome(): void {
        $this->sh(8, 'mkdir -p project && echo secret > project/f && chmod 755 project && chmod 644 project/f');
        $this->sh(7, 'ln -s ' . $this->workspace->home(8) . '/project x');

        $result = $this->runner->run(7, self::limits(), 'cat f', $this->workspace->home(7) . '/x', 10, null, new \Amp\NullCancellation());

        self::assertNotSame(0, $result->exitCode);
        self::assertStringNotContainsString('secret', $result->stdout);
    }

    /** Review C2: a background job must not keep the command (and its slot) after the foreground part ends. */
    public function testBackgroundJobDoesNotHoldCommand(): void {
        $started = microtime(true);
        $result = $this->sh(7, 'sleep 300 & echo done', 10, self::limits(concurrent: 1));

        self::assertSame("done\n", $result->stdout);
        self::assertLessThan(5, microtime(true) - $started);
        self::assertSame(0, $this->sh(7, 'true', 10, self::limits(concurrent: 1))->exitCode);
    }

    /** Review I5: a single file cannot grow past the disk limit during a command. */
    public function testFileSizeIsLimitedDuringCommand(): void {
        $result = $this->sh(7, 'head -c 3000 /dev/zero > big; stat -c %s big', 10, self::limits(disk: 1024));

        self::assertSame('1024', trim($result->stdout));
    }

    /** Review I1 and M1: a new member's first operations may run in parallel. */
    public function testParallelFirstUseCreatesTheUserOnce(): void {
        $futures = [];
        for ($i = 0; $i < 4; $i++) {
            $futures[] = async(fn() => $this->sh(11, 'id -u'));
        }
        foreach ($futures as $future) {
            $result = $future->await();
            self::assertInstanceOf(CommandResult::class, $result);
            self::assertSame("20011\n", $result->stdout);
        }
    }

    public function testOverQuotaAfterCommandIsReported(): void {
        $result = $this->sh(7, 'head -c 3000 /dev/zero > big', 10, self::limits(disk: 1024));

        self::assertTrue($result->overQuota);
    }

    /** spec: brief/connections.md#текущий-каталог-оболочки */
    public function testTheFolderACommandEndedInComesBesideItsOutput(): void {
        $this->sh(7, 'mkdir -p sub/deep "имя с пробелом"');
        foreach ([
            'cd sub/deep' => ['sub/deep', 0], 'cd sub; exit 3' => ['sub', 3], 'cd "имя с пробелом"' => ['имя с пробелом', 0], '(cd sub)' => ['.', 0],
            'set -e; cd sub; false' => ['sub', 1], 'cd none' => ['.', 1], 'echo /evil; cd sub; cat' => ['sub', 0], 'exec true' => [null, 0], 'trap : EXIT; cd sub' => [null, 0],
        ] as $command => $expected) {
            $done = $this->sh(7, $command);
            self::assertSame($expected, [$done->folder, $done->exitCode], $command);
            self::assertSame([false, false], [$done->folderOut, $done->folderGone], $command);
        }
        $out = $this->sh(7, 'cd /tmp');
        self::assertSame([null, true], [$out->folder, $out->folderOut]);
        self::assertCount(0, (array) glob(sys_get_temp_dir() . '/mercurius-folders/*'), 'no file of a report stays');
        self::assertStringNotContainsString('mercurius-folders', $this->sh(7, 'ls /tmp/mercurius-folders 2>/dev/null')->stdout);
    }
}
