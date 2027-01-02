<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\MessageRole;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Domain\Agent\StoredToolCall;
use OpenCCK\Domain\Agent\ToolCallStatus;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\RunRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;

use function Amp\async;
use function Amp\Future\await;

/**
 * Behaviour every run store must have. The in-memory fakes run it locally, PostgreSQL — on the server,
 * so the fakes cannot drift from the database.
 */
abstract class RunStoreContract extends AsyncTestCase {
    protected RunRepository $runs;
    protected TranscriptRepository $transcript;
    protected ConversationRepository $conversations;
    protected int $memberId;
    protected int $conversationId;

    private static function limits(int $budget = 100): RunLimits {
        return new RunLimits(30, $budget, 900, 120);
    }

    private function startRun(int $budget = 100): int {
        $run = $this->runs->start($this->conversationId, $this->memberId, 'm/x', self::limits($budget));
        self::assertNotNull($run);
        return $run->id;
    }

    private function fetchRun(int $id): Run {
        $run = $this->runs->find($id);
        self::assertNotNull($run);
        return $run;
    }

    private static function call(string $id, int $position, DangerClass $danger = DangerClass::Read, ToolCallStatus $status = ToolCallStatus::Pending): StoredToolCall {
        return new StoredToolCall($id, $position, 'fake', ['q' => $id], '{"q":"' . $id . '"}', $danger, $status);
    }

    public function testChildRunsAreCounted(): void {
        $parent = $this->startRun();
        $this->runs->finish($parent, RunStatus::Done, StopReason::Answered);
        self::assertSame(0, $this->runs->childCount($parent));

        $child = $this->runs->start($this->conversationId, $this->memberId, 'm/w', self::limits(), $parent);
        self::assertNotNull($child);

        self::assertSame(1, $this->runs->childCount($parent));
    }

    /** spec: brief/agent-loop.md#начало-истории */
    public function testHistoryStartsArePinnedWhereTheWindowStands(): void {
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->transcript->appendUser($this->conversationId, null, 'm' . $i);
        }
        $this->forgetStart();
        self::assertNull($this->conversations->compaction($this->conversationId)->historyStart);

        self::assertSame(1, $this->conversations->pinHistoryStarts(3));
        self::assertSame($ids[1], $this->conversations->compaction($this->conversationId)->historyStart);
        $this->transcript->appendUser($this->conversationId, null, 'm5');
        self::assertSame(0, $this->conversations->pinHistoryStarts(3), 'a pinned start does not move');

        $this->forgetStart();
        $this->conversations->pinHistoryStarts(40);
        self::assertSame(0, $this->conversations->compaction($this->conversationId)->historyStart, 'a short conversation begins at its first message');

