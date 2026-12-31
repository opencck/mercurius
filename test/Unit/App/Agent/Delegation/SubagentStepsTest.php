<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Delegation;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ToolCall;
use OpenCCK\App\Agent\Delegation\BackgroundDelegations;
use OpenCCK\App\Agent\Delegation\DelegateTaskTool;
use OpenCCK\App\Agent\Delegation\SubagentRunner;
use OpenCCK\App\Agent\Delegation\SubagentSteps;
use OpenCCK\App\Agent\Model\ModelRoles;
use OpenCCK\App\Agent\Step\RunningSteps;
use OpenCCK\App\Agent\Step\StepKey;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\RunStep;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\FakeTool;
use OpenCCK\Test\Support\InMemoryDelegationRepository;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\InMemoryRunStepRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/**
 * What a subagent does can be opened and watched while it works, and read with its report after.
 *
 * spec: brief/client-app.md#ход-субагента
 */
final class SubagentStepsTest extends AsyncTestCase {
    private InMemoryRunStepRepository $kept;
    private RunningSteps $running;
    /** @var list<array{string, array<string, mixed>}> the events told to chats */
    private array $told = [];
    /** @var list<list<string>> the kinds of the subagent's steps seen while its tool ran */
    private array $seen = [];
    /** @var list<list<int|string>> what a panel of subagents reads at every change: the run that gave the work, the states of the parts */
    private array $panels = [];
    private string $subagent = '';
    private ?BackgroundDelegations $background = null;

    private function stack(ScriptedLlm $llm, ?string $chat = 'ws:p1'): AgentStack {
        $stores = new InMemoryModelStores();
        $roles = new ModelRoles($stores, $stores);
        $roles->seed();
        $this->subagent = (string) $roles->model(ModelRole::MAIN);
        $this->kept = new InMemoryRunStepRepository();
        $this->running = new RunningSteps();
        $stack = new AgentStack($llm, new RunLimits(30, 1_000_000, 900, 120));
        $stack->registry->register(new FakeTool('read', delay: 0.05));
        $runner = new SubagentRunner($stack->loop, $stack->runs, $stack->transcript, $stack->conversations, $stack->registry, $roles, 15, 100_000, new NullLogger());
        $steps = new SubagentSteps(
            $this->kept,
            $this->running,
            static fn(int $conversation): ?string => $chat,
            function (string $to, array $event): void {
                $this->told[] = [$to, $event];
                $this->seen[] = [(string) $this->running->chatOf(2), ...array_map(static fn(array $s): string => $s['info']->tool, $this->running->of(2))];
            },
            new NullLogger(),
        );
        $steps->watch(function (int $run): void {
            $this->panels[] = [$run, ...array_column($this->running->given()[0]['parts'] ?? [], 'state')];
        });
        $runner->useSteps($steps);
        $this->background = new BackgroundDelegations($runner, new InMemoryDelegationRepository(), $stack->runs, $stack->members, $stack->policies, new NullLogger());
        $this->background->useScheduler($stack->scheduler);
        $stack->scheduler->useBackground($this->background);
        $stack->scheduler->useSteps($this->kept);
        $stack->scheduler->useRunning($this->running);
        $stack->registry->register(new DelegateTaskTool($runner, $this->background));
        return $stack;
    }

