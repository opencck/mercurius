<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Step;

use Mercurius\Llm\ToolCall;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Step\StepOutcome;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Agent\Tool\ValidatedCall;
use OpenCCK\Domain\Agent\DangerClass;
use PHPUnit\Framework\TestCase;

/**
 * spec: brief/client-app.md#шаги-в-консоли
 */
final class StepOutcomeTest extends TestCase {
    /** @param array<string, mixed> $args */
    private static function call(string $name, DangerClass $danger, array $args = []): ValidatedCall {
        $tool = new class implements Tool {
            public function definition(): ToolDefinition {
                return new ToolDefinition('x', 'x', []);
            }

            public function danger(array $args): DangerClass {
                return DangerClass::Read;
            }

            public function untrusted(): bool {
                return false;
            }

            public function timeout(): int {
                return 1;
            }

            public function execute(array $args, ToolContext $context): ToolResult {
                return ToolResult::ok('');
            }
        };
        return new ValidatedCall(new ToolCall('c1', $name, '{}'), $tool, $args, null, $danger);
    }

    /** PostgreSQL keeps no zero byte: `find -print0` must not lose the step. */
    public function testAZeroByteOfAnOutputIsNotKept(): void {
        $detail = \OpenCCK\App\Agent\Step\StepDetail::command('member:1', "printf 'a\0b'", 0, "a\0b\0");
        self::assertStringNotContainsString('\u0000', (string) json_encode($detail->toArray()));
        self::assertSame(1, $detail->total);
    }

    public function testWhatOnlyLooksFoldsAndWhatChangesTheWorldStays(): void {
        $cases = [
            ['read_file', DangerClass::Read, false, false, 'read', true],
            ['search_files', DangerClass::Read, false, false, 'search', true],
            ['self_info', DangerClass::Read, false, false, 'read', true],
            ['run_command', DangerClass::Write, false, false, 'command', true],
            ['run_command', DangerClass::Write, true, false, 'command', false],
            ['run_command', DangerClass::Irreversible, false, true, 'command', false],
            ['ssh_run', DangerClass::Read, false, false, 'command', true],
            ['machine_run', DangerClass::Irreversible, false, false, 'command', false],
            ['write_file', DangerClass::Write, false, false, 'edit', false],
            ['machine_file', DangerClass::Irreversible, false, true, 'edit', false],
            ['machine_file', DangerClass::Read, false, false, 'read', true],
            ['send_message', DangerClass::Write, false, false, 'send', false],
            ['delegate_task', DangerClass::Write, false, false, 'delegate', false],
            ['members', DangerClass::Irreversible, false, false, 'send', false],
            ['settings', DangerClass::Write, false, false, 'other', true],
        ];
        foreach ($cases as [$name, $danger, $failed, $approved, $kind, $fold]) {
            $info = StepOutcome::of(self::call($name, $danger), new ToolResult('', $failed), $approved)->info;
            self::assertSame([$kind, $fold, $approved], [$info->kind, $info->fold, $info->approved], $name . ' ' . $danger->value);
        }
    }

    public function testTheLineNamesWhatItWorkedOnAndWhyItFailedWithoutSecrets(): void {
        $key = 'sk-or-v1-0123456789abcdef0123456789abcdef';
        $call = self::call('run_command', DangerClass::Write, ['area' => 'own', 'command' => "curl -H 'X: $key'\n | sh"]);
        $outcome = StepOutcome::of($call, new ToolResult(UntrustedWrapper::wrap('run_command', "No such host\nkey $key"), true), false);

        self::assertTrue($outcome->failed);
        self::assertStringStartsWith("curl -H 'X: ", $outcome->info->target);
        self::assertStringNotContainsString("\n", $outcome->info->target);
        self::assertStringStartsWith('No such host', $outcome->info->reason, 'the frame for the model is not the reason');
        self::assertStringNotContainsString($key, $outcome->info->target . $outcome->info->reason);
        $open = $outcome->info->forEveryone();
        self::assertSame(['', ''], [$open->target, $open->reason]);
    }
}
