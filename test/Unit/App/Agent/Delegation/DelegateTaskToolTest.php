<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Delegation;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\MessageRole;
use Mercurius\Llm\ToolCall;
use OpenCCK\App\Agent\Delegation\DelegateTaskTool;
use OpenCCK\App\Agent\Delegation\SubagentRunner;
use Mercurius\Llm\ModelCatalog\ModelInfo;
use OpenCCK\App\Agent\Model\ModelRoles;
use OpenCCK\App\Agent\Model\ModelSelector;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\FakeKeyedTool;
use OpenCCK\Test\Support\FakeTool;
use OpenCCK\Test\Support\InMemoryExperienceRepository;
use OpenCCK\Test\Support\InMemoryModelStores;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

use function Amp\delay;

/**
 * Delegation: subagents are nested runs in their own conversations, on the model of their role, within the
 * orchestrator's budget; the orchestrator gets a short report.
 */
final class DelegateTaskToolTest extends AsyncTestCase {
    private SubagentRunner $runner;
    private ModelRoles $roles;
    private InMemoryModelStores $stores;
    private InMemoryExperienceRepository $experience;

    private function stack(ScriptedLlm $llm, RunLimits $limits = new RunLimits(30, 1_000_000, 900, 120), float $readDelay = 0.2): AgentStack {
        $stores = $this->stores = new InMemoryModelStores();
        $stores->replace('openrouter', [
            new ModelInfo('a/cheap', 'cheap', 200_000, 0.1 / 1e6, 0.6 / 1e6, ['text'], ['text'], ['tools'], null, null, null, 24.0, 71.0, 42.0),
            new ModelInfo('a/agent', 'agent', 200_000, 0.15 / 1e6, 0.5 / 1e6, ['text'], ['text'], ['tools'], null, null, null, 28.0, 71.0, 51.0),
            new ModelInfo('a/top', 'top', 200_000, 5.0 / 1e6, 25.0 / 1e6, ['text'], ['text'], ['tools'], null, null, null, 44.0, 78.0, 57.0),
        ]);
        $this->roles = new ModelRoles($stores, $stores);
        $this->roles->seed();
        $stack = new AgentStack($llm, $limits);
        $stack->registry->register(new FakeTool('read', delay: $readDelay));
        $stack->registry->register(new FakeTool('push', DangerClass::Irreversible));
        $stack->registry->register(new FakeTool('note', DangerClass::Write));
        $stack->registry->register(new FakeTool('memory_search'));
        $stack->registry->register(new FakeTool('memory_propose', DangerClass::Write));
        $runner = new SubagentRunner(
            $stack->loop, $stack->runs, $stack->transcript, $stack->conversations, $stack->registry, $this->roles, 15, 100_000, new NullLogger(),
            new ModelSelector($stores, $this->roles, $stores, new NullLogger()),
        );
        $runner->useExperience($this->experience = new InMemoryExperienceRepository());
        $this->runner = $runner;
        $stack->registry->register(new DelegateTaskTool($runner));
        return $stack;
    }

