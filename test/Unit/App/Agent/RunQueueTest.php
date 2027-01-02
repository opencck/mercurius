<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\MessageRole as LlmRole;
use Mercurius\Llm\ToolCall;
use Mercurius\Messenger\ChatDispatcher;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Domain\Agent\StoredToolCall;
use OpenCCK\Domain\Agent\ToolCallStatus;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\FakeTool;
use OpenCCK\Test\Support\ScriptedLlm;

use function Amp\delay;

final class RunQueueTest extends AsyncTestCase {
    public function testMessageStartsRunAndAnswerIsDelivered(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('Привет!')]));

        $stack->say('привет');
        $stack->scheduler->awaitIdle();

        $edits = $stack->messenger->texts('edit');
        self::assertSame('Привет!', end($edits));
        self::assertSame(RunStatus::Done, $stack->runs->runs[1]->status);
        self::assertNotNull($stack->conversations->meta(1)?->systemPrompt);
        self::assertSame(\OpenCCK\App\Service\CorePrompt::VERSION, $stack->conversations->promptVersions[1] ?? null, 'traces can be grouped by prompt version');
    }

    public function testMessageDuringRunGoesToInbox(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'slow', '{}')), ScriptedLlm::text('ок')]));
        $stack->registry->register(new FakeTool('slow', delay: 0.3));

        $stack->say('задача');
        delay(0.1);
        $stack->say('и ещё X');
        $stack->scheduler->awaitIdle();

        self::assertCount(1, $stack->runs->runs);
        $messages = $stack->llm->requests[1]->messages;
        self::assertSame(LlmRole::Tool, $messages[3]->role);
        self::assertSame('и ещё X', $messages[4]->content);
    }

    private static function member(AgentStack $stack, string $account): \OpenCCK\Domain\Entity\Member {
        $visitor = $stack->members->createVisitor('telegram', $account, 'Guest ' . $account);
        $member = $stack->members->decideVisitor($visitor->id, \OpenCCK\Domain\Entity\Role::user(), \OpenCCK\Domain\Entity\MemberStatus::Active);
        self::assertNotNull($member);
        return $member;
    }

    /** spec: brief/channels.md#права-запуска-в-группе — who joined a run is kept with it: a card or a restart gives nothing back */
    public function testAMemberWhoJoinsNarrowsTheRunAndIsNoOutsideData(): void {
        $stack = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'slow', '{}')),
            ScriptedLlm::calls(new ToolCall('c2', 'secret', '{}')),
            ScriptedLlm::text('ок'),
        ]));
        $stack->registry->register(new FakeTool('slow', delay: 0.3));
        $stack->registry->register($secret = new FakeTool('secret', DangerClass::Write));
        $guest = self::member($stack, '77');
        $stack->sayInGroup('задача');
        delay(0.1);
        $run = $stack->runs->find(1);
        self::assertNotNull($run);
        self::assertSame([], $run->narrowedBy);
        $stack->scheduler->submit($guest, $stack->message('сделай secret', '77', false), $run->conversationId);
        $stack->scheduler->awaitIdle();

        $run = $stack->runs->find(1);
        self::assertNotNull($run);
        self::assertSame([$guest->id], $run->narrowedBy);
        self::assertSame('group outsider', $run->outside, 'nobody says here who spoke in the group: the doubt marks the run');
        $limits = $stack->scheduler->policyFor($run->conversationId, $stack->members->find($run->memberId) ?? $guest, $run->id);
        self::assertFalse($limits->allowsTool('secret'), 'who narrowed it is read from the store: a delegation after a restart is narrowed too');
        self::assertSame([], $secret->calls, 'the guest has no such tool, so the run has none');
    }

    /** spec: brief/agent-loop.md#запуск-и-цикл — what is left of a run starts the next one as its author, not as the run's member */
    public function testALeftoverNoteStartsARunOfItsAuthor(): void {
        $llm = new ScriptedLlm([ScriptedLlm::text('раз'), ScriptedLlm::text('два')]);
        $stack = new AgentStack($llm);
        $guest = self::member($stack, '77');
        $note = new \OpenCCK\Domain\Agent\SteeringNote('и моё', '9', \OpenCCK\Domain\Agent\SteeringNoteKind::Member, $guest->id, null, 'и моё');
        $llm->onRequest = static function (int $number) use ($stack, $note): void {
            if ($number === 1) {
                $stack->transcript->inbox(1, $note);
            }
        };
        $stack->sayInGroup('задача');
        $stack->scheduler->awaitIdle();

        $next = $stack->runs->find(2);
        self::assertNotNull($next);
        self::assertSame($guest->id, $next->memberId);
        self::assertSame([], $next->narrowedBy);
        self::assertSame('group outsider', $next->outside);
    }

    /** spec: brief/agent-loop.md#запуск-начатый-внешними-данными — a note of unknown origin marks the run and gives no rights */
    public function testALeftoverNoteWithoutAnAuthorMarksAndNarrowsTheNextRun(): void {
        $llm = new ScriptedLlm([ScriptedLlm::text('раз'), ScriptedLlm::text('два')]);
        $stack = new AgentStack($llm);
        $llm->onRequest = static function (int $number) use ($stack): void {
            if ($number === 1) {
                $stack->transcript->inbox(1, new \OpenCCK\Domain\Agent\SteeringNote('старая строка'));
            }
        };
        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $next = $stack->runs->find(2);
        self::assertNotNull($next);
        self::assertSame([0], $next->narrowedBy);
        self::assertSame('steering note', $next->outside);
    }

    /** spec: brief/agent-loop.md#запуск-начатый-внешними-данными — kept with the conversation, so a restart does not lose it */
    public function testOutsideDataBetweenRunsMarksTheNextRunOnly(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('раз'), ScriptedLlm::text('два'), ScriptedLlm::text('три')]));
        $stack->say('задача');
        $stack->scheduler->awaitIdle();
        $conversation = $stack->runs->find(1)?->conversationId;
        self::assertNotNull($conversation);
        $stack->scheduler->taint($conversation, 'peer');
        $stack->scheduler->taint($conversation, 'peer');
        $stack->say('дальше');
        $stack->scheduler->awaitIdle();
        $stack->say('ещё');
        $stack->scheduler->awaitIdle();

        self::assertSame('peer', $stack->runs->find(2)?->outside);
        self::assertNull($stack->runs->find(3)?->outside);
    }

    /** spec: brief/client-app.md#протокол-обозревателя */
    public function testTheEndOfARunIsToldWithTheFolderItWorkedIn(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ок')]));
        $told = [];
        $stack->scheduler->onWorked(static function (int $holder) use (&$told): void {
            $told[] = $holder;
        });
        $stack->say('задача');
        $stack->scheduler->awaitIdle();

        $run = $stack->runs->find(1);
        self::assertNotNull($run);
        self::assertSame([$run->memberId], $told);
    }

    /** spec: brief/agent-loop.md#отзыв-дописки */
    public function testAWaitingNoteIsWithdrawnAndTheOthersReachTheModel(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'slow', '{}')), ScriptedLlm::text('ок')]));
        $stack->registry->register(new FakeTool('slow', delay: 0.3));
        $told = [];
        $tell = static function (int $conversationId, array $ids, bool $waiting, bool $got) use (&$told): void {
            $told[] = [$conversationId, $ids, $waiting, $got];
        };
        $stack->scheduler->onNotes($tell);
        $stack->loop->onNotesTaken(static fn(int $conversationId, array $ids) => $tell($conversationId, $ids, false, true));

        $stack->say('задача');
        delay(0.1);
        $stack->say('лишнее');
        $stack->say('нужное');
        $conversation = $stack->runs->find(1)?->conversationId;
        self::assertNotNull($conversation);
        self::assertSame(['2', '3'], $stack->scheduler->waitingNotes($conversation));
        self::assertTrue($stack->scheduler->withdraw($conversation, '2'));
        self::assertFalse($stack->scheduler->withdraw($conversation, '2'));
        self::assertFalse($stack->scheduler->withdraw($conversation, '1'), 'the message that started the run');
        $stack->scheduler->awaitIdle();

        $contents = array_map(static fn(\Mercurius\Llm\Message $m): string => $m->content, $stack->llm->requests[1]->messages);
        self::assertContains('нужное', $contents);
        self::assertNotContains('лишнее', $contents);
        self::assertSame([[$conversation, ['2'], true, false], [$conversation, ['3'], true, false], [$conversation, ['3'], false, true]], $told);
        self::assertFalse($stack->scheduler->withdraw($conversation, '3'), 'delivered');
    }

    /** spec: brief/agent-loop.md#отзыв-дописки — a stop drops what waits for the run: it is not told as got by the model */
    public function testANoteDroppedByAStopIsToldSo(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'slow', '{}')), ScriptedLlm::text('ок')]));
        $stack->registry->register(new FakeTool('slow', delay: 0.3));
        $told = [];
        $stack->scheduler->onNotes(static function (int $conversationId, array $ids, bool $waiting, bool $got) use (&$told): void {
            $told[] = [$ids, $waiting, $got];
        });
        $stack->say('задача');
        delay(0.1);
        $stack->say('дописка');
        $conversation = $stack->runs->find(1)?->conversationId;
        self::assertNotNull($conversation);
        $stack->scheduler->stop($conversation);
        $stack->scheduler->awaitIdle();
        self::assertSame([[['2'], true, false], [['2'], false, false]], $told);
    }

    /** spec: brief/agent-loop.md#отзыв-дописки — before the run starts the message leaves the batch */
    public function testAMessageIsWithdrawnFromTheBatchBeforeTheRun(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ок')]), debounce: 0.2);
        $stack->say('первое');
        $stack->say('второе');
        $conversation = $stack->conversations->openId('telegram', '42');
        self::assertNotNull($conversation);
        self::assertTrue($stack->scheduler->withdraw($conversation, '1'));
        $stack->scheduler->awaitIdle();
        self::assertSame(['второе'], array_values(array_filter(
            array_map(static fn(\Mercurius\Llm\Message $m): string => $m->content, $stack->llm->requests[0]->messages),
            static fn(string $text): bool => in_array($text, ['первое', 'второе', "первое\n\nвторое"], true),
        )));
    }

    /** spec: brief/agent-loop.md#отзыв-дописки — an empty batch starts nothing */
    public function testABatchWithdrawnWholeStartsNoRun(): void {
        $stack = new AgentStack(new ScriptedLlm([]), debounce: 0.1);
        $stack->say('передумал');
        $conversation = $stack->conversations->openId('telegram', '42');
        self::assertNotNull($conversation);
        self::assertTrue($stack->scheduler->withdraw($conversation, '1'));
        delay(0.2);
        self::assertSame([], $stack->runs->runs);
    }

    /**
     * spec: brief/network.md#сообщения-агента-в-места — a question of an agent is a run of its own: it does not join the
     *       run of someone else going in the place (otherwise «nothing to generate» of the agent's question lands in the
     *       agent owner's run and the agent owner's request is left undone)
     */
    public function testAQuestionOfAnAgentWaitsAndStartsARunOfItsOwn(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'slow', '{}')), ScriptedLlm::text('сделал'), ScriptedLlm::text('ответ агенту')]));
        $stack->registry->register(new FakeTool('slow', delay: 0.3));
        $stack->say('сгенерируй кадр');
        delay(0.1);
        $run = $stack->runs->find(1);
        self::assertNotNull($run);
        $agent = $stack->members->createAgent('claude', \OpenCCK\Domain\Entity\Role::user());

        $stack->scheduler->submitApart($agent, $stack->message('[ask task-0123456789abcdef] только запиши описание'), $run->conversationId, 'agent:claude');
        $stack->scheduler->awaitIdle();

        self::assertCount(2, $stack->runs->runs, 'the question started a run of its own');
        self::assertSame($agent->id, $stack->runs->runs[2]->memberId);
        foreach ($stack->llm->requests[1]->messages as $message) {
            self::assertStringNotContainsString('только запиши описание', $message->content, 'the run of the owner never saw it');
        }
        $asked = $stack->llm->requests[2]->messages;
        $last = end($asked);
        self::assertNotFalse($last);
        self::assertStringContainsString('только запиши описание', $last->content);
        self::assertNotNull($stack->runs->runs[2]->outside, 'the words of an agent are data from outside');
    }

    public function testADeliveryToAConversationClosedByNewIsDropped(): void {
        // spec: brief/orchestration.md#часть-3--фоновое-делегирование — /new is a clean start: no old report runs in it
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ок'), ScriptedLlm::text('не должно')]));
        $stack->say('привет');
        $stack->scheduler->awaitIdle();
        $run = $stack->runs->find(1);
        self::assertNotNull($run);
        $meta = $stack->conversations->meta($run->conversationId);
        self::assertNotNull($meta);
        $member = $stack->members->find($run->memberId);
        self::assertNotNull($member);
        $stack->conversations->close($meta->messenger, $meta->chatId, $meta->threadId);
        $delivered = [];

        $stack->scheduler->deliver($member, $run->conversationId, 'отчёт субагентов', static function (int $runId) use (&$delivered): void {
            $delivered[] = $runId;
        });
        $stack->scheduler->awaitIdle();

        self::assertSame([], $delivered);
        self::assertNull($stack->runs->find(2), 'no run in the closed conversation');
        self::assertCount(1, $stack->llm->requests);
    }

    public function testMessagesWithinDebounceAreMerged(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ок')]), debounce: 0.2);

        $stack->say('первое');
        delay(0.05);
        $stack->say('второе');
        $stack->scheduler->awaitIdle();

        self::assertCount(1, $stack->runs->runs);
        self::assertSame("первое\n\nвторое", $stack->llm->requests[0]->messages[1]->content);
    }

    /** spec: brief/agent-loop.md#вопрос-с-вариантами — the answer in text goes to the waiting call, not into the run as a note */
    public function testATextWhileAQuestionWaitsIsItsAnswer(): void {
        $stack = new AgentStack(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'ask_choice', '{"question":"Формат?","options":["PDF","Таблица"]}')),
            ScriptedLlm::text('Делаю таблицу'),
        ]));
        $questions = new \OpenCCK\App\Agent\ChoiceQuestions($stack->messenger, $stack->members, 5.0);
        $stack->scheduler->useQuestions($questions);
        $stack->registry->register(new \OpenCCK\App\Agent\Tool\Messaging\AskChoiceTool($questions, $stack->conversations, ['telegram']));

        $stack->say('сделай отчёт');
        delay(0.1);
        $stack->say('2');
        $stack->scheduler->awaitIdle();

        self::assertCount(1, $stack->runs->runs);
        $messages = $stack->llm->requests[1]->messages;
        self::assertSame(LlmRole::Tool, $messages[3]->role);
        self::assertStringContainsString('"choice":"Таблица"', $messages[3]->content);
        self::assertCount(4, $messages, 'the answer is no steering note');
    }

    public function testStopCancelsRunningToolAndMarksInterrupted(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'slow', '{}'))]));
        $stack->registry->register(new FakeTool('slow', delay: 5.0));

        $stack->say('задача');
        delay(0.1);
        self::assertTrue($stack->scheduler->stop(1));
        $stack->scheduler->awaitIdle();

        self::assertSame(RunStatus::Stopped, $stack->runs->runs[1]->status);
        self::assertSame(ToolCallStatus::Interrupted, $stack->transcript->status(1, 'c1'));
        self::assertFalse($stack->scheduler->stop(1));
    }

    public function testNewMessageAfterStopStartsNewRun(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'slow', '{}')), ScriptedLlm::text('новое')]));
        $stack->registry->register(new FakeTool('slow', delay: 5.0));

        $stack->say('задача');
        delay(0.1);
        $stack->scheduler->stop(1);
        $stack->scheduler->awaitIdle();
        $stack->say('другая задача');
        $stack->scheduler->awaitIdle();

        self::assertCount(2, $stack->runs->runs);
        self::assertSame(RunStatus::Done, $stack->runs->runs[2]->status);
    }

    private function interruptedRun(AgentStack $stack, DangerClass $danger): void {
        $stack->say('/start');
        $conversationId = $stack->conversations->openConversation(1, 'telegram', '42');
        $stack->conversations->setMeta($conversationId, 'промпт', 'test/model');
        $run = $stack->runs->start($conversationId, 1, 'test/model', new \OpenCCK\Domain\Agent\RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($run);
        $stack->transcript->appendUser($conversationId, $run->id, 'задача');
        $stack->transcript->appendAssistant($conversationId, $run->id, '', [
            new StoredToolCall('c1', 0, 'tool', [], '{}', $danger, ToolCallStatus::Pending),
        ]);
        $stack->transcript->startCall($run->id, 'c1');
    }

    public function testSubagentsAreNotResumed(): void {
        $stack = new AgentStack();
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $conversation = $stack->conversations->openConversation($agentOwner->id, 'subagent', 'run1-d1-1');
        $parent = $stack->runs->start(1, $agentOwner->id, 'm/x', new \OpenCCK\Domain\Agent\RunLimits(30, 1000, 900, 120));
        self::assertNotNull($parent);
        $stack->runs->finish($parent->id, RunStatus::Stopped, \OpenCCK\Domain\Agent\StopReason::Stopped);
        $subagent = $stack->runs->start($conversation, $agentOwner->id, 'm/x', new \OpenCCK\Domain\Agent\RunLimits(15, 1000, 840, 120), $parent->id);
        self::assertNotNull($subagent);

        $stack->scheduler->resumeAll();
        $stack->scheduler->awaitIdle();

        self::assertSame(RunStatus::Failed, $stack->runs->find($subagent->id)?->status);
        self::assertSame([], $stack->llm->requests);
        self::assertSame([], $stack->messenger->texts('send'));
    }

    public function testResumeRerunsInterruptedRead(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('продолжил')]));
        $tool = new FakeTool('tool');
        $stack->registry->register($tool);
        $this->interruptedRun($stack, DangerClass::Read);

        $stack->scheduler->resumeAll();
        $stack->scheduler->awaitIdle();

        self::assertCount(1, $tool->calls);
        self::assertSame(RunStatus::Done, $stack->runs->runs[1]->status);
        self::assertContains('Продолжаю задачу после перезапуска.', $stack->messenger->texts('send'));
    }

    /** spec: brief/agent-loop.md#устойчивость — a run of a job goes on through its own scheduler, its cut off write is closed first */
    public function testAnInterruptedWriteOfAChatlessRunIsClosedBeforeItGoesOn(): void {
        $stack = new AgentStack();
        $this->interruptedRun($stack, DangerClass::Write);
        $jobs = new class ($stack) implements \OpenCCK\App\Agent\ChatlessRuns {
            /** @var list<?ToolCallStatus> */
            public array $seen = [];

            public function __construct(private readonly AgentStack $stack) {}

            public function owns(\OpenCCK\Domain\Agent\Run $run): bool {
                return true;
            }

            public function continueRun(\OpenCCK\Domain\Agent\Run $run, bool $decided): void {
                $this->seen[] = $this->stack->transcript->status($run->id, 'c1');
            }
        };
        $stack->scheduler->useChatlessRuns($jobs);

        $stack->scheduler->resumeAll();

        self::assertSame([ToolCallStatus::Interrupted], $jobs->seen);
    }

    public function testResumeDoesNotRepeatInterruptedWrite(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('проверю')]));
        $tool = new FakeTool('tool', DangerClass::Write);
        $stack->registry->register($tool);
        $this->interruptedRun($stack, DangerClass::Write);

        $stack->scheduler->resumeAll();
        $stack->scheduler->awaitIdle();

        self::assertSame([], $tool->calls);
        self::assertSame(ToolCallStatus::Interrupted, $stack->transcript->status(1, 'c1'));
        self::assertStringStartsWith('Прервано перезапуском', $stack->llm->requests[0]->messages[3]->content);
    }

    public function testShutdownKeepsRunResumable(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'slow', '{}'))]));
        $stack->registry->register(new FakeTool('slow', delay: 5.0));

        $stack->say('задача');
        delay(0.1);
        $stack->scheduler->shutdown();

        self::assertSame(RunStatus::Running, $stack->runs->runs[1]->status);
        self::assertCount(1, $stack->runs->unfinished());
    }

    public function testStopIsHandledWhileRunIsBusy(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'slow', '{}'))]));
        $stack->registry->register(new FakeTool('slow', delay: 5.0));
        $dispatcher = new ChatDispatcher($stack->chat);

        $dispatcher->dispatch($stack->message('задача'));
        delay(0.1);
        $dispatcher->dispatch($stack->message('/stop'));
        $dispatcher->awaitIdle();
        $stack->scheduler->awaitIdle();

        self::assertSame(StopReason::Stopped, $stack->runs->runs[1]->stopReason);
        self::assertContains('Остановлено.', $stack->messenger->texts('edit'));
    }

    /** spec: brief/client-app.md#личный-чат-становится-общим */
    public function testAConversationIsBusyFromTheMessageToTheAnswer(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'slow', '{}')), ScriptedLlm::text('ок')]));
        $stack->registry->register(new FakeTool('slow', delay: 0.2));
        self::assertFalse($stack->scheduler->busy(1));

        $stack->say('задача');
        self::assertTrue($stack->scheduler->busy(1), 'before the run starts');
        delay(0.1);
        self::assertTrue($stack->scheduler->busy(1));
        self::assertFalse($stack->scheduler->busy(2), 'another conversation');
        $stack->scheduler->awaitIdle();
        self::assertFalse($stack->scheduler->busy(1));
    }

    public function testToolStepIsShownInStatus(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'search', '{"q":"x"}')), ScriptedLlm::text('ок')]));
        $stack->registry->register(new FakeTool('search', handler: static fn(): ToolResult => ToolResult::ok('r')));

        $stack->say('найди');
        $stack->scheduler->awaitIdle();

        self::assertContains('Выполняю search: {"q":"x"} …', $stack->messenger->texts('edit'));
    }

    /** spec: brief/channels.md#сообщение-во-время-своего-запуска — a word the agent only overhears decides no card */
    public function testAMessageWithoutAMentionDoesNotRefuseTheCard(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::calls(new ToolCall('c1', 'push', '{}')), ScriptedLlm::text('ок')]));
        $stack->registry->register(new FakeTool('push', DangerClass::Irreversible));
        $stack->sayInGroup('задача');
        $stack->scheduler->awaitIdle();
        $run = $stack->runs->find(1);
        self::assertNotNull($run);
        self::assertSame(RunStatus::WaitingApproval, $run->status);
        self::assertSame($run->memberId, $stack->scheduler->beginnerOf($run->conversationId));
        $agentOwner = $stack->members->agentOwner();
        self::assertNotNull($agentOwner);

        $stack->scheduler->submit($agentOwner, $stack->message('обедать идём?', '42', false), $run->conversationId, silenceAllowed: true, explicit: false);
        self::assertSame(RunStatus::WaitingApproval, $stack->runs->find(1)?->status);
        self::assertNotSame([], $stack->transcript->waitingNotes(1));

        $stack->scheduler->submit($agentOwner, $stack->message('нет, не надо', '42', false), $run->conversationId);
        $stack->scheduler->awaitIdle();
        self::assertSame(RunStatus::Done, $stack->runs->runs[1]->status);
        self::assertNull($stack->scheduler->beginnerOf($run->conversationId));
    }

    /** spec: brief/agent-loop.md#серия-сообщений */
    public function testARunWaitsForTheRestOfASeriesAndNotForEver(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ок')]));
        /** @var \ArrayObject<int, bool> $more */
        $more = new \ArrayObject([true]);
        $stack->scheduler->useArrivals(static fn(\Mercurius\Messenger\IncomingMessage $m): bool => $more[0] === true && $m->userId === '42');
        $stack->say('фото 1');
        delay(0.3);
        self::assertCount(0, $stack->llm->requests, 'the second is still read');
        $stack->say('фото 2');
        $more[0] = false;
        $stack->scheduler->awaitIdle();

        self::assertCount(1, $stack->llm->requests);
        self::assertStringContainsString("фото 1\n\nфото 2", array_slice($stack->llm->requests[0]->messages, -1)[0]->content ?? '');
    }

    /** spec: brief/agent-loop.md#серия-сообщений */
    public function testWaitingMessagesBecomeARunWhenTheApplicationStops(): void {
        $stack = new AgentStack(new ScriptedLlm([ScriptedLlm::text('ок')]));
        $stack->scheduler->useArrivals(static fn(\Mercurius\Messenger\IncomingMessage $m): bool => true);
        $stack->say('сделай отчёт');
        delay(0.05);
        $stack->scheduler->shutdown();

        $run = $stack->runs->find(1);
        self::assertNotNull($run, 'what is saved goes on after the start');
        self::assertContains('сделай отчёт', $stack->transcript->userMessagesOfRun($run->id, PHP_INT_MAX));
    }
}