        $this->forgetStart();
        $this->conversations->saveSummary($this->conversationId, 's', $ids[3]);
        $this->conversations->pinHistoryStarts(1);
        $compaction = $this->conversations->compaction($this->conversationId);
        self::assertSame($ids[4], $compaction->historyStart, 'the window is counted from the summary');
        self::assertSame($ids[4], $compaction->after());
        self::assertSame(\OpenCCK\Domain\Agent\Compaction::HISTORY_CAP, $compaction->limit(40));
    }

    /** The conversation as it was opened before the history was pinned. */
    abstract protected function forgetStart(): void;

    /** spec: brief/agent-loop.md#происхождение-контекста */
    public function testTheOriginsOfTheContextNameItsPeopleAndOutsideSources(): void {
        $first = $this->startRun();
        $old = $this->transcript->appendUser($this->conversationId, $first, 'a', null, new \OpenCCK\Domain\Agent\MessageView('member', [], [0, 7]));
        $this->runs->markOutside($first, 'group chat');
        $this->runs->markOutside($first, 'web_read');
        $this->runs->finish($first, RunStatus::Done, StopReason::Answered);
        $second = $this->startRun();
        $this->transcript->appendUser($this->conversationId, $second, 'b');
        $this->runs->narrow($second, 9);
        $this->runs->markOutside($second, 'media');

        $all = $this->transcript->contextOrigins($this->conversationId, 0);
        self::assertEqualsCanonicalizing([$this->memberId, 0, 7, 9], $all->members);
        self::assertEqualsCanonicalizing(['web_read', 'media'], $all->outside, 'the mark of a group is not inherited');

        $late = $this->transcript->contextOrigins($this->conversationId, $old);
        self::assertEqualsCanonicalizing([$this->memberId, 9], $late->members);
        self::assertSame(['media'], $late->outside);
    }

    public function testOutsideSourcesAreKeptOnTheRun(): void {
        $id = $this->startRun();
        self::assertNull($this->runs->find($id)?->outside);

        $this->runs->markOutside($id, 'web_read');
        $this->runs->markOutside($id, 'web_read');
        $this->runs->markOutside($id, 'browser');

        self::assertSame('web_read, browser', $this->runs->find($id)?->outside);
    }

    public function testRunMayStartWithOutsideData(): void {
        $run = $this->runs->start($this->conversationId, $this->memberId, 'm/x', self::limits(), null, 'group chat');

        self::assertNotNull($run);
        self::assertSame('group chat', $run->outside);
        self::assertSame('group chat', $this->runs->find($run->id)?->outside);
    }

    public function testStartRefusesSecondActiveRun(): void {
        $this->startRun();

        self::assertNull($this->runs->start($this->conversationId, $this->memberId, 'm/x', self::limits()));
    }

    public function testFinishedRunFreesTheConversation(): void {
        $id = $this->startRun();
        $this->runs->finish($id, RunStatus::Done, StopReason::Answered);

        self::assertNull($this->runs->active($this->conversationId));
        $run = $this->fetchRun($id);
        self::assertSame(RunStatus::Done, $run->status);
        self::assertSame(StopReason::Answered, $run->stopReason);
        self::assertNotNull($this->runs->start($this->conversationId, $this->memberId, 'm/x', self::limits()));
    }

    public function testReserveRefusesBeyondBudget(): void {
        $id = $this->startRun(100);

        self::assertTrue($this->runs->reserve($id, 60));
        self::assertFalse($this->runs->reserve($id, 50));
        self::assertSame(60, $this->fetchRun($id)->tokensReserved);
    }

    public function testConcurrentReservesNeverOverspend(): void {
        $id = $this->startRun(100);
        $results = await(array_map(fn(int $i) => async(fn(): bool => $this->runs->reserve($id, 20)), range(1, 10)));

        self::assertSame(5, count(array_filter($results)));
    }

    public function testSettleReplacesReservation(): void {
        $id = $this->startRun(100);
        $this->runs->reserve($id, 60);
        $this->runs->settle($id, 60, 25, 20);

        $run = $this->fetchRun($id);
        self::assertSame(0, $run->tokensReserved);
        self::assertSame(25, $run->tokensUsed);
        self::assertSame(1, $run->turns);
        self::assertSame(20, $run->promptAnchor);
        self::assertTrue($this->runs->reserve($id, 75));
    }

    public function testActiveTimeAndWarningAreKept(): void {
        $id = $this->startRun();
        $this->runs->addActiveTime($id, 1500);
        $this->runs->addActiveTime($id, 500);
        $this->runs->markWarned($id);

        self::assertSame(2000, $this->fetchRun($id)->activeMs);
        self::assertTrue($this->fetchRun($id)->warned);
    }

    public function testTheModelSwitchedToIsKeptOnTheRun(): void {
        $id = $this->startRun();
        self::assertNull($this->fetchRun($id)->fallbackModel);

        $this->runs->switchModel($id, 'openrouter:z-ai/glm-5.3');

        self::assertSame('openrouter:z-ai/glm-5.3', $this->fetchRun($id)->fallbackModel);
    }

    public function testTheLoopGuardHistoryIsKeptOnTheRun(): void {
        $id = $this->startRun();
        self::assertSame([], $this->fetchRun($id)->loopHistory);

        $this->runs->saveLoopHistory($id, ['a1', 'b2']);

        self::assertSame(['a1', 'b2'], $this->fetchRun($id)->loopHistory);
    }

    public function testPausedRunIsActiveButNotUnfinished(): void {
        $id = $this->startRun();
        $this->runs->setStatus($id, RunStatus::WaitingApproval);

        self::assertSame($id, $this->runs->active($this->conversationId)?->id);
        self::assertSame([], $this->runs->unfinished());
        $this->runs->setStatus($id, RunStatus::Running);
        self::assertSame(RunStatus::Running, $this->fetchRun($id)->status);
    }

    public function testTransitionHappensOnlyFromTheExpectedStatus(): void {
        $id = $this->startRun();
        $this->runs->setStatus($id, RunStatus::WaitingApproval);

        self::assertContains($id, array_map(static fn($r) => $r->id, $this->runs->waitingApproval()));
        self::assertSame(RunStatus::Running, $this->runs->transition($id, RunStatus::WaitingApproval, RunStatus::Running)?->status);
        self::assertNull($this->runs->transition($id, RunStatus::WaitingApproval, RunStatus::Stopped));
        self::assertSame(RunStatus::Running, $this->fetchRun($id)->status);
        self::assertNotContains($id, array_map(static fn($r) => $r->id, $this->runs->waitingApproval()));
    }

    public function testAwaitingCallIsStillPending(): void {
        $id = $this->startRun();
        $this->transcript->appendAssistant($this->conversationId, $id, '', [self::call('c1', 0, DangerClass::Irreversible)]);
        $this->transcript->setCallStatus($id, 'c1', ToolCallStatus::AwaitingApproval);

        self::assertSame(ToolCallStatus::AwaitingApproval, $this->transcript->pendingCalls($id)[0]->status);
    }

    public function testACallThroughTheBridgeComesBackAsTheModelMadeIt(): void {
        // spec: brief/skills-mcp.md#mcp-ресурсы-и-поиск-инструментов — a call of tool_call keeps the arguments of its
        //       tool in the row and the call as the model made it in the history: a resume needs the name it carries
        $id = $this->startRun();
        $this->transcript->appendAssistant($this->conversationId, $id, '', [
            new StoredToolCall('b1', 0, 'tool_call', ['text' => 'x'], '{"name":"mcp_notes_add","arguments":{"text":"x"}}', DangerClass::Write, ToolCallStatus::Pending),
        ]);
        $this->transcript->setCallStatus($id, 'b1', ToolCallStatus::AwaitingApproval);

        $pending = $this->transcript->pendingCalls($id)[0];
        self::assertSame('tool_call', $pending->name);
        self::assertSame(['text' => 'x'], $pending->args);
        self::assertSame(['name' => 'mcp_notes_add', 'arguments' => ['text' => 'x']], json_decode($pending->argumentsJson, true));
    }

    public function testTheSignatureOfACallComesBackWithTheHistory(): void {
        // spec: packages/llm/BRIEF.md#gemini-и-vertex — the signature of a call is kept with the history and goes back with it
        $id = $this->startRun();
        $this->transcript->appendAssistant($this->conversationId, $id, '', [
            new StoredToolCall('s1', 0, 'fake', ['q' => 'a'], '{"q":"a"}', DangerClass::Read, ToolCallStatus::Done, 'SIG-1'),
            new StoredToolCall('s2', 1, 'fake', ['q' => 'b'], '{"q":"b"}', DangerClass::Read, ToolCallStatus::Done),
        ]);

        $calls = array_merge(...array_map(static fn(\Mercurius\Llm\Message $m): array => $m->toolCalls, $this->transcript->runMessages($id)));

        self::assertSame(['SIG-1', null], array_map(static fn(\Mercurius\Llm\ToolCall $c): ?string => $c->signature, $calls));
    }

    public function testTheReasoningOfATurnWithCallsComesBackWithTheHistory(): void {
        // spec: brief/models.md#мышление-и-рассуждение-kimi — Kimi wants the reasoning of a turn with tool calls back
        $id = $this->startRun();
        $this->transcript->appendAssistant($this->conversationId, $id, '', [self::call('r1', 0, DangerClass::Read)], 'I should look');
        $this->transcript->appendAssistant($this->conversationId, $id, '', [self::call('r2', 0, DangerClass::Read)]);

        $assistant = array_values(array_filter($this->transcript->runMessages($id), static fn(\Mercurius\Llm\Message $m): bool => $m->toolCalls !== []));

        self::assertSame(['I should look', ''], array_map(static fn(\Mercurius\Llm\Message $m): string => $m->reasoning, $assistant));
    }

    /** spec: brief/memory.md#забывание */
    public function testAForgottenTextLeavesThePreviewsOfResults(): void {
        $id = $this->startRun();
        $this->transcript->appendAssistant($this->conversationId, $id, '', [new StoredToolCall('m2', 0, 'memory_search', [], '{}', DangerClass::Read, ToolCallStatus::Done)]);
        $text = '#7 сейф ' . uniqid() . ' (0.80)';
        $this->transcript->appendToolResult($this->conversationId, $id, 'm2', ToolCallStatus::Done, $text);

        self::assertSame(1, $this->transcript->redactPreviews($text, '(забыто)'));
        self::assertSame(0, $this->transcript->redactPreviews($text, '(забыто)'));
        self::assertSame(0, $this->transcript->redactPreviews('', '(забыто)'));
    }

    public function testAForgottenFactLeavesTheArgumentsOfCalls(): void {
        $id = $this->startRun();
        $fact = 'у Пети аллергия на "орехи"';
        $args = ['text' => $fact, 'scope' => 'owner'];
        $this->transcript->appendAssistant($this->conversationId, $id, '', [new StoredToolCall('m1', 0, 'memory_propose', $args, json_encode($args, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), DangerClass::Write, ToolCallStatus::Done)]);

        // spec: brief/memory.md#запись-сведения-о-людях-и-забывание — forgetting cleans the copies of the fact in tool arguments
        self::assertGreaterThan(0, $this->transcript->redactCalls($fact, '(забыто)'));
        $calls = array_merge(...array_map(static fn(\Mercurius\Llm\Message $m): array => $m->toolCalls, $this->transcript->runMessages($id)));
        self::assertNotSame([], $calls);
        foreach ($calls as $call) {
            self::assertStringNotContainsString('аллергия', $call->argumentsJson);
            self::assertStringContainsString('(забыто)', $call->argumentsJson);
        }
    }

    public function testUnfinishedListsRunningRuns(): void {
        $id = $this->startRun();

        self::assertSame([$id], array_map(static fn($r) => $r->id, $this->runs->unfinished()));
    }

    public function testAssistantAndCallsAreSavedTogether(): void {
        $id = $this->startRun();
        $this->transcript->appendUser($this->conversationId, $id, 'задача');
        $this->transcript->appendAssistant($this->conversationId, $id, 'думаю', [self::call('c1', 0), self::call('c2', 1, DangerClass::Write)]);

        $messages = $this->transcript->runMessages($id);
        self::assertCount(2, $messages);
        self::assertSame(MessageRole::Assistant, $messages[1]->role);
        self::assertSame(['c1', 'c2'], array_map(static fn($c) => $c->id, $messages[1]->toolCalls));
        self::assertSame('{"q":"c2"}', $messages[1]->toolCalls[1]->argumentsJson);
        self::assertSame(['c1', 'c2'], array_map(static fn($c) => $c->callId, $this->transcript->pendingCalls($id)));
        self::assertSame(DangerClass::Write, $this->transcript->pendingCalls($id)[1]->danger);
        self::assertSame(['c1', 'c2'], $this->transcript->callIds($id));
    }

    /** spec: brief/agent-loop.md#заметка-о-действиях — what began is told from what was refused */
    public function testCallsOfARunTellWhetherTheyBegan(): void {
        $id = $this->startRun();
        $this->transcript->appendAssistant($this->conversationId, $id, '', [self::call('c1', 0, DangerClass::Write), self::call('c2', 1, DangerClass::Irreversible)]);
        $this->transcript->appendToolResult($this->conversationId, $id, 'c1', ToolCallStatus::Failed, 'отказано');
        $this->transcript->startCall($id, 'c2');
        $this->transcript->appendToolResult($this->conversationId, $id, 'c2', ToolCallStatus::Done, 'готово');

        $calls = $this->transcript->calls($id);

        self::assertSame([['c2', true, ToolCallStatus::Done, DangerClass::Irreversible], ['c1', false, ToolCallStatus::Failed, DangerClass::Write]], array_map(static fn(StoredToolCall $c): array => [$c->callId, $c->started, $c->status, $c->danger], $calls));
    }

    public function testToolResultClosesTheCall(): void {
        $id = $this->startRun();
        $this->transcript->appendAssistant($this->conversationId, $id, '', [self::call('c1', 0), self::call('c2', 1)]);
        $this->transcript->startCall($id, 'c1');
        self::assertSame(ToolCallStatus::Running, $this->transcript->pendingCalls($id)[0]->status);

        $this->transcript->appendToolResult($this->conversationId, $id, 'c1', ToolCallStatus::Done, 'результат');

        self::assertSame(['c2'], array_map(static fn($c) => $c->callId, $this->transcript->pendingCalls($id)));
        $last = $this->transcript->runMessages($id)[1];
        self::assertSame(MessageRole::Tool, $last->role);
        self::assertSame('c1', $last->toolCallId);
        self::assertSame('результат', $last->content);
    }

    public function testHistorySkipsToolRoundsAndCurrentRun(): void {
        $this->transcript->appendUser($this->conversationId, null, 'старое');
        $first = $this->startRun();
        $this->transcript->appendUser($this->conversationId, $first, 'вопрос 1');
        $this->transcript->appendAssistant($this->conversationId, $first, '', [self::call('c1', 0)]);
        $this->transcript->appendToolResult($this->conversationId, $first, 'c1', ToolCallStatus::Done, 'r');
        $this->transcript->appendAssistant($this->conversationId, $first, 'ответ 1', []);
        $this->runs->finish($first, RunStatus::Done, StopReason::Answered);
        $second = $this->startRun();
        $this->transcript->appendUser($this->conversationId, $second, 'вопрос 2');

        $history = $this->transcript->history($this->conversationId, $second, 10);
        self::assertSame(['старое', 'вопрос 1', 'ответ 1'], array_map(static fn($m) => $m->content, $history));
        self::assertSame(['ответ 1'], array_map(static fn($m) => $m->content, $this->transcript->history($this->conversationId, $second, 1)));
    }

    public function testEntriesAfterTheBoundaryOnly(): void {
        $id = $this->startRun();
        $this->transcript->appendUser($this->conversationId, $id, 'задача');
        $this->transcript->appendAssistant($this->conversationId, $id, '', [self::call('c1', 0)]);
        $this->transcript->appendToolResult($this->conversationId, $id, 'c1', ToolCallStatus::Done, 'результат');
        $entries = $this->transcript->runEntries($id);

        self::assertSame(['задача', '', 'результат'], array_map(static fn($e) => $e->message->content, $entries));
        self::assertSame('fake', $entries[2]->toolName);
        self::assertNull($entries[0]->toolName);
        self::assertTrue($entries[0]->id < $entries[1]->id && $entries[1]->id < $entries[2]->id);
        self::assertSame(['результат'], array_map(static fn($e) => $e->message->content, $this->transcript->runEntries($id, $entries[1]->id)));
    }

    public function testCompactContentReplacesTheTextEverywhere(): void {
        $id = $this->startRun();
        $this->transcript->appendAssistant($this->conversationId, $id, '', [self::call('c1', 0)]);
        $this->transcript->appendToolResult($this->conversationId, $id, 'c1', ToolCallStatus::Done, str_repeat('x', 500));
        $tool = $this->transcript->runEntries($id)[1];

        $this->transcript->compactContent($tool->id, 'коротко');

        self::assertSame('коротко', $this->transcript->runEntries($id)[1]->message->content);
        self::assertSame('коротко', $this->transcript->runMessages($id)[1]->content);
        self::assertSame('c1', $this->transcript->runEntries($id)[1]->message->toolCallId);
    }

    public function testUserMessagesOfARange(): void {
        $first = $this->startRun();
        $this->transcript->appendUser($this->conversationId, $first, 'раз');
        $this->transcript->appendAssistant($this->conversationId, $first, 'ответ', []);
        $this->transcript->appendUser($this->conversationId, $first, 'два');
        $this->transcript->appendUser($this->conversationId, $first, 'три');
        $ids = array_map(static fn($e) => $e->id, $this->transcript->runEntries($first));

        $texts = fn(int $after): array => array_map(static fn(\OpenCCK\Domain\Agent\UserLine $l): string => $l->content, $this->transcript->userMessages($this->conversationId, $after, $ids[2]));
        self::assertSame(['раз', 'два'], $texts(0));
        self::assertSame(['два'], $texts($ids[0]));
        $this->runs->finish($first, RunStatus::Done, StopReason::Answered);
        $second = $this->startRun();
        self::assertSame(['раз', 'ответ', 'два', 'три'], array_map(static fn($e) => $e->message->content, $this->transcript->historyEntries($this->conversationId, $second, 10)));
        self::assertSame(['два', 'три'], array_map(static fn($e) => $e->message->content, $this->transcript->historyEntries($this->conversationId, $second, 10, $ids[1])));
    }

    /** spec: brief/agent-loop.md#поручение-в-работе-после-сжатия */
    public function testUserMessagesOfARunUpToTheBoundary(): void {
        $first = $this->startRun();
        $this->transcript->appendUser($this->conversationId, $first, 'прежнее');
        $this->runs->finish($first, RunStatus::Done, StopReason::Answered);
        $second = $this->startRun();
        $this->transcript->appendUser($this->conversationId, $second, 'поручение');
        $this->transcript->appendUser($this->conversationId, null, 'строка без запуска');
        $this->transcript->appendAssistant($this->conversationId, $second, 'думаю', []);
        $this->transcript->appendUser($this->conversationId, $second, 'дописка');
        $this->transcript->appendUser($this->conversationId, $second, 'ещё одна');
        $ids = array_map(static fn(\OpenCCK\Domain\Agent\TranscriptEntry $e): int => $e->id, $this->transcript->runEntries($second));
        $this->transcript->compactContent($ids[0], 'коротко');

        self::assertSame(['поручение', 'дописка'], $this->transcript->userMessagesOfRun($second, $ids[2]));
    }

    public function testCompactionSurvivesInTheStore(): void {
        $empty = $this->conversations->compaction($this->conversationId);
        self::assertNull($empty->summary);
        self::assertSame(0, $empty->uptoId);

        self::assertSame(1, $this->conversations->compactionFailed($this->conversationId, new \DateTimeImmutable('+60 seconds')));
        self::assertSame(2, $this->conversations->compactionFailed($this->conversationId, new \DateTimeImmutable('+300 seconds')));
        self::assertNotNull($this->conversations->compaction($this->conversationId)->cooldownUntil);

        $this->conversations->saveSummary($this->conversationId, 'резюме', 42);
        $saved = $this->conversations->compaction($this->conversationId);
        self::assertSame('резюме', $saved->summary);
        self::assertSame(42, $saved->uptoId);
        self::assertSame(0, $saved->failures);
        self::assertNull($saved->cooldownUntil);
    }

    /** spec: brief/agent-loop.md#готовое-сообщение-резюме */
    public function testTheMessageOfASummaryIsKeptOnce(): void {
        $this->conversations->saveSummary($this->conversationId, 'резюме', 42, 'сообщение');
        self::assertSame('сообщение', $this->conversations->compaction($this->conversationId)->message);
        self::assertFalse($this->conversations->keepSummaryMessage($this->conversationId, 42, 'другое'), 'it has one');

        $this->conversations->saveSummary($this->conversationId, 'новое резюме', 50);
        self::assertNull($this->conversations->compaction($this->conversationId)->message, 'the message of the earlier summary does not stay');
        self::assertFalse($this->conversations->keepSummaryMessage($this->conversationId, 42, 'от прежнего'), 'built from another summary');
        self::assertTrue($this->conversations->keepSummaryMessage($this->conversationId, 50, 'новое'));
        self::assertSame('новое', $this->conversations->compaction($this->conversationId)->message);
    }

    /** spec: brief/memory.md#запись-сведения-о-людях-и-забывание */
    public function testAForgottenTextGoesFromTheSummaryAndItsMessage(): void {
        $this->conversations->saveSummary($this->conversationId, 'код 11-22 сказан', 42, 'Справка: код 11-22 сказан');

        self::assertSame(1, $this->conversations->redactSummaries('код 11-22', '(забыто)'));
        self::assertSame(0, $this->conversations->redactSummaries('код 11-22', '(забыто)'));
        self::assertSame(0, $this->conversations->redactSummaries('', '(забыто)'));

        $saved = $this->conversations->compaction($this->conversationId);
        self::assertSame(['(забыто) сказан', 'Справка: (забыто) сказан'], [$saved->summary, $saved->message]);
    }

    public function testTheConversationRemembersThatAnOpenTodoListWasTold(): void {
        self::assertFalse($this->conversations->todoTold($this->conversationId));
        $this->conversations->setTodoTold($this->conversationId, true);
        self::assertTrue($this->conversations->todoTold($this->conversationId));
        $this->conversations->setTodoTold($this->conversationId, false);
        self::assertFalse($this->conversations->todoTold($this->conversationId));
    }

    /** spec: brief/agent-loop.md#лимиты */
    public function testTheReserveIsCappedAndNeverRaised(): void {
        $id = $this->startRun(1000);
        $this->runs->reserve($id, 300);

        $this->runs->capReserve($id, 100);
        $this->runs->capReserve($id, 500);
        self::assertSame(100, $this->fetchRun($id)->tokensReserved);
    }

    /** spec: brief/agent-loop.md#сжатие-контекста */
    public function testTheBoundaryOfACompactionNeverGoesBack(): void {
        $this->conversations->saveSummary($this->conversationId, 'первое', 42);
        $this->conversations->saveSummary($this->conversationId, 'второе', 30);

        $kept = $this->conversations->compaction($this->conversationId);
        self::assertSame(['второе', 42], [$kept->summary, $kept->uptoId]);
    }

    public function testAnEntryTellsThatItsTextWasCut(): void {
        $id = $this->startRun();
        $this->transcript->appendUser($this->conversationId, $id, 'раз');
        $this->transcript->appendUser($this->conversationId, $id, 'два');
        $first = $this->transcript->runEntries($id)[0];
        $this->transcript->compactContent($first->id, 'р');

        self::assertSame([true, false], array_map(static fn(\OpenCCK\Domain\Agent\TranscriptEntry $e): bool => $e->compacted, $this->transcript->runEntries($id)));
        self::assertSame([true, false], array_map(static fn(\OpenCCK\Domain\Agent\TranscriptEntry $e): bool => $e->compacted, $this->transcript->historyEntries($this->conversationId, $id + 1, 10)));
    }

    public function testAuxiliarySpendTakesNoTurnAndKeepsTheAnchor(): void {
        $id = $this->startRun(1000);
        self::assertTrue($this->runs->reserve($id, 300));
        $this->runs->settle($id, 300, 200, 150, 7);

        self::assertTrue($this->runs->reserve($id, 100));
        $this->runs->settleAuxiliary($id, 100, 40);

        $run = $this->fetchRun($id);
        self::assertSame(1, $run->turns);
        self::assertSame(240, $run->tokensUsed);
        self::assertSame(0, $run->tokensReserved);
        self::assertSame(150, $run->promptAnchor);
        self::assertSame(7, $run->anchorMessages);
    }

    /** spec: brief/agent-loop.md#обрыв-ответа-по-пределу */
    public function testTheResponseLimitOfARunIsKept(): void {
        $id = $this->startRun(1000);
        self::assertNull($this->fetchRun($id)->responseLimit);

        $this->runs->keepResponseLimit($id, 65536);
        $this->runs->settle($id, 0, 10);

        self::assertSame(65536, $this->fetchRun($id)->responseLimit);
    }

    /** spec: brief/agent-loop.md#опорный-замер */
    public function testAFailedCallKeepsTheAnchorAndAResetDropsIt(): void {
        $id = $this->startRun(1000);
        self::assertNull($this->fetchRun($id)->anchorMessages);
        $this->runs->settle($id, 0, 200, 150, 7);
        $this->runs->settle($id, 0, 0);

        $run = $this->fetchRun($id);
        self::assertSame([2, 150, 7], [$run->turns, $run->promptAnchor, $run->anchorMessages]);

        $this->runs->resetAnchor($id);
        $run = $this->fetchRun($id);
        self::assertSame([2, 0, null], [$run->turns, $run->promptAnchor, $run->anchorMessages]);
    }

    public function testSpokenLinesAreWhatThePersonSentThemselves(): void {
        // spec: brief/memory.md#консолидация-dreaming — only a person's own messages count as said on a day
        $this->transcript->appendUser($this->conversationId, null, 'бэкапы базы делаются ночью', '501');
        $this->transcript->appendUser($this->conversationId, null, 'итог задания по расписанию');
        $this->transcript->appendUser($this->conversationId, null, 'проверь бэкапы', '502');

        $lines = $this->transcript->spokenBy($this->memberId, time() - 3600, 10);

        self::assertSame(['проверь бэкапы', 'бэкапы базы делаются ночью'], array_column($lines, 0), 'newest first, no machine lines');
        self::assertEqualsWithDelta(time(), $lines[0][1], 120);
        self::assertCount(1, $this->transcript->spokenBy($this->memberId, time() - 3600, 1), 'the limit');
        self::assertSame([], $this->transcript->spokenBy($this->memberId, time() + 3600, 10), 'the window');
        self::assertSame([], $this->transcript->spokenBy($this->memberId + 1000, time() - 3600, 10), 'another person');
    }

    public function testConsumeInboxReturnsEachMessageOnce(): void {
        $id = $this->startRun();
        $this->transcript->inbox($id, new \OpenCCK\Domain\Agent\SteeringNote('раз'));
        $this->transcript->inbox($id, new \OpenCCK\Domain\Agent\SteeringNote('два'));

        self::assertSame(['раз', 'два'], array_column($this->transcript->consumeInbox($id), 'content'));
        self::assertSame([], $this->transcript->consumeInbox($id));
    }

    /** spec: brief/agent-loop.md#запуск-и-цикл — what is left of a note starts the next run as its author */
    public function testANoteKeepsItsKindAuthorSourceAndOwnWords(): void {
        $id = $this->startRun();
        $note = new \OpenCCK\Domain\Agent\SteeringNote('глянь фото', 'c1', \OpenCCK\Domain\Agent\SteeringNoteKind::Member, $this->memberId, 'attachments', 'глянь');
        $this->transcript->inbox($id, $note);
        $this->transcript->inbox($id, new \OpenCCK\Domain\Agent\SteeringNote('без автора'));

        self::assertEquals([$note, new \OpenCCK\Domain\Agent\SteeringNote('без автора')], $this->transcript->consumeInbox($id));
    }

    /** spec: brief/agent-loop.md#слова-человека */
    public function testWordsAreKeptApartFromTheTextAndForgottenWithIt(): void {
        $id = $this->startRun();
        $this->transcript->appendUser($this->conversationId, $id, "сейф: код 11\n\nфакты", '701', null, 'сейф: код 11');
        $this->transcript->appendUser($this->conversationId, $id, 'пересланный ответ', '702', null, '');
        $this->transcript->inbox($id, new \OpenCCK\Domain\Agent\SteeringNote('код 11 и шапка', 'c1', \OpenCCK\Domain\Agent\SteeringNoteKind::Member, $this->memberId, words: 'код 11'));

        self::assertSame(['', 'сейф: код 11'], array_column($this->transcript->spokenBy($this->memberId, time() - 3600, 10), 0));
        $this->transcript->redact('код 11', '…');

        $line = $this->transcript->userMessages($this->conversationId, 0, PHP_INT_MAX)[0];
        self::assertSame(["сейф: …\n\nфакты", 'сейф: …', null], [$line->content, $line->words, $line->kind]);
        self::assertSame(['', 'сейф: …'], array_column($this->transcript->spokenBy($this->memberId, time() - 3600, 10), 0));
    }

    /** spec: brief/channels.md#права-запуска-в-группе */
    public function testNarrowingIsKeptWithTheRun(): void {
        $id = $this->startRun();
        self::assertSame([], $this->runs->find($id)?->narrowedBy);
        $this->runs->narrow($id, 7);
        $this->runs->narrow($id, 7);
        $this->runs->narrow($id, 0);

        self::assertSame([7, 0], $this->runs->find($id)?->narrowedBy);
    }

    /** spec: brief/agent-loop.md#отзыв-дописки — a note is either withdrawn or delivered, never both */
    public function testANoteIsWithdrawnOnlyWhileItWaits(): void {
        $id = $this->startRun();
        $this->transcript->inbox($id, new \OpenCCK\Domain\Agent\SteeringNote('раз', 'c1'));
        $this->transcript->inbox($id, new \OpenCCK\Domain\Agent\SteeringNote('от субагента'));
        $this->transcript->inbox($id, new \OpenCCK\Domain\Agent\SteeringNote('два', 'c2'));
        self::assertSame(['c1', 'c2'], $this->transcript->waitingNotes($id));

        self::assertTrue($this->transcript->withdrawNote($id, 'c1'));
        self::assertFalse($this->transcript->withdrawNote($id, 'c1'), 'withdrawn once');
        self::assertFalse($this->transcript->withdrawNote($id + 1000, 'c2'), 'of another run');
        self::assertSame([[null, 'от субагента'], ['c2', 'два']], array_map(static fn(\OpenCCK\Domain\Agent\SteeringNote $n): array => [$n->messageId, $n->content], $this->transcript->consumeInbox($id)));
        self::assertFalse($this->transcript->withdrawNote($id, 'c2'), 'delivered');
        self::assertSame([], $this->transcript->waitingNotes($id));
    }
}