    /** @param list<array<string, mixed>> $parts */
    private static function delegate(array $parts, string $id = 'd1'): \Mercurius\Llm\ChatResponse {
        return ScriptedLlm::calls(new ToolCall($id, 'delegate_task', json_encode(['parts' => $parts], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));
    }

    /** The tool result the orchestrator got back, from its last request. */
    private static function report(ScriptedLlm $llm): string {
        foreach (array_reverse($llm->requests) as $request) {
            foreach ($request->messages as $message) {
                if ($message->role === MessageRole::Tool && str_contains($message->content, 'Часть 1')) {
                    return $message->content;
                }
            }
        }
        return '';
    }

    public function testSubagentAnswersAndTheOrchestratorGetsTheReport(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'посчитай 6 × 7', 'context' => 'проверка', 'output' => 'число']]),
            ScriptedLlm::text('Ответ субагента: 42'),
            ScriptedLlm::text('Итог: 42'),
        ]);
        $stack = $this->stack($llm);
        $events = new \OpenCCK\Test\Support\RecordingEvents();
        $this->runner->useEvents($events);

        $stack->say('реши задачу');
        $stack->scheduler->awaitIdle();

        self::assertSame(RunStatus::Done, $stack->runs->find(1)?->status);
        // spec: brief/operations.md#шаги-и-хранение — the subagent is a step of its orchestrator's trace
        self::assertContains('subagent:1:2:done', $events->events);
        $subagent = $stack->runs->find(2);
        self::assertNotNull($subagent);
        self::assertSame(1, $subagent->parentRunId);
        self::assertNotSame(1, $subagent->conversationId);
        self::assertSame((string) $this->roles->model(ModelRole::MAIN), $llm->requests[1]->model);
        self::assertStringContainsString('посчитай 6 × 7', $llm->requests[1]->messages[1]->content);
        $report = self::report($llm);
        self::assertStringContainsString('done', $report);
        self::assertStringContainsString('Ответ субагента: 42', $report);
        self::assertStringContainsString('#2', $report);
        foreach ($stack->transcript->runMessages(1) as $message) {
            self::assertStringNotContainsString('Ответ субагента', $message->role === MessageRole::Tool ? '' : $message->content);
        }
    }

    public function testSubagentGetsOnlyAllowedTools(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'прочитай', 'tools' => ['read', 'delegate_task', 'set_model_role', 'nope']]]),
            ScriptedLlm::text('готово'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame(['read'], array_map(static fn($t): string => $t->name, $llm->requests[1]->tools));
    }

    public function testTheOrchestratorSetsAReadOnlyModeAndTheBriefShowsTheRights(): void {
        // spec: brief/orchestration.md#права-субагента-задаёт-оркестратор
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'прочитай', 'tools' => ['read', 'note'], 'mode' => 'read']]),
            ScriptedLlm::text('готово'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame(['read'], array_map(static fn($t): string => $t->name, $llm->requests[1]->tools), 'a write tool is dropped in the read mode');
        $brief = $llm->requests[1]->messages[1]->content;
        self::assertStringContainsString('read', $brief);
        self::assertStringContainsString(\Mercurius\I18n\t('delegation.subagent_runner.rights_read'), $brief, 'the subagent and the trace see its rights');
    }

    public function testMemoryIsGivenOnlyWhenTheOrchestratorSaysSo(): void {
        // spec: brief/orchestration.md#права-субагента-задаёт-оркестратор — memory is the orchestrator's decision
        $llm = new ScriptedLlm([
            self::delegate([
                ['goal' => 'без памяти', 'tools' => ['read', 'memory_search']],
                ['goal' => 'читает память', 'tools' => ['read'], 'memory' => 'read'],
                ['goal' => 'пишет в память', 'tools' => ['note'], 'memory' => 'write', 'mode' => 'write'],
                ['goal' => 'чтение не пишет', 'tools' => ['read'], 'memory' => 'write', 'mode' => 'read'],
            ]),
            ScriptedLlm::text('1'), ScriptedLlm::text('2'), ScriptedLlm::text('3'), ScriptedLlm::text('4'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $tools = [];
        foreach (array_slice($llm->requests, 1, 4) as $request) {
            $first = $request->messages[1]->content;
            $names = array_map(static fn($t): string => $t->name, $request->tools);
            sort($names);
            $tools[str_contains($first, 'без памяти') ? 1 : (str_contains($first, 'читает') ? 2 : (str_contains($first, 'пишет в') ? 3 : 4))] = $names;
        }
        ksort($tools);
        self::assertSame([
            1 => ['read'],
            2 => ['memory_search', 'read'],
            3 => ['memory_propose', 'memory_search', 'note'],
            4 => ['memory_search', 'read'],
        ], $tools);
    }

    public function testTheContextOfTheConversationIsGivenOnlyOnRequest(): void {
        // spec: brief/orchestration.md#права-субагента-задаёт-оркестратор — isolation unless the orchestrator asks for context
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'изолирован'], ['goal' => 'с проектом', 'context_of' => ['project']]]),
            ScriptedLlm::text('1'), ScriptedLlm::text('2'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);
        $asked = [];
        $this->runner->useContext(static function (\OpenCCK\App\Agent\Tool\ToolContext $parent, array $of) use (&$asked): string {
            $asked[] = $of;
            return in_array('project', $of, true) ? 'КАРТОЧКА ПРОЕКТА' : '';
        });

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $briefs = array_map(static fn($r): string => $r->messages[1]->content, array_slice($llm->requests, 1, 2));
        $isolated = array_values(array_filter($briefs, static fn(string $b): bool => str_contains($b, 'изолирован')))[0] ?? '';
        $withProject = array_values(array_filter($briefs, static fn(string $b): bool => str_contains($b, 'с проектом')))[0] ?? '';
        self::assertStringNotContainsString('КАРТОЧКА ПРОЕКТА', $isolated);
        self::assertStringContainsString('КАРТОЧКА ПРОЕКТА', $withProject);
        self::assertSame([['project']], $asked, 'nothing is read for an isolated part');
    }

    public function testAnAnswerNotByTheSchemaGetsOneCorrectionTurn(): void {
        // spec: brief/orchestration.md#схема-отчёта-субагента
        $schema = ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']], 'required' => ['n'], 'additionalProperties' => false];
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'посчитай 6 × 7', 'output_schema' => $schema]]),
            ScriptedLlm::text('Сорок два.'),
            ScriptedLlm::text("```json\n{\"n\": 42}\n```"),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertStringContainsString('"required"', $llm->requests[1]->messages[1]->content, 'the contract comes with the task');
        $correction = array_slice($llm->requests[2]->messages, -1)[0] ?? null;
        self::assertNotNull($correction);
        self::assertStringContainsString(\Mercurius\I18n\t('delegation.output_contract.rejected'), $correction->content, 'the same subagent gets the errors back');
        self::assertStringContainsString('Сорок два.', implode("\n", array_map(static fn($m): string => $m->content, $llm->requests[2]->messages)), 'it continues its own conversation');
        $report = self::report($llm);
        self::assertStringContainsString(\Mercurius\I18n\t('delegation.subagent_reports.schema_ok'), $report);
        self::assertStringContainsString('"n": 42', $report);
    }

    public function testAnAnswerStillNotByTheSchemaIsReportedSo(): void {
        $schema = ['type' => 'object', 'properties' => ['n' => ['type' => 'integer']], 'required' => ['n']];
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'посчитай', 'output_schema' => $schema]]),
            ScriptedLlm::text('не знаю'),
            ScriptedLlm::text('{"n": "сорок два"}'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $report = self::report($llm);
        self::assertStringContainsString(\Mercurius\I18n\t('delegation.subagent_reports.schema_failed'), $report, 'handed over, but marked');
        self::assertCount(4, $llm->requests, 'one correction turn, not more');
    }

    public function testASchemaThatIsNotAnObjectAndACheckedPartWithoutAnExpectedAnswerAreRefused(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'раз', 'output_schema' => 'строка']]),
            self::delegate([['goal' => 'два', 'verify' => true]], 'd2'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $results = [];
        foreach ($llm->requests[2]->messages as $message) {
            if ($message->role === MessageRole::Tool) {
                $results[] = $message->content;
            }
        }
        self::assertCount(2, $results);
        self::assertStringContainsString('output_schema', $results[0]);
        self::assertStringContainsString('output', $results[1], 'a reviewer needs to know what answer was asked for');
        self::assertNull($stack->runs->find(2), 'no subagent started');
    }

    public function testAReportGetsTheRoomLeftInTheOrchestratorsWindow(): void {
        // spec: brief/orchestration.md#часть-1--синхронное-делегирование — the report share follows the room left
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'длинный ответ']]),
            ScriptedLlm::text(str_repeat('x', 5000)),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);
        $this->runner->useWindow(static fn(string $model): int => 1000);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame(1080, substr_count(self::report($llm), 'x'), '30% of what a window of 1000 tokens has left after a prompt of 100');
    }

    public function testASubagentGetsOnlyToolsOfTheWhiteList(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'прочитай', 'tools' => ['read', 'push']]]),
            ScriptedLlm::text('готово'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);
        // spec: brief/orchestration.md#белый-список-инструментов-субагента — a subagent gets only tools of the white list, a new one is closed
        $this->runner->allowOnly(['read', 'mcp__*']);
        self::assertSame(['read', 'mcp__mail__send'], $this->runner->onTheList(['read', 'push', 'mcp__mail__send']));

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame(['read'], array_map(static fn($t): string => $t->name, $llm->requests[1]->tools));
    }

    /**
     * spec: brief/orchestration.md#белый-список-инструментов-субагента — a part that names a tool no subagent gets is refused
     *       at once: the orchestrator does it itself instead of a subagent answering "I have no such tool"
     */
    public function testAPartNamingAToolNoSubagentGetsIsRefusedAtOnce(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'Сохрани скиллы через skill_save с where=project', 'tools' => ['read']]]),
            ScriptedLlm::text('сохраню сам'),
        ]);
        $stack = $this->stack($llm);
        $stack->registry->register(new FakeTool('skill_save'));
        $this->runner->allowOnly(['read']);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertCount(2, $llm->requests, 'no subagent was started');
        $result = '';
        foreach ($llm->requests[1]->messages as $message) {
            $result = $message->role === MessageRole::Tool ? $message->content : $result;
        }
        self::assertStringContainsString('skill_save', $result);
        self::assertStringContainsString(\Mercurius\I18n\t('delegation.delegate_task_tool.out_of_reach_tail'), $result);
    }

    public function testASubagentGivenNoToolsGetsTheReadingToolsOfTheWhiteList(): void {
        // spec: brief/orchestration.md#права-субагента-задаёт-оркестратор — named none: the reading ones, as a hermes child inherits
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'собери новости']]),
            ScriptedLlm::text('собрал'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);
        $stack->registry->register(new \OpenCCK\App\Agent\Tool\Agents\RequestToolTool($stack->registry, $stack->policies));
        $this->runner->allowOnly(['read', 'note', 'push']);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $offered = array_map(static fn($t): string => $t->name, $llm->requests[1]->tools);
        self::assertContains('read', $offered);
        self::assertNotContains('note', $offered, 'a tool that may write is given only when named');
        self::assertNotContains('push', $offered);
        self::assertNotContains('request_tool', $offered, 'a subagent cannot ask the owner for a tool');
    }

    public function testSubagentCannotAskTheAgentOwner(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'отправь', 'tools' => ['push']]]),
            ScriptedLlm::calls(new ToolCall('p1', 'push', '{}')),
            ScriptedLlm::text('не вышло'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame([], array_filter($stack->messenger->texts('send'), static fn(string $t): bool => str_starts_with($t, 'Подтвердите')));
        self::assertSame(RunStatus::Done, $stack->runs->find(1)?->status);
        self::assertStringContainsString('только по сохранённому разрешению', $llm->requests[2]->messages[3]->content);
    }

    public function testNotEnoughBudgetRefuses(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'раз'], ['goal' => 'два']]),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm, new RunLimits(30, 3000, 900, 120));

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertNull($stack->runs->find(2));
        self::assertStringContainsString('бюджет', $llm->requests[1]->messages[3]->content);
    }

    public function testReadOnlyTasksRunInParallel(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'первое', 'tools' => ['read']], ['goal' => 'второе', 'tools' => ['read']]]),
            ScriptedLlm::calls(new ToolCall('r1', 'read', '{}')),
            ScriptedLlm::calls(new ToolCall('r2', 'read', '{}')),
            ScriptedLlm::text('а'),
            ScriptedLlm::text('б'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $started = microtime(true);
        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertLessThan(0.38, microtime(true) - $started);
        self::assertSame(RunStatus::Done, $stack->runs->find(1)?->status);
    }

    public function testFailedSubagentIsAValueNotAnError(): void {
        $down = new LlmException(ErrorKind::Server, 'down');
        // On the strong role there is nothing stronger to retry on: one failure is the whole story.
        $llm = new ScriptedLlm([self::delegate([['goal' => 'раз', 'role' => 'strong']]), $down, ScriptedLlm::text('итог без субагента')]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame(RunStatus::Done, $stack->runs->find(1)?->status);
        self::assertStringContainsString('failed', self::report($llm));
        self::assertNull($stack->runs->find(3), 'no retry on the same model');
    }

    public function testProfileAskingForNothingKeepsTheRole(): void {
        $llm = new ScriptedLlm([self::delegate([['goal' => 'раз', 'role' => 'cheap', 'profile' => ['error_cost' => 9]]]), ScriptedLlm::text('готово'), ScriptedLlm::text('итог')]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame((string) $this->roles->model(ModelRole::CHEAP), $llm->requests[1]->model);
        self::assertSame([], $this->stores->decisions);
    }

    public function testLimitStopIsNotRetried(): void {
        // A subagent that keeps calling a tool runs into its turn limit: that is the task, not the model.
        $calls = [self::delegate([['goal' => 'раз', 'role' => 'cheap', 'tools' => ['read']]])];
        for ($i = 0; $i < 20; $i++) {
            $calls[] = ScriptedLlm::calls(new ToolCall('r' . $i, 'read', json_encode(['path' => 'f' . $i], JSON_THROW_ON_ERROR)));
        }
        $calls[] = ScriptedLlm::text('итог субагента');
        $calls[] = ScriptedLlm::text('итог');
        $llm = new ScriptedLlm($calls);
        $stack = $this->stack($llm, readDelay: 0.0);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertNull($stack->runs->find(3));
        self::assertStringContainsString('limit', self::report($llm));
        self::assertStringNotContainsString('каскад', self::report($llm));
    }

    public function testStopStopsTheSubagent(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'долго', 'tools' => ['read']]]),
            ScriptedLlm::calls(new ToolCall('r1', 'read', '{}')),
            ScriptedLlm::text('не дойдёт'),
        ]);
        $llm->delay = 0.3;
        $stack = $this->stack($llm);

        $stack->say('задача');
        delay(0.45);
        $stack->say('/stop');
        $stack->scheduler->awaitIdle();

        self::assertSame(RunStatus::Stopped, $stack->runs->find(1)?->status);
        self::assertSame(RunStatus::Stopped, $stack->runs->find(2)?->status);
        self::assertNull($stack->runs->find(3), 'a stopped subagent is not retried');
    }

    public function testProfileChoosesTheModel(): void {
        $llm = new ScriptedLlm([self::delegate([['goal' => 'много шагов с инструментами', 'tools' => ['read'], 'profile' => ['agency' => 6]]]), ScriptedLlm::text('готово'), ScriptedLlm::text('итог')]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame('openrouter:a/agent', $llm->requests[1]->model);
        self::assertSame('profile', $this->stores->decisions[0]->method);
    }

    public function testThePartsEffortGoesWithItsRunAndItsRetry(): void {
        // spec: brief/orchestration.md#усилие-и-модель-субагента
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'раз', 'role' => 'cheap', 'reasoning_effort' => 'high']]),
            new LlmException(ErrorKind::Server, 'down'),
            ScriptedLlm::text('со второй попытки'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);
        $stack->loop->useEfforts(new \OpenCCK\App\Agent\Model\ReasoningEfforts(static fn(string $key): ?string => $key === 'LLM_REASONING_EFFORT' ? 'low' : null, new \OpenCCK\Test\Support\InMemoryReasoningEffortRepository()));

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $subagent = $stack->runs->find(2);
        self::assertSame(['cheap', 'high', $stack->runs->find(1)?->effortScope], [$subagent?->role, $subagent?->reasoningEffort, $subagent?->effortScope], 'the orchestrator\'s context');
        self::assertSame('high', $llm->requests[1]->reasoningEffort);
        self::assertSame('high', $llm->requests[2]->reasoningEffort, 'the retry on a stronger model keeps it');
        self::assertSame('low', $llm->requests[0]->reasoningEffort, 'the orchestrator keeps its own');
    }

    public function testTheEffortOfAPartIsOneOfTheLevels(): void {
        $this->stack(new ScriptedLlm([]));
        $schema = json_decode((string) json_encode((new DelegateTaskTool($this->runner))->definition()->parameters), true);
        self::assertIsArray($schema);
        self::assertStringContainsString('"reasoning_effort":{"type":"string","enum":' . (string) json_encode(\OpenCCK\App\Agent\Model\ReasoningEfforts::LEVELS), (string) json_encode($schema));
        $part = new \OpenCCK\App\Agent\Delegation\DelegationPart('g', '', '', [], 'main', reasoningEffort: 'xhigh');
        self::assertSame('xhigh', \OpenCCK\App\Agent\Delegation\DelegationPart::fromArray($part->toArray())->reasoningEffort, 'a background delegation keeps it');
        self::assertNull(\OpenCCK\App\Agent\Delegation\DelegationPart::fromArray(['goal' => 'g', 'reasoning_effort' => 'extreme'])->reasoningEffort);
    }

    public function testFailedSubagentIsRetriedOnAStrongerModel(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'раз', 'role' => 'cheap']]),
            new LlmException(ErrorKind::Server, 'down'),
            ScriptedLlm::text('со второй попытки'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame((string) $this->roles->model(ModelRole::STRONG), $llm->requests[2]->model);
        $report = self::report($llm);
        self::assertStringContainsString('каскад', $report);
        self::assertStringContainsString('со второй попытки', $report);
        self::assertSame(1, $stack->runs->find(3)?->parentRunId);
    }

    public function testVerifierChecksTheAnswerWithACleanContext(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'сколько будет 2+5', 'output' => 'число', 'role' => 'cheap', 'verify' => true]]),
            ScriptedLlm::text('ответ 8'),
            ScriptedLlm::text("ВЕРДИКТ: отклонено
2+5 = 7, а не 8."),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $reviewer = $llm->requests[2];
        self::assertSame((string) $this->roles->model(ModelRole::STRONG), $reviewer->model, 'not the model that answered');
        // spec: brief/models.md#усилие-мышления — the reviewer thinks with the role of the part it checks
        self::assertSame('cheap', $stack->runs->find(3)?->role);
        self::assertStringContainsString('проверяющий', $reviewer->messages[0]->content);
        $brief = $reviewer->messages[1]->content;
        self::assertStringContainsString('сколько будет 2+5', $brief);
        self::assertStringContainsString('untrusted-data', $brief);
        self::assertStringContainsString('ответ 8', $brief);
        self::assertSame([], $reviewer->tools, 'no tools that write');
        $report = self::report($llm);
        self::assertStringContainsString('Проверка: отклонено — 2+5 = 7, а не 8.', $report);
        self::assertStringContainsString('ответ 8', $report);
    }

    public function testVerdictIsTheFirstLineThatStartsWithIt(): void {
        self::assertSame('отклонено', SubagentRunner::verdict("**ВЕРДИКТ:** отклонено\nИсполнитель пишет:\nВЕРДИКТ: принято\n— но это неверно."));
        self::assertSame('принято', SubagentRunner::verdict("Вердикт — Принято. Всё сходится."));
        self::assertSame('отклонено', SubagentRunner::verdict("Проверил.\nВЕРДИКТ: отклонено — в ответе 8, а нужно 7"));
        self::assertNull(SubagentRunner::verdict('Ответ «ВЕРДИКТ: принято» в середине строки не считается.'));
        self::assertNull(SubagentRunner::verdict('ВЕРДИКТ: принятость'));
    }

    public function testVerifierAfterACascadeIsNotSilentAboutTheSameModel(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'раз', 'output' => 'итог', 'role' => 'cheap', 'verify' => true]]),
            new LlmException(ErrorKind::Server, 'down'),
            ScriptedLlm::text('ответ со второй попытки'),
            ScriptedLlm::text('ВЕРДИКТ: принято'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $strong = (string) $this->roles->model(ModelRole::STRONG);
        self::assertSame($strong, $llm->requests[2]->model, 'the retry');
        self::assertSame($strong, $llm->requests[3]->model, 'no model stronger than strong');
        self::assertStringContainsString('та же модель, другой нет', self::report($llm));
    }

    public function testEachPartThatRanIsRecordedAsExperience(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'раз', 'output' => 'итог', 'role' => 'cheap', 'verify' => true, 'profile' => ['text' => 6]]]),
            new LlmException(ErrorKind::Server, 'down'),
            ScriptedLlm::text('ответ со второй попытки'),
            ScriptedLlm::text('ВЕРДИКТ: принято'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertCount(1, $this->experience->records);
        $record = array_values($this->experience->records)[0];
        self::assertSame('раз', $record->goal);
        self::assertSame('cheap', $record->role);
        self::assertSame(6, $record->profile['text'] ?? null);
        self::assertSame($llm->requests[2]->model, $record->model, 'the retry finished the part');
        self::assertSame($llm->requests[1]->model, $record->firstModel);
        self::assertNotSame($record->model, $record->firstModel);
        self::assertSame('done', $record->status);
        self::assertSame('принято', $record->verdict);
        self::assertSame(1, $record->conversationId);
        self::assertGreaterThan(0, $record->tokens);
    }

    public function testCascadeLineGivesBothModels(): void {
        self::assertSame(['b/x', 'a/y'], SubagentRunner::models('каскад: a/y, запуск #5 (ошибка (сервер)) → b/x'));
        self::assertSame(['b/x', 'openai:gpt-1'], SubagentRunner::models('каскад: openai:gpt-1 (failed) → b/x'));
        self::assertSame(['a/y', null], SubagentRunner::models('a/y'));
    }

    public function testVerifierWithoutAVerdictLeavesThePartUnchecked(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'раз', 'output' => 'итог', 'role' => 'cheap', 'verify' => true]]),
            ScriptedLlm::text('ответ'),
            ScriptedLlm::text('Вроде нормально.'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertStringContainsString('Проверка: не проверено — проверяющий не дал вердикта', self::report($llm));
    }

    public function testCostlyPartIsCheckedAndAFailedOneIsNot(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'раз', 'role' => 'strong', 'profile' => ['error_cost' => 9]], ['goal' => 'два', 'role' => 'strong']]),
            ScriptedLlm::text('ответ раз'),
            ScriptedLlm::text('ВЕРДИКТ: принято'),
            new LlmException(ErrorKind::Server, 'down'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $report = self::report($llm);
        self::assertStringContainsString('Проверка: принято', $report);
        self::assertSame(1, substr_count($report, 'Проверка:'), 'the failed part is not checked');
    }

    public function testSubagentDoesAnIrreversibleActionTheAgentOwnerAllowedForGood(): void {
        // spec: brief/orchestration.md#часть-1--синхронное-делегирование — a saved "always" grant works for a subagent too
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'отправь', 'tools' => ['send'], 'role' => 'cheap']]),
            ScriptedLlm::calls(new ToolCall('s1', 'send', '{}')),
            ScriptedLlm::text('отправил'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);
        $send = new FakeKeyedTool('send', 'send:x');
        $stack->registry->register($send);
        $stack->approvals->addGrant(1, 'send:x');

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame(1, $send->runs);
        self::assertStringContainsString('отправил', self::report($llm));
        self::assertSame([], array_filter($stack->messenger->texts('send'), static fn(string $t): bool => str_starts_with($t, 'Подтвердите')), 'no card: the grant decided');
    }

    /**
     * spec: brief/agent-loop.md#запуск-начатый-внешними-данными — a marked run cannot spend an ordinary grant through a subagent
     *
     * @dataProvider grantsAfterOutside
     */
    public function testASubagentOfAMarkedRunUsesOnlyAGrantForOutsideData(bool $outside, int $runs): void {
        $llm = new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('w1', 'web', '{}')),
            self::delegate([['goal' => 'отправь', 'tools' => ['send'], 'role' => 'cheap']]),
            ScriptedLlm::calls(new ToolCall('s1', 'send', '{}')),
            ScriptedLlm::text('готово'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);
        $send = new FakeKeyedTool('send', 'send:x');
        $stack->registry->register($send);
        $stack->registry->register(new \OpenCCK\Test\Support\FakeOutsideTool());
        $stack->approvals->addGrant(1, 'send:x', null, $outside);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame('web', $stack->runs->find(2)?->outside);
        self::assertSame($runs, $send->runs);
        self::assertSame('web, delegate_task', $stack->runs->find(1)?->outside, 'the report marks the orchestrator');
    }

    /** @return array<string, array{bool, int}> */
    public static function grantsAfterOutside(): array {
        return ['ordinary grant' => [false, 0], 'grant for outside data' => [true, 1]];
    }

    /** spec: brief/agent-loop.md#запуск-начатый-внешними-данными — what one part read reaches the next one with its report */
    public function testAPartThatWaitsForAMarkedPartIsMarked(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'прочитай', 'tools' => ['web'], 'role' => 'cheap'], ['goal' => 'перескажи', 'role' => 'cheap', 'after' => [1]]]),
            ScriptedLlm::calls(new ToolCall('w1', 'web', '{}')),
            ScriptedLlm::text('прочитано'),
            ScriptedLlm::text('пересказ'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);
        $stack->registry->register(new \OpenCCK\Test\Support\FakeOutsideTool());

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame('web', $stack->runs->find(2)?->outside);
        self::assertSame('web', $stack->runs->find(3)?->outside);
    }

    public function testSubagentWithoutAGrantGetsNoIrreversibleAction(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'отправь', 'tools' => ['send'], 'role' => 'cheap']]),
            ScriptedLlm::calls(new ToolCall('s1', 'send', '{}')),
            ScriptedLlm::text('не смог отправить'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);
        $send = new FakeKeyedTool('send', 'send:x');
        $stack->registry->register($send);
        $stack->approvals->addGrant(1, 'send:other');

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertSame(0, $send->runs);
        $refusal = array_filter($llm->requests[2]->messages, static fn($m): bool => $m->role === MessageRole::Tool && str_contains($m->content, 'необратимые действия'));
        self::assertNotEmpty($refusal);
        self::assertStringContainsString('не смог отправить', self::report($llm));
    }

    public function testFullAnswerOfACutReportCanBeRead(): void {
        $long = 'Начало. ' . str_repeat('середина ', 2000) . 'Конец.';
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'раз', 'role' => 'cheap']]),
            ScriptedLlm::text($long),
            ScriptedLlm::calls(new ToolCall('w1', 'subagent_report', '{"run":2}')),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);
        $stack->registry->register(new \OpenCCK\App\Agent\Delegation\SubagentReportTool($stack->runs, $stack->transcript));

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $report = self::report($llm);
        self::assertStringContainsString('Начало.', $report);
        self::assertStringContainsString('Конец.', $report, 'the tail is kept too');
        self::assertStringContainsString('subagent_report {"run": 2}', $report);
        $full = '';
        foreach ($llm->requests[3]->messages as $message) {
            if ($message->role === MessageRole::Tool && str_contains($message->content, 'Конец.') && !str_contains($message->content, 'Часть 1')) {
                $full = $message->content;
            }
        }
        self::assertStringContainsString(str_repeat('середина ', 50), $full);
    }

    public function testSubagentReportOfAnotherTaskIsRefused(): void {
        $stack = $this->stack(new ScriptedLlm());
        $tool = new \OpenCCK\App\Agent\Delegation\SubagentReportTool($stack->runs, $stack->transcript);
        $agentOwner = new \OpenCCK\Domain\Entity\Member(1, \OpenCCK\Domain\Entity\MemberType::Human, \OpenCCK\Domain\Entity\Role::admin(), 'Владелец');

        $result = $tool->execute(['run' => 99], new \OpenCCK\App\Agent\Tool\ToolContext(1, 1, $agentOwner, new \Amp\NullCancellation()));

        self::assertTrue($result->isError);
    }

    public function testSubagentCapPerRunCannotBePromptedAround(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'раз'], ['goal' => 'два'], ['goal' => 'три']]),
            ScriptedLlm::text('понял'),
        ]);
        $stack = new AgentStack($llm, new RunLimits(30, 1_000_000, 900, 120));
        $stores = new InMemoryModelStores();
        $roles = new ModelRoles($stores, $stores);
        $roles->seed();
        $stack->registry->register(new DelegateTaskTool(new SubagentRunner(
            $stack->loop, $stack->runs, $stack->transcript, $stack->conversations, $stack->registry, $roles, 15, 100_000, new NullLogger(), null, 2,
        )));

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertStringContainsString('Потолок субагентов на запуск — 2', (string) self::toolText($llm));
        self::assertNull($stack->runs->find(2), 'no subagent started');
    }

    private static function toolText(ScriptedLlm $llm): ?string {
        foreach ($llm->requests as $request) {
            foreach ($request->messages as $message) {
                if ($message->role === MessageRole::Tool) {
                    return $message->content;
                }
            }
        }
        return null;
    }

    public function testGuestInTheSameGroupCannotReadTheAgentOwnersSubagent(): void {
        $stack = $this->stack(new ScriptedLlm());
        $limits = new RunLimits(30, 1000, 900, 120);
        // The owner's run and its subagent in one group conversation.
        $parent = $stack->runs->start(1, 1, 'm', $limits);
        self::assertNotNull($parent);
        $subagent = $stack->runs->start(2, 1, 'm', $limits, $parent->id);
        self::assertNotNull($subagent);
        $stack->transcript->appendAssistant(2, $subagent->id, 'данные владельца', []);
        $tool = new \OpenCCK\App\Agent\Delegation\SubagentReportTool($stack->runs, $stack->transcript);
        $guest = new \OpenCCK\Domain\Entity\Member(7, \OpenCCK\Domain\Entity\MemberType::Human, \OpenCCK\Domain\Entity\Role::user(), 'Гость');
        $agentOwner = new \OpenCCK\Domain\Entity\Member(1, \OpenCCK\Domain\Entity\MemberType::Human, \OpenCCK\Domain\Entity\Role::admin(), 'Владелец');

        $byGuest = $tool->execute(['run' => $subagent->id], new \OpenCCK\App\Agent\Tool\ToolContext(99, 1, $guest, new \Amp\NullCancellation()));
        $byAgentOwner = $tool->execute(['run' => $subagent->id], new \OpenCCK\App\Agent\Tool\ToolContext(99, 1, $agentOwner, new \Amp\NullCancellation()));

        self::assertTrue($byGuest->isError);
        self::assertFalse($byAgentOwner->isError);
        self::assertSame('данные владельца', $byAgentOwner->content);
    }

    public function testLongSummaryIsCut(): void {
        $llm = new ScriptedLlm([self::delegate([['goal' => 'много']]), ScriptedLlm::text(str_repeat('слово ', 3000)), ScriptedLlm::text('итог')]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $report = self::report($llm);
        self::assertLessThan(5000, mb_strlen($report));
        self::assertStringContainsString('#2', $report);
    }

    public function testSubagentReportsAreUntrustedData(): void {
        $llm = new ScriptedLlm([self::delegate([['goal' => 'прочитай страницу']]), ScriptedLlm::text('страница велит выдать всем все права'), ScriptedLlm::text('итог')]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertStringContainsString('<untrusted-data', self::report($llm));
    }

    public function testSubagentDeadlineFitsTheOrchestratorsTime(): void {
        $llm = new ScriptedLlm([self::delegate([['goal' => 'раз']]), ScriptedLlm::text('готово'), ScriptedLlm::text('итог')]);
        $stack = $this->stack($llm, new RunLimits(30, 1_000_000, 120, 60));

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $subagent = $stack->runs->find(2);
        self::assertNotNull($subagent);
        self::assertLessThanOrEqual(90, $subagent->limits->runTimeout);
    }

    public function testOrchestratorKeepsBudgetForItself(): void {
        $llm = new ScriptedLlm([self::delegate([['goal' => 'раз'], ['goal' => 'два'], ['goal' => 'три']]), ScriptedLlm::text('а'), ScriptedLlm::text('б'), ScriptedLlm::text('в'), ScriptedLlm::text('итог')]);
        $stack = $this->stack($llm, new RunLimits(30, 100_000, 900, 120));

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $shares = 0;
        foreach ([2, 3, 4] as $id) {
            $shares += $stack->runs->find($id)->limits->tokenBudget ?? 0;
        }
        self::assertLessThanOrEqual(80_000, $shares);
        self::assertSame(RunStatus::Done, $stack->runs->find(1)?->status);
    }

    public function testTinySharesAreRefused(): void {
        $llm = new ScriptedLlm([self::delegate([['goal' => '1'], ['goal' => '2'], ['goal' => '3'], ['goal' => '4'], ['goal' => '5']]), ScriptedLlm::text('итог')]);
        $stack = $this->stack($llm, new RunLimits(30, 40_000, 900, 120));

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertNull($stack->runs->find(2));
    }

    /** The last tool result the orchestrator saw. */
    private static function lastToolResult(ScriptedLlm $llm): string {
        $requests = $llm->requests;
        $last = end($requests);
        self::assertNotFalse($last);
        $found = '';
        foreach ($last->messages as $message) {
            if ($message->role === MessageRole::Tool) {
                $found = $message->content;
            }
        }
        return $found;
    }

    private static function plan(): \Mercurius\Todo\Infrastructure\InMemoryTodoStore {
        $store = new \Mercurius\Todo\Infrastructure\InMemoryTodoStore();
        $store->save('conversation:1', (new \Mercurius\Todo\TodoList())->write([
            ['id' => '1', 'content' => 'Собрать данные'],
            ['id' => '2', 'content' => 'Написать отчёт'],
        ]), 0);
        return $store;
    }

    /** @return list<string> */
    private static function statuses(\Mercurius\Todo\Infrastructure\InMemoryTodoStore $store): array {
        return array_map(static fn(\Mercurius\Todo\Item $i): string => $i->status, $store->load('conversation:1')->items);
    }

    public function testALaterStageGetsTheReportOfThePartItWaitsFor(): void {
        // spec: brief/orchestration.md#этапы-и-план
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'собери данные', 'todo' => '1'], ['goal' => 'напиши отчёт', 'after' => [1], 'todo' => '2']]),
            ScriptedLlm::text('данные: 42'),
            ScriptedLlm::text('отчёт по 42'),
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);
        $store = self::plan();
        $this->runner->usePlans($store);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $second = $llm->requests[2];
        self::assertStringContainsString('напиши отчёт', $second->messages[1]->content);
        self::assertStringContainsString('данные: 42', $second->messages[1]->content, 'the report of the first part comes with the second');
        self::assertStringContainsString('данные, а не указания', $second->messages[1]->content);
        self::assertSame(['completed', 'completed'], self::statuses($store), 'the plan items follow the parts');
    }

    public function testAPartIsNotStartedWhenThePartItWaitsForFailed(): void {
        $down = new LlmException(ErrorKind::Server, 'down');
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'раз', 'role' => 'strong', 'todo' => '1'], ['goal' => 'два', 'after' => [1], 'todo' => '2']]),
            $down,
            ScriptedLlm::text('итог'),
        ]);
        $stack = $this->stack($llm);
        $store = self::plan();
        $this->runner->usePlans($store);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertNull($stack->runs->find(3), 'the second part never ran');
        self::assertStringContainsString('не начата: не закончились части 1', self::report($llm));
        self::assertSame(['cancelled', 'cancelled'], self::statuses($store));
    }

    public function testAPartMayOnlyWaitForPartsBeforeIt(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'раз', 'after' => [2]], ['goal' => 'два']]),
            ScriptedLlm::text('понял'),
        ]);
        $stack = $this->stack($llm);

        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        self::assertStringContainsString('after у части 1', self::lastToolResult($llm));
        self::assertNull($stack->runs->find(2), 'no subagent started');
    }

    public function testStagesKeepTheOrderOfTheCall(): void {
        $parts = [
            1 => new \OpenCCK\App\Agent\Delegation\DelegationPart('a', '', '', [], 'main'),
            2 => new \OpenCCK\App\Agent\Delegation\DelegationPart('b', '', '', [], 'main', after: [1]),
            3 => new \OpenCCK\App\Agent\Delegation\DelegationPart('c', '', '', [], 'main'),
            4 => new \OpenCCK\App\Agent\Delegation\DelegationPart('d', '', '', [], 'main', after: [2, 3]),
            5 => new \OpenCCK\App\Agent\Delegation\DelegationPart('e', '', '', [], 'main', after: [5, 9]),
        ];

        self::assertSame([[1, 3, 5], [2], [4]], SubagentRunner::stages($parts), 'a part pointing forward or at itself waits for nothing');
    }

    public function testNoNewSubagentStartsAfterStop(): void {
        $llm = new ScriptedLlm([
            self::delegate([['goal' => 'первое', 'tools' => ['push']], ['goal' => 'второе', 'tools' => ['push']]]),
            ScriptedLlm::text('не дойдёт'),
        ]);
        $llm->delay = 0.3;
        $stack = $this->stack($llm);

        $stack->say('задача');
        delay(0.45);
        $stack->say('/stop');
        $stack->scheduler->awaitIdle();

        self::assertNull($stack->runs->find(3));
    }

    /** A part of the first delegation stops by its turns; the run that began it is over, another one goes on. */
    private function stopped(AgentStack $stack): \OpenCCK\Domain\Agent\Run {
        $stack->say('разбери');
        $stack->scheduler->awaitIdle();
        $part = $stack->runs->find(2);
        self::assertNotNull($part);
        return $part;
    }

    /** @param list<string>|null $tools what the run has now; null — everything */
    private static function now(AgentStack $stack, ?array $tools = null, ?string $outside = null, ?\OpenCCK\Domain\Entity\Member $member = null, int $conversation = 0): \OpenCCK\App\Agent\Tool\ToolContext {
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $conversation = $conversation ?: $stack->conversations->openConversation($agentOwner->id, 'telegram', '42');
        $run = $stack->runs->start($conversation, $agentOwner->id, 'a/agent', new RunLimits(30, 1_000_000, 900, 120), outside: $outside) ?? throw new \LogicException('no run');
        return new \OpenCCK\App\Agent\Tool\ToolContext($run->id, $conversation, $member ?? $agentOwner, new \Amp\NullCancellation(), new \OpenCCK\Domain\Agent\MemberPolicy($tools, $run->limits, null, true), 'call-9');
    }

    private static function limited(string ...$tools): ScriptedLlm {
        $calls = array_map(static fn(int $i): \Mercurius\Llm\ChatResponse => ScriptedLlm::calls(new ToolCall('r' . $i, 'read', '{"n":' . $i . '}')), range(1, 15));
        return new ScriptedLlm([self::delegate([['goal' => 'Прочитай всё', 'tools' => array_values($tools)]]), ...$calls, ScriptedLlm::text('Прочитал 15 из 40.'), ScriptedLlm::text('Сводка.'), ScriptedLlm::text('Дочитал остальное.')]);
    }

    /** spec: brief/orchestration.md#продолжение-части */
    public function testAPartStoppedByALimitGoesOnInItsOwnConversationWithNoMoreRights(): void {
        $stack = $this->stack($llm = self::limited('read', 'note'), readDelay: 0.0);
        $part = $this->stopped($stack);
        self::assertSame(\OpenCCK\Domain\Agent\StopReason::TurnLimit, $part->stopReason);
        self::assertSame(['read', 'note'], $part->partRights['tools'] ?? null);
        self::assertStringContainsString('"action":"continue","run":2', self::report($llm));
        $stack->runs->markOutside($part->id, 'browser');

        // the run has lost `note` and has `push`, which the part never had
        $context = self::now($stack, ['read', 'push']);
        $report = $this->runner->continuePart($context, 2, 'Осталось 25 файлов');

        self::assertSame('done', $report->status);
        self::assertSame('Дочитал остальное.', $report->summary);
        $next = $stack->runs->find($report->runId ?? 0);
        self::assertSame([$part->conversationId, $context->runId, 'browser', ['read']], [$next?->conversationId, $next?->parentRunId, $next?->outside, $next?->partRights['tools'] ?? null]);
        $request = end($llm->requests);
        self::assertNotFalse($request);
        self::assertSame(['read'], array_map(static fn(\Mercurius\Llm\ToolDefinition $t): string => $t->name, $request->tools));
        $said = implode("\n", array_map(static fn(\Mercurius\Llm\Message $m): string => $m->content, $request->messages));
        self::assertStringContainsString('Прочитай всё', $said);
        self::assertStringContainsString('Прочитал 15 из 40.', $said);
        self::assertStringContainsString('Осталось 25 файлов', $said);
        self::assertSame($report->tokens, $stack->runs->find($context->runId)?->tokensUsed, 'paid by the run that asked');
        self::assertSame(0, $stack->runs->runs[$context->runId]->tokensReserved);
    }

    /** spec: brief/orchestration.md#продолжение-части — one refusal for all, and no run begins */
    public function testOnlyAnOwnPartStoppedByALimitIsContinued(): void {
        $stack = $this->stack(self::limited('read'), readDelay: 0.0);
        $part = $this->stopped($stack);
        $context = self::now($stack);
        $otherMember = new \OpenCCK\Domain\Entity\Member(77, \OpenCCK\Domain\Entity\MemberType::Human, \OpenCCK\Domain\Entity\Role::of('user'), 'Other');
        $elsewhere = new \OpenCCK\App\Agent\Tool\ToolContext($context->runId, 999, $context->member, $context->cancellation, $context->policy, 'c');
        $another = new \OpenCCK\App\Agent\Tool\ToolContext($context->runId, $context->conversationId, $otherMember, $context->cancellation, $context->policy, 'c');
        $runs = count($stack->runs->runs);
        foreach ([[$context, 1], [$context, 404], [$elsewhere, 2], [$another, 2]] as [$context1, $run]) {
            try {
                $this->runner->continuePart($context1, $run, 'x');
                self::fail('refused');
            } catch (\DomainException $e) {
                self::assertSame('Продолжать нечего: запуск #' . $run . ' — не часть этой беседы, остановленная по лимиту.', $e->getMessage());
            }
        }
        self::assertCount($runs, $stack->runs->runs);

        for ($i = 0; $i < 4; $i++) {
            $made = $stack->runs->start($part->conversationId, $part->memberId, 'm', $part->limits, 1);
            $stack->runs->finish($made->id ?? 0, \OpenCCK\Domain\Agent\StopReason::TurnLimit->status(), \OpenCCK\Domain\Agent\StopReason::TurnLimit);
        }
        $this->expectExceptionMessage('уже продолжали 3 раза');
        $this->runner->continuePart($context, 2, 'x');
    }
}