    /** @param list<array<string, mixed>> $parts */
    private static function delegate(array $parts, bool $background = false): \Mercurius\Llm\ChatResponse {
        return ScriptedLlm::calls(new ToolCall('d1', 'delegate_task', json_encode(['parts' => $parts, 'background' => $background], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
    }

    private static function reads(string $thought): \Mercurius\Llm\ChatResponse {
        return new \Mercurius\Llm\ChatResponse($thought, [new ToolCall('r1', 'read', '{}')], \Mercurius\Llm\FinishReason::ToolCalls, new \Mercurius\Llm\Usage(100, 10), 'test/model', 'gen');
    }

    /** @return list<list<array{run: ?int, goal: string, state: string}>> the parts told, one list an event */
    private function parts(): array {
        /** @var list<list<array{run: ?int, goal: string, state: string}>> */
        return array_map(static fn(array $t): mixed => $t[1]['parts'], $this->told);
    }

    public function testTheRunOfASubagentIsKeptOutOfTheFeedAndItsPartIsTold(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => "посчитай\nfoo", 'tools' => ['read']]]),
            self::reads('Сначала прочту'),
            ScriptedLlm::text('Ответ: 42'),
            ScriptedLlm::text('Итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $steps = $this->kept->ofRun(2);
        self::assertSame([['thought', 'Сначала прочту'], ['other', null], ['report', 'Ответ: 42']], array_map(static fn(RunStep $s): array => [$s->info['kind'] === 'thought' || $s->info['kind'] === 'report' ? $s->info['kind'] : 'other', $s->info['text'] ?? null], $steps));
        self::assertSame([['ws:p1', null]], array_values(array_unique(array_map(static fn(RunStep $s): array => [$s->chatId, $s->pos], $steps), SORT_REGULAR)), 'no feed shows them');
        self::assertSame([], $this->running->of(2));
        self::assertNull($this->running->chatOf(2), 'nothing is left of it in the memory');

        $goal = 'посчитай foo';
        self::assertSame([
            [['run' => null, 'goal' => $goal, 'state' => 'waiting']],
            [['run' => 2, 'goal' => $goal, 'state' => 'running']],
            [['run' => 2, 'goal' => $goal, 'state' => 'done']],
        ], $this->parts());
        self::assertSame(['ws:p1', ['type' => 'step.parts', 'step' => StepKey::of(1, 'd1')]], [$this->told[0][0], array_diff_key($this->told[0][1], ['parts' => 0])]);
        self::assertSame('ws:p1', $this->seen[1][0], 'the part can be opened as soon as it is told');
        self::assertSame([[1, 'waiting'], [1, 'running'], [1, 'done']], $this->panels);
        self::assertSame([], $this->running->given());
        $call = $this->kept->ofRun(1)[0];
        self::assertSame([['run' => 2, 'goal' => $goal, 'state' => 'done']], $call->info['parts'] ?? null, 'the step of the call keeps them for the history');
    }

    public function testThePartsOfABackgroundDelegationGoOnAfterItsCallEnded(): void {
        $llm = new ScriptedLlm([self::delegate([['goal' => 'раз', 'tools' => ['read']], ['goal' => 'два', 'tools' => ['read'], 'after' => [1]]], true), ScriptedLlm::text('Запустил'), ScriptedLlm::text('Итог')]);
        $stack = $this->stack($llm);
        $llm->byModel[$this->subagent] = [self::reads('Читаю'), ScriptedLlm::text('первый'), ScriptedLlm::text('второй')];

        $stack->say('задача');
        for ($i = 0; $i < 4; $i++) {
            $stack->scheduler->awaitIdle();
            $this->background?->awaitIdle();
        }

        $parts = $this->kept->ofRun(1)[0]->info['parts'] ?? null;
        self::assertIsArray($parts);
        self::assertSame(['раз', 'два'], array_column($parts, 'goal'));
        self::assertSame(['done', 'done'], array_column($parts, 'state'));
        self::assertCount(2, array_filter(array_column($parts, 'run')));
        $told = $this->parts();
        self::assertSame($parts, end($told));
    }

    /** the message over the call is deleted while its parts run: what they write after that goes too */
    public function testWhatADeletedDelegationLeftIsDropped(): void {
        $kept = new InMemoryRunStepRepository();
        $steps = new SubagentSteps($kept, new RunningSteps(), static fn(int $c): string => 'ws:p1', static function (string $to, array $event): void {}, new NullLogger());
        $kept->add(1, 'd1', 'ws:p1', '', false, ['tool' => 'delegate_task', 'kind' => 'delegate'], null, null);
        $steps->begin(1, 'd1', 5, [1 => 'раз']);
        $steps->over(1, 'd1', 5);
        self::assertCount(0, $kept->forgotten, 'the call is there');

        $steps->begin(1, 'd1', 5, [1 => 'раз']);
        $kept->forget('ws:p1');
        $steps->over(1, 'd1', 5);
        self::assertSame([[1, 'd1']], $kept->forgotten);
    }

    /** the report is kept after the run has ended: who watches it does not stop before */
    public function testARunIsWatchedUntilItsReportIsKept(): void {
        $running = new RunningSteps();
        $steps = new SubagentSteps(new InMemoryRunStepRepository(), $running, static fn(int $c): string => 'ws:p1', static function (string $to, array $event): void {}, new NullLogger());
        $steps->observer(2, 5);
        self::assertTrue($running->isOpened(2));
        $steps->ended(2);
        self::assertFalse($running->isOpened(2));
    }

    public function testARunWithoutAChatIsNotKept(): void {
        $llm = new ScriptedLlm([self::delegate([['goal' => 'раз', 'tools' => ['read']]]), self::reads('Читаю'), ScriptedLlm::text('ответ'), ScriptedLlm::text('Итог')]);
        $stack = $this->stack($llm, null);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame([], $this->kept->ofRun(2));
        self::assertSame([], $this->told);
    }

    /** a delegation closed after a restart leaves no part that works for ever */
    public function testWhatIsLeftOfADelegationStops(): void {
        $kept = new InMemoryRunStepRepository();
        $kept->add(1, 'd1', 'ws:p1', '', false, ['tool' => 'delegate_task', 'kind' => 'delegate'], null, null);
        $kept->setParts(1, 'd1', [['run' => 2, 'goal' => 'раз', 'state' => 'done'], ['run' => 3, 'goal' => 'два', 'state' => 'running'], ['run' => null, 'goal' => 'три', 'state' => 'waiting']]);
        $steps = new SubagentSteps($kept, new RunningSteps(), static fn(int $c): string => 'ws:p1', static function (string $to, array $event): void {}, new NullLogger());

        $steps->over(1, 'd1', 5);

        /** @var list<array{state: string}> $parts */
        $parts = $kept->ofRun(1)[0]->info['parts'] ?? [];
        self::assertSame(['done', 'stopped', 'stopped'], array_column($parts, 'state'));
    }
}
