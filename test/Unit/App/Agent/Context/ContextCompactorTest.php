<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Context;

use OpenCCK\Domain\Agent\MessageView;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\MessageRole;
use Mercurius\Llm\ToolCall;
use OpenCCK\App\Agent\Context\ContextCompactor;
use OpenCCK\App\Agent\Context\CompactionSummary;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\StoredToolCall;
use OpenCCK\Domain\Agent\ToolCallStatus;
use OpenCCK\Domain\Agent\TranscriptEntry;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;
use OpenCCK\Test\Support\InMemoryRunRepository;
use OpenCCK\Test\Support\InMemoryTranscriptRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

use function Mercurius\I18n\t;

/**
 * Context compaction: a 4096-token window, so the threshold is 3072 tokens and the protected tail 1024.
 */
final class ContextCompactorTest extends AsyncTestCase {
    private const WINDOW = 4096;

    private InMemoryRunRepository $runs;
    private InMemoryTranscriptRepository $transcript;
    private InMemoryConversationRepository $conversations;
    private ScriptedLlm $llm;
    private Run $run;
    private DateTimeImmutable $now;
    private int $calls = 0;

    protected function setUp(): void {
        parent::setUp();
        $this->runs = new InMemoryRunRepository();
        $this->transcript = new InMemoryTranscriptRepository();
        $this->conversations = new InMemoryConversationRepository();
        $this->conversations->openConversation(1, 'test', '1');
        $this->llm = new ScriptedLlm();
        $this->now = new DateTimeImmutable('2026-11-16 12:00:00');
        $run = $this->runs->start(1, 1, 'main/model', new RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($run);
        $this->run = $run;
    }

    private function compactor(): ContextCompactor {
        return new ContextCompactor(
            $this->llm,
            $this->transcript,
            $this->conversations,
            $this->runs,
            new InMemoryLlmCallRepository(),
            self::WINDOW,
            'cheap/model',
            new NullLogger(),
            fn(): DateTimeImmutable => $this->now,
        );
    }

    private static function brokenOff(string $text): \Mercurius\Llm\ChatResponse {
        return new \Mercurius\Llm\ChatResponse($text, [], \Mercurius\Llm\FinishReason::Length, new \Mercurius\Llm\Usage(10, 2000), 'cheap/model', 'gen');
    }

    /** spec: brief/agent-loop.md#сжатие-контекста — the cut text was kept as the whole summary, without its last sections */
    public function testASummaryThatBrokeOffAtItsLimitIsNotKept(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([self::brokenOff('Оборванное'), ScriptedLlm::text('Целое')]);
        $calls = new InMemoryLlmCallRepository();
        $compactor = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, $calls, self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now);

        self::assertTrue($compactor->ensure($this->run, 'system', 40, 3200));

        self::assertStringStartsWith('Целое', (string) $this->conversations->compaction(1)->summary);
        self::assertSame(['length', 'stop'], array_map(static fn(\OpenCCK\Domain\Entity\LlmCall $c): ?string => $c->finishReason, $calls->calls), 'the record says how it ended');
    }

    /** spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия */
    public function testTheWindowIsOfTheModelThatAnswers(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);
        $compactor = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now,
            windowOf: static fn(string $model): int => $model === 'small/model' ? 4096 : 200_000, fullWindowOf: static fn(string $model): int => $model === 'small/model' ? 4096 : 200_000);

        self::assertFalse($compactor->ensure($this->run, 'system', 40, 4000), 'far from the threshold of its own model');
        $this->runs->switchModel($this->run->id, 'small/model');
        $run = $this->runs->find($this->run->id);
        self::assertNotNull($run);
        self::assertTrue($compactor->ensure($run, 'system', 40, 4000), 'the stand-in has a small window');
    }

    public function testTheSummaryIsAskedToKeepToASizeWellUnderItsLimit(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);
        $compactor = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now, fullWindowOf: static fn(string $model): int => 1_000_000);

        $compactor->ensure($this->run, 'system', 40, 4000);

        self::assertSame(12_000, $this->llm->requests[0]->maxTokens);
        self::assertStringContainsString('примерно до 204 токенов', $this->llm->requests[0]->messages[0]->content);
    }

    /** what a tool said long ago is in the summary, though the agent itself got it cut */
    public function testTheSummaryIsWrittenFromTheResultsAsTheyCame(): void {
        $this->user(str_repeat('з', 2000));
        $this->tool(str_repeat('x', 900) . ' ФАКТ 42');
        $this->tool(str_repeat('z', 4400));
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 5000, force: true));

        self::assertNotSame([], $this->transcript->compact);
        self::assertStringContainsString('ФАКТ 42', $this->llm->requests[0]->messages[1]->content);
    }

    public function testOnlyAsManyOldResultsAreCutAsNeeded(): void {
        $this->summaryRests();
        $this->user('задача');
        $this->tool(str_repeat('a', 12_000));
        $this->tool(str_repeat('b', 4000));
        $this->tool(str_repeat('z', 4400));

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 3200));

        self::assertStringContainsString('убран из контекста', $this->contents()[2]);
        self::assertSame(str_repeat('b', 4000), $this->contents()[4], 'what was read later stays whole');
    }

    /** spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия — the prompt and the tools are no part of the conversation */
    public function testThePromptAndTheToolsStandBesideTheVolume(): void {
        $this->longRun();
        $compactor = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now, fullWindowOf: static fn(string $model): int => 1_000_000);

        self::assertFalse($compactor->ensure($this->run, 'system', 40, 5000, fixed: 2000), '3000 of the conversation: under 3072');
        self::assertSame([], $this->llm->requests);
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);
        $compactor = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now, fullWindowOf: static fn(string $model): int => 1_000_000);
        self::assertTrue($compactor->ensure($this->run, 'system', 40, 5100, fixed: 2000));
    }

    /** spec: brief/agent-loop.md#начало-истории */
    public function testAFullHistoryIsCompactedUnderTheThresholdButNotRightAfterAFailure(): void {
        $this->longRun();
        $no = static fn(): LlmException => new LlmException(ErrorKind::BadRequest, 'no');
        $this->llm = new ScriptedLlm([$no(), $no(), ScriptedLlm::text('Резюме')]);
        $compactor = $this->compactor();

        self::assertFalse($compactor->ensure($this->run, 'system', 40, 2000), 'the volume alone is no reason');
        self::assertSame([], $this->llm->requests);

        $compactor->ensure($this->run, 'system', 40, 2000, full: true);
        self::assertNull($this->conversations->compaction(1)->summary, 'a failed summary leaves no stub in place of the history');
        $asked = count($this->llm->requests);
        $compactor->ensure($this->run, 'system', 40, 2000, full: true);
        self::assertCount($asked, $this->llm->requests, 'the pause after a failure holds');

        $this->now = $this->now->modify('+1 day');
        self::assertTrue($compactor->ensure($this->run, 'system', 40, 2000, full: true));
        self::assertSame('Резюме', $this->conversations->compaction(1)->summary);
    }

    /** spec: brief/agent-loop.md#резюме-поверх-запроса-хода */
    public function testOldResultsAreNotCutBeforeTheSummaryOfTheTurn(): void {
        $this->longRun();
        $before = $this->contents();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме, ключ sk-ant-api03-' . str_repeat('a', 40))]);
        $asked = [];
        $compactor = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now, fullWindowOf: static fn(string $model): int => 100_000);
        $turn = static function (string $instruction, int $limit) use (&$asked): \Mercurius\Llm\ChatRequest {
            $asked[] = $limit;
            return new \Mercurius\Llm\ChatRequest('main/model', [Message::user($instruction)], [], max(1, $limit));
        };

        self::assertTrue($compactor->ensure($this->run, 'system', 40, 20_000, turn: $turn));

        self::assertSame([24_000], $asked);
        self::assertSame($before, $this->contents(), 'nothing was cut');
        $summary = (string) $this->conversations->compaction(1)->summary;
        self::assertStringStartsWith('Резюме', $summary);
        self::assertStringNotContainsString(str_repeat('a', 40), $summary);

        $this->llm = new ScriptedLlm([ScriptedLlm::text('x')]);
        self::assertFalse((new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now))->ensure($this->run, 'system', 40, 100, turn: $turn), 'under the threshold');
    }

    public function testMessagesTheRequestDoesNotShowAreInTheInstructionMasked(): void {
        $this->transcript->appendUser(1, null, 'раннее слово, ключ sk-ant-api03-' . str_repeat('b', 40));
        for ($i = 0; $i < 4; $i++) {
            $this->transcript->appendUser(1, null, 'сообщение ' . $i . str_repeat(' слово', 2000));
        }
        $this->user('сейчас');
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);
        $turn = static fn(string $instruction, int $limit): \Mercurius\Llm\ChatRequest => new \Mercurius\Llm\ChatRequest('main/model', [Message::user($instruction)], [], max(1, $limit));
        $compactor = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now, fullWindowOf: static fn(string $model): int => 100_000);

        self::assertTrue($compactor->ensure($this->run, 'system', 4, 20_000, turn: $turn));
        $asked = $this->llm->requests[0];
        self::assertSame('main/model', $asked->model);
        self::assertStringContainsString('раннее слово', $asked->messages[0]->content);
        self::assertStringNotContainsString(str_repeat('b', 40), $asked->messages[0]->content);
    }

    public function testWithoutRoomTheTurnIsNotAsked(): void {
        $this->assertTheCheapModelWrites(25_000, false);
    }

    public function testAfterTheProviderRefusedTheLengthTheTurnIsNotAsked(): void {
        $this->assertTheCheapModelWrites(100_000, true);
    }

    private function assertTheCheapModelWrites(int $full, bool $force): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);
        $turn = static fn(string $instruction, int $limit): \Mercurius\Llm\ChatRequest => new \Mercurius\Llm\ChatRequest('main/model', [Message::user($instruction)], [], max(1, $limit));
        $compactor = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now, fullWindowOf: static fn(string $model): int => $full);

        self::assertTrue($compactor->ensure($this->run, 'system', 40, 20_000, force: $force, turn: $turn));
        self::assertSame('cheap/model', $this->llm->requests[0]->model);
    }

    private function user(string $text): void {
        $this->transcript->appendUser(1, $this->run->id, $text);
    }

    private function say(string $text): void {
        $this->transcript->appendAssistant(1, $this->run->id, $text, []);
    }

    private function tool(string $result, string $name = 'read_file'): void {
        $id = 'c' . ++$this->calls;
        $this->transcript->appendAssistant(1, $this->run->id, '', [new StoredToolCall($id, 0, $name, [], '{}', DangerClass::Read, ToolCallStatus::Pending)]);
        $this->transcript->appendToolResult(1, $this->run->id, $id, ToolCallStatus::Done, $result);
    }

    /** @return list<string> */
    private function contents(): array {
        return array_map(static fn(Message $m): string => $m->content, $this->transcript->runMessages($this->run->id));
    }

    public function testBelowThresholdNothingChanges(): void {
        $this->user('задача');
        $this->tool(str_repeat('x', 500));

        self::assertFalse($this->compactor()->ensure($this->run, 'system', 40, 100));
        self::assertSame(str_repeat('x', 500), $this->contents()[2]);
    }

    /** spec: brief/memory.md#ушедшее-из-контекста */
    public function testACutResultNamesItsMessage(): void {
        $this->summaryRests();
        $this->user('задача');
        $this->tool(str_repeat('x', 5000));
        $this->tool(str_repeat('z', 4400));

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 4000, wayBack: true));

        self::assertStringEndsWith(' Целиком — history_search: conversation_id=1, message_id=3.]', $this->contents()[2]);
    }

    /** spec: brief/memory.md#ушедшее-из-контекста — written by the code: a model left it out */
    public function testTheSummaryPointsToTheWayBack(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Сделано: подумал.')]);

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 4000, wayBack: true));

        $message = (string) $this->compactor()->summaryMessage(1);
        self::assertStringEndsWith('history_search с where=here.]', $message);
        self::assertStringContainsString('[Сжатые сообщения беседы #1 (по №', $message);
    }

    public function testWithoutTheToolTheSummaryNamesNoWayBack(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Сделано: подумал.')]);

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 4000));

        self::assertStringNotContainsString('history_search', (string) $this->compactor()->summaryMessage(1));
    }

    public function testACutStandsInWhileTheSummaryRests(): void {
        $this->summaryRests();
        $this->user('задача');
        $this->tool(str_repeat('x', 5000));
        $this->tool(str_repeat('y', 150));
        $this->tool(str_repeat('z', 4400));

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 4000));

        $contents = $this->contents();
        self::assertSame(str_repeat('x', 200) . "\n[Старый результат инструмента убран из контекста (5000 символов).]", $contents[2]);
        self::assertSame(str_repeat('y', 150), $contents[4]);
        self::assertSame(str_repeat('z', 4400), $contents[6]);
    }

    /** spec: brief/agent-loop.md#запуск-начатый-внешними-данными */
    public function testAPrunedOutsideResultKeepsItsFrameClosed(): void {
        $this->summaryRests();
        $this->user('задача');
        $this->tool(\OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper::wrap('web', str_repeat('x', 5000)));
        $this->tool(str_repeat('z', 4400));

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 4000));

        self::assertStringContainsString("\n</untrusted-data>\n[Старый результат инструмента убран", $this->contents()[2], 'the words of the agent are outside the frame');
    }

    public function testPrunedSpilledResultKeepsItsPath(): void {
        $this->summaryRests();
        $this->user('задача');
        $this->tool(str_repeat('x', 5000) . "\n…\n[Полный результат (90000 символов) сохранён: .mercurius/results/7/c1.txt. Читай его через read_file.]");
        $this->tool(str_repeat('z', 4400));

        $this->compactor()->ensure($this->run, 'system', 40, 4000);

        self::assertStringContainsString('Полный — в .mercurius/results/7/c1.txt', $this->contents()[2], 'a row of before the column');
    }

    /** spec: brief/agent-loop.md#файлы-результатов */
    public function testThePathOfAPrunedResultComesFromItsColumnNotFromItsWords(): void {
        $this->summaryRests();
        $this->user('задача');
        $this->tool('status: ok. see read_file ' . str_repeat('x', 5000));
        $this->tool(str_repeat('z', 4400));

        $this->compactor()->ensure($this->run, 'system', 40, 4000);

        self::assertStringNotContainsString('Полный', $this->contents()[2]);
    }

    /** spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша */
    public function testTheLastChangeTellsACutFromASummary(): void {
        $this->summaryRests();
        $this->user('задача');
        $compactor = $this->compactor();
        $compactor->ensure($this->run, 'system', 40, 100);
        self::assertNull($compactor->lastChange());

        $this->tool(str_repeat('x', 9000));
        $this->tool(str_repeat('z', 4400));
        self::assertTrue($compactor->ensure($this->run, 'system', 40, 4000));
        self::assertSame(\OpenCCK\Domain\Agent\CacheMissCause::Prune, $compactor->lastChange());

        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);
        $compactor = $this->compactor();
        self::assertTrue($compactor->ensure($this->run, 'system', 40, 4000, force: true));
        self::assertSame(\OpenCCK\Domain\Agent\CacheMissCause::Compaction, $compactor->lastChange());
    }

    public function testOldResultsAreCutOnlyWhenTheSummaryFailed(): void {
        $this->user('задача');
        $this->tool(str_repeat('x', 9000));
        $this->tool(str_repeat('z', 4400));
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 4000));

        self::assertCount(1, $this->llm->requests, 'a cut would have been enough, yet the summary is written');
        self::assertSame([], $this->transcript->compact);
        self::assertSame('Резюме', $this->conversations->compaction(1)->summary);
        self::assertSame(0, $this->runs->find($this->run->id)?->promptAnchor);
    }

    public function testAFailedSummaryLeavesACut(): void {
        $this->user('задача');
        $this->tool(str_repeat('x', 9000));
        $this->tool(str_repeat('z', 4400));
        $down = new LlmException(ErrorKind::BadRequest, 'no');
        $this->llm = new ScriptedLlm([$down, $down, $down, $down]);

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 4000));

        self::assertCount(1, $this->transcript->compact);
        self::assertNull($this->conversations->compaction(1)->summary, 'it fits after the cut: no stub');
        self::assertSame(1, $this->conversations->compaction(1)->failures);
    }

    /** after a failed summary the model is not asked for a while */
    private function summaryRests(): void {
        $this->conversations->compactionFailed(1, $this->now->modify('+600 seconds'));
    }

    /** spec: brief/agent-loop.md#опорный-замер — only a request that was rewritten loses the count of the provider */
    public function testOnlyARewrittenRequestLosesTheAnchor(): void {
        $this->longRun();
        $this->runs->settle($this->run->id, 0, 0, 3200, 5);
        $down = new LlmException(ErrorKind::Server, 'down');
        $this->llm = new ScriptedLlm([$down, $down]);

        self::assertFalse($this->compactor()->ensure($this->run, 'system', 40, 3200), 'no summary came, the request is the same');
        self::assertSame(3200, $this->runs->find($this->run->id)?->promptAnchor);

        $this->now = $this->now->modify('+1 hour');
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);
        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 3200));
        self::assertSame(0, $this->runs->find($this->run->id)?->promptAnchor);
    }

    /** After three failures a stub takes the place of the talk only when the request does not fit without it. */
    public function testARequestThatFitsAfterACutIsNotReplacedByAStub(): void {
        for ($i = 0; $i < 3; $i++) {
            $this->conversations->compactionFailed(1, $this->now->modify('-1 hour'));
        }
        $this->user(str_repeat('з', 2000));
        $this->tool(str_repeat('x', 2000));
        $this->tool(str_repeat('z', 4400));

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 3200));

        self::assertSame([], $this->llm->requests);
        self::assertNull($this->conversations->compaction(1)->summary);
    }

    /** spec: brief/agent-loop.md#сжатие-контекста */
    public function testPruningThatFreesLittleGoesOnToASummaryAtOnce(): void {
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);
        $this->user(str_repeat('з', 2000));
        $this->tool(str_repeat('x', 2000));
        $this->tool(str_repeat('z', 4400));

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 3200));

        self::assertCount(1, $this->llm->requests, 'a step later the request would be over the threshold again');
        self::assertStringStartsWith('Резюме', (string) $this->conversations->compaction(1)->summary);
    }

    /** spec: brief/agent-loop.md#сжатие-контекста — the tools the model is offered are in the estimate of the call, not in the texts */
    public function testPruningThatLeavesTheRequestOverTheThresholdGoesOnToASummary(): void {
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);
        $this->user(str_repeat('з', 2000));
        $this->tool(str_repeat('x', 1000));
        $this->tool(str_repeat('z', 4400));

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 5000));

        self::assertCount(1, $this->llm->requests, 'the texts are short, the whole request is not');
        self::assertStringStartsWith('Резюме', (string) $this->conversations->compaction(1)->summary);
    }

    public function testASmallMiddleIsNotSummarisedAgainAndAgain(): void {
        $this->user('задача');
        $this->tool(str_repeat('x', 500));
        $this->tool(str_repeat('z', 4400));

        self::assertFalse($this->compactor()->ensure($this->run, 'system', 40, 9000));

        self::assertSame([], $this->llm->requests, 'what is over the threshold is not the conversation');
        self::assertSame([], $this->transcript->compact, 'nor is it cut: that would not help either');
    }

    public function testASummaryTheCheapModelDoesNotWriteIsWrittenByTheModelOfTheRun(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([new LlmException(ErrorKind::Network, 'down'), ScriptedLlm::text('Резюме основной')]);

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 3200));

        self::assertSame(['cheap/model', 'main/model'], array_map(static fn(\Mercurius\Llm\ChatRequest $r): string => $r->model, $this->llm->requests));
        $compaction = $this->conversations->compaction(1);
        self::assertStringStartsWith('Резюме основной', (string) $compaction->summary);
        self::assertSame(0, $compaction->failures);
    }

    public function testTheSummaryThinksAsMuchAsTheCheapRole(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([new LlmException(ErrorKind::Network, 'down'), ScriptedLlm::text('Резюме')]);
        $compactor = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now, effortOf: static fn(): string => 'low');

        $compactor->ensure($this->run, 'system', 40, 4000);

        self::assertSame(['low', 'low'], array_map(static fn(\Mercurius\Llm\ChatRequest $r): ?string => $r->reasoningEffort, $this->llm->requests));
    }

    public function testACheapModelThatDidNotAnswerIsLeftAloneForAWhile(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([new LlmException(ErrorKind::Network, 'down'), ScriptedLlm::text('Первое'), ScriptedLlm::text('Второе'), ScriptedLlm::text('Третье')]);
        $compactor = $this->compactor();
        $asked = fn(): array => array_map(static fn(\Mercurius\Llm\ChatRequest $r): string => $r->model, $this->llm->requests);
        $compactor->ensure($this->run, 'system', 40, 3200);

        $this->say(str_repeat('думаю ', 2000));
        $this->tool(str_repeat('z', 4400));
        $compactor->ensure($this->run, 'system', 40, 6000);
        self::assertSame(['cheap/model', 'main/model', 'main/model'], $asked(), 'the person does not wait for it again');

        $this->now = $this->now->modify('+16 minutes');
        $this->say(str_repeat('думаю ', 2000));
        $this->tool(str_repeat('z', 4400));
        $compactor->ensure($this->run, 'system', 40, 6000);
        self::assertSame(['cheap/model', 'main/model', 'main/model', 'cheap/model'], $asked());
    }

    /** spec: brief/agent-loop.md#сжатие-контекста — a long answer cut for the summary was told as an answer that broke off */
    public function testALongMessageIsShownToTheSummaryWithItsEndAndSaidToBeWhole(): void {
        $this->user('исходная задача');
        $this->say('НАЧАЛО ' . str_repeat('думаю ', 2000) . ' КОНЕЦ');
        $this->tool(str_repeat('z', 4400));
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);

        $this->compactor()->ensure($this->run, 'system', 40, 4000);

        $asked = $this->llm->requests[0]->messages[1]->content;
        self::assertStringContainsString('НАЧАЛО', $asked);
        self::assertStringContainsString(' КОНЕЦ', $asked);
        self::assertStringContainsString('само сообщение целое', $asked);
        self::assertLessThan(7000, mb_strlen($asked));
    }

    public function testTheTurnIsToldThatASummaryBegan(): void {
        $told = new \ArrayObject();
        $began = static function () use ($told): void {
            $told->append(true);
        };
        $this->user('задача');
        $this->tool(str_repeat('x', 9000));
        $this->tool(str_repeat('z', 4400));
        $this->summaryRests();
        $this->compactor()->ensure($this->run, 'system', 40, 4000, began: $began);
        self::assertCount(0, $told, 'cutting old results takes no time');
        $this->now = $this->now->modify('+700 seconds');

        $this->say(str_repeat('думаю ', 2000));
        $this->tool(str_repeat('z', 4400));
        $this->compactor()->ensure($this->run, 'system', 40, 6000, began: $began);
        self::assertCount(1, $told);
    }

    public function testASummaryThatDoesNotComeDoesNotHoldTheTurn(): void {
        $llm = new ScriptedLlm([ScriptedLlm::text('поздно')]);
        $llm->delay = 5.0;
        $calls = new InMemoryLlmCallRepository();
        $compactor = new ContextCompactor($llm, $this->transcript, $this->conversations, $this->runs, $calls, self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now, silenceSeconds: 0.1);
        $this->user(str_repeat('з', 2000));
        $this->say(str_repeat('о', 4000));
        $this->tool(str_repeat('z', 4400));

        self::assertTrue($compactor->ensure($this->run, 'system', 40, 4000), 'nearly full: the stub stands in');
        self::assertStringContainsString(\Mercurius\I18n\t(CompactionSummary::STUB), (string) $this->conversations->compaction(1)->summary);
        self::assertSame('timeout', $calls->calls[0]->errorKind ?? null);
    }

    /** spec: brief/agent-loop.md#сжатие-контекста — a model that writes is waited for, a silent one is not */
    public function testALongSummaryIsWaitedForWhileItIsWritten(): void {
        [$compactor, $calls] = $this->writing(12, 0.05, silence: 0.3, total: 10.0);

        self::assertTrue($compactor->ensure($this->run, 'system', 40, 4000));

        self::assertStringContainsString(str_repeat('слово ', 12), (string) $this->conversations->compaction(1)->summary);
        self::assertCount(1, $calls->calls);
        self::assertNull($calls->calls[0]->errorKind);
    }

    public function testASummaryWithoutEndIsCutOff(): void {
        [$compactor, $calls] = $this->writing(1000, 0.05, silence: 0.3, total: 0.4);

        $compactor->ensure($this->run, 'system', 40, 4000);

        self::assertSame('timeout', $calls->calls[0]->errorKind ?? null);
    }

    /**
     * A compactor whose model writes a summary word by word.
     *
     * @return array{ContextCompactor, InMemoryLlmCallRepository}
     */
    private function writing(int $words, float $pause, float $silence, float $total): array {
        $llm = new class ($words, $pause) implements \Mercurius\Llm\LlmClient {
            public function __construct(private readonly int $words, private readonly float $pause) {}

            public function complete(\Mercurius\Llm\ChatRequest $request, ?\Amp\Cancellation $cancellation = null): \Mercurius\Llm\ChatResponse {
                throw new LlmException(ErrorKind::Network, 'an answer that comes whole looks like silence');
            }

            public function stream(\Mercurius\Llm\ChatRequest $request, ?\Amp\Cancellation $cancellation = null): iterable {
                for ($i = 0; $i < $this->words; $i++) {
                    \Amp\delay($this->pause, cancellation: $cancellation);
                    yield new \Mercurius\Llm\TextDelta('слово ');
                }
                yield new \Mercurius\Llm\StreamEnd(ScriptedLlm::text(str_repeat('слово ', $this->words) . '.'));
            }
        };
        $calls = new InMemoryLlmCallRepository();
        $this->user(str_repeat('з', 2000));
        $this->say(str_repeat('о', 4000));
        $this->tool(str_repeat('z', 4400));
        $compactor = new ContextCompactor($llm, $this->transcript, $this->conversations, $this->runs, $calls, self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now, silenceSeconds: $silence, totalSeconds: $total);
        return [$compactor, $calls];
    }

    public function testTailNeverStartsWithAToolResult(): void {
        $entries = [
            new TranscriptEntry(1, Message::user('задача')),
            new TranscriptEntry(2, Message::assistant('', [new ToolCall('a', 'read_file', '{}'), new ToolCall('b', 'read_file', '{}')])),
            new TranscriptEntry(3, Message::toolResult('a', 'короткий'), 'read_file'),
            new TranscriptEntry(4, Message::toolResult('b', str_repeat('z', 8000)), 'read_file'),
        ];

        self::assertSame(1, ContextCompactor::boundary($entries, 1024));
        self::assertSame(MessageRole::Assistant, $entries[ContextCompactor::boundary($entries, 1024)]->message->role);
    }

    /** spec: brief/agent-loop.md#сжатие-контекста — a line of another place may be written between a call and its result */
    public function testAResultInTheTailBringsItsCallBehindAForeignLine(): void {
        $entries = [
            new TranscriptEntry(1, Message::user('задача')),
            new TranscriptEntry(2, Message::assistant('', [new ToolCall('a', 'read_file', '{}')])),
            new TranscriptEntry(3, Message::user('строка без запуска')),
            new TranscriptEntry(4, Message::toolResult('a', str_repeat('z', 4000)), 'read_file'),
        ];

        self::assertSame(1, ContextCompactor::boundary($entries, 1005));
    }

    /** spec: brief/agent-loop.md#сжатие-контекста — the request holds the last 40 lines, the summary answers for them all */
    public function testTheSummaryReadsEveryLineAfterTheBoundary(): void {
        for ($i = 1; $i <= 45; $i++) {
            $this->transcript->appendUser(1, null, "строка-{$i}-" . str_repeat('а', 300));
        }
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 9000));

        self::assertStringContainsString('строка-1-', $this->llm->requests[0]->messages[1]->content);
        self::assertStringContainsString('строка-45-', $this->llm->requests[0]->messages[1]->content);
    }

    /** spec: brief/agent-loop.md#сжатие-контекста — nothing falls between the summary and the request */
    public function testEveryMessageIsInTheSummaryOrInTheRequest(): void {
        $this->user('ПЕРВОЕ ' . str_repeat('з', 2000));
        $this->say('ВТОРОЕ ' . str_repeat('думаю ', 1500));
        $this->transcript->appendUser(1, null, 'БЕЗ-ЗАПУСКА');
        $this->say('ТРЕТЬЕ ' . str_repeat('думаю ', 400));
        $this->tool('ЧЕТВЁРТОЕ ' . str_repeat('z', 4300));
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Резюме')]);

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 5000));

        $upto = $this->conversations->compaction(1)->uptoId;
        $left = implode("\n", array_map(static fn(TranscriptEntry $e): string => $e->message->content, [...$this->transcript->historyEntries(1, $this->run->id, 40, $upto), ...$this->transcript->runEntries($this->run->id, $upto)]));
        foreach (['ПЕРВОЕ', 'ВТОРОЕ', 'БЕЗ-ЗАПУСКА', 'ТРЕТЬЕ', 'ЧЕТВЁРТОЕ'] as $mark) {
            self::assertStringContainsString($mark, $this->llm->requests[0]->messages[1]->content . $left);
        }
    }

    /** the mark of a cut is a column: the words of it in a fresh result say nothing, in whatever language they are */
    public function testWordsOfACutInAFreshResultDoNotHideIt(): void {
        $this->summaryRests();
        $this->user('задача');
        $this->tool('[Старый результат инструмента убран ' . str_repeat('x', 9000));
        $this->tool(str_repeat('z', 4400));

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 4000));

        self::assertLessThan(1000, mb_strlen($this->contents()[2]));
        $cut = $this->transcript->compact;
        $this->compactor()->ensure($this->run, 'system', 40, 3100);
        self::assertSame($cut, $this->transcript->compact, 'a cut result is not cut again');
    }

    /** A middle the pruning cannot shrink: long thoughts of the agent, then a tail of 4400 characters. */
    private function longRun(): void {
        $this->user('исходная задача');
        $this->say(str_repeat('думаю ', 2000));
        $this->user('уточнение посреди задачи');
        $this->say(str_repeat('ещё ', 1000));
        $this->tool(str_repeat('z', 4400));
    }

    public function testMiddleIsSummarisedByTheCheapModel(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Цель: задача. Сделано: подумал.')]);

        self::assertTrue($this->compactor()->ensure($this->run, 'system', 40, 4000));

        $request = $this->llm->requests[0];
        self::assertSame('cheap/model', $request->model);
        self::assertSame([], $request->tools);
        self::assertStringContainsString('думаю', $request->messages[1]->content);
        $compaction = $this->conversations->compaction(1);
        self::assertSame('Цель: задача. Сделано: подумал.', $compaction->summary);
        self::assertStringStartsWith(\Mercurius\I18n\t(CompactionSummary::HEADER), (string) $this->compactor()->summaryMessage(1));
        self::assertSame(0, $this->runs->find($this->run->id)?->turns, 'compaction takes no turn of the run');
        // The tail starts at the call whose result is the last message.
        self::assertSame(4, $compaction->uptoId);
    }

    public function testTheInstructionsOfTheSummaryComeFromTheSkillWhenItIsThere(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('резюме'), ScriptedLlm::text('резюме')]);
        $compactor = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), self::WINDOW, 'cheap/model', new NullLogger(), fn(): DateTimeImmutable => $this->now, instructions: 'Шаблон из скилла');

        $compactor->ensure($this->run, 'system', 40, 4000);

        self::assertStringStartsWith('Шаблон из скилла', $this->llm->requests[0]->messages[0]->content);
    }

    public function testWithoutTheSkillTheBuiltInInstructionsAreUsed(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('резюме')]);

        $this->compactor()->ensure($this->run, 'system', 40, 4000);

        self::assertStringStartsWith(\Mercurius\I18n\t(CompactionSummary::SYSTEM), $this->llm->requests[0]->messages[0]->content);
    }

    public function testTheSkillIsReadFromItsFolder(): void {
        $dir = sys_get_temp_dir() . '/compact-skill-' . bin2hex(random_bytes(4));
        mkdir($dir . '/context-compact', 0777, true);
        file_put_contents($dir . '/context-compact/SKILL.md', "---\nname: context-compact\ndescription: Пересказ середины беседы при сжатии контекста\n---\n\n# Пересказ\n\nРазделы: цель, сделано.\n");
        try {
            self::assertSame("# Пересказ\n\nРазделы: цель, сделано.", CompactionSummary::fromSkills($dir));
            self::assertNull(CompactionSummary::fromSkills($dir . '/none'));
        } finally {
            unlink($dir . '/context-compact/SKILL.md');
            rmdir($dir . '/context-compact');
            rmdir($dir);
        }
    }

    public function testUserMessagesOfTheCompactedPartStayVerbatim(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('резюме')]);

        $this->compactor()->ensure($this->run, 'system', 40, 4000);

        $summary = (string) $this->compactor()->summaryMessage(1);
        self::assertStringContainsString("- исходная задача\n- уточнение посреди задачи", $summary);
    }

    public function testTheLivePlanGoesNextToTheSummaryWithOnlyWhatIsLeft(): void {
        // spec: brief/agent-loop.md#список-дел-беседы — after compaction the model sees what is still to do, not what is done
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('резюме')]);
        $store = new \Mercurius\Todo\Infrastructure\InMemoryTodoStore();
        $store->save('conversation:1', (new \Mercurius\Todo\TodoList())->write([
            ['id' => '1', 'content' => 'Собрать ленты', 'status' => 'completed'],
            ['id' => '2', 'content' => 'Написать дайджест', 'status' => 'in_progress'],
        ]), 0);
        $compactor = $this->compactor();
        $compactor->usePlan(new \OpenCCK\App\Agent\ConversationTodoList($store));

        $compactor->ensure($this->run, 'system', 40, 4000);
        $summary = (string) $compactor->summaryMessage(1);

        self::assertStringContainsString('[>] 2. Написать дайджест', $summary);
        self::assertStringNotContainsString('Собрать ленты', $summary);
    }

    private function todo(\Mercurius\Todo\Infrastructure\InMemoryTodoStore $store, string $item): void {
        $place = $store->load('conversation:1');
        $store->save('conversation:1', $place->write([['id' => '1', 'content' => $item, 'status' => 'pending']]), 0);
    }

    /** spec: brief/agent-loop.md#готовое-сообщение-резюме — it stands at the start of every request: a change of it costs the whole cache */
    public function testTheSummaryMessageIsKeptAsWritten(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('резюме')]);
        $store = new \Mercurius\Todo\Infrastructure\InMemoryTodoStore();
        $this->todo($store, 'Собрать ленты');
        $compactor = $this->compactor();
        $compactor->usePlan(new \OpenCCK\App\Agent\ConversationTodoList($store));
        $compactor->ensure($this->run, 'system', 40, 4000);
        $message = (string) $compactor->summaryMessage(1);

        $this->todo($store, 'Другое дело');

        self::assertSame($message, $compactor->summaryMessage(1));
        self::assertStringContainsString(\Mercurius\I18n\t('context.summary_prompt.todo_snapshot'), $message, 'it says that the list is of that moment');
        self::assertStringContainsString('Собрать ленты', $message);
        self::assertTrue($this->conversations->todoTold(1), 'when the list closes, this has to be said');
    }

    public function testTheSummaryMessageDoesNotFollowTheModelOfTheConversation(): void {
        for ($i = 1; $i <= 20; $i++) {
            $this->user(sprintf('сообщение %02d ', $i) . str_repeat('а', 3000));
        }
        $this->conversations->setMeta(1, 'system', 'small/model');
        $compactor = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), self::WINDOW, 'cheap/model', new NullLogger(), windowOf: static fn(string $model): int => $model === 'small/model' ? 4000 : 100_000);
        $this->conversations->saveSummary(1, 'резюме', 1000);
        $message = $compactor->summaryMessage(1);

        $this->conversations->switchModel(1, 'large/model');

        self::assertNotNull($message);
        self::assertSame($message, $compactor->summaryMessage(1));
    }

    public function testAnOlderSummaryIsKeptFromItsFirstLoad(): void {
        $this->user('вопрос');
        $this->conversations->saveSummary(1, 'резюме', 1);
        self::assertNull($this->conversations->compaction(1)->message);

        $message = $this->compactor()->summaryMessage(1);

        self::assertStringContainsString('резюме', (string) $message);
        self::assertSame($message, $this->conversations->compaction(1)->message);
    }

    /** spec: brief/memory.md#запись-сведения-о-людях-и-забывание */
    public function testAFactForgottenDuringACompactionIsNotWritten(): void {
        $this->longRun();
        $forgotten = new \OpenCCK\App\Memory\ForgottenTexts();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('Итог: код от сейфа 11-22, лента собрана')]);
        $compactor = $this->compactor();
        $compactor->useForgotten($forgotten);

        $compactor->ensure($this->run, 'system', 40, 4000, began: static fn() => $forgotten->remember('код от сейфа 11-22', '(забыто)'));

        $saved = $this->conversations->compaction(1);
        foreach ([$saved->summary, $saved->message] as $text) {
            self::assertStringNotContainsString('11-22', (string) $text);
            self::assertStringContainsString('(забыто), лента собрана', (string) $text);
        }
    }

    public function testSecondCompactionUpdatesTheSummary(): void {
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('первое резюме'), ScriptedLlm::text('второе резюме')]);
        $this->compactor()->ensure($this->run, 'system', 40, 4000);
        $this->say(str_repeat('снова ', 2000));
        $this->tool(str_repeat('w', 4400));

        $this->compactor()->ensure($this->run, 'system', 40, 4000);

        self::assertStringContainsString('первое резюме', $this->llm->requests[1]->messages[1]->content);
        self::assertStringContainsString('второе резюме', (string) $this->conversations->compaction(1)->summary);
        self::assertStringNotContainsString('думаю', $this->llm->requests[1]->messages[1]->content);
    }

    public function testFailuresBackOffThenFallBackToAStub(): void {
        $this->longRun();
        $down = new LlmException(ErrorKind::Server, 'down');
        $this->llm = new ScriptedLlm([$down, $down, $down, $down]);
        $compactor = $this->compactor();

        $compactor->ensure($this->run, 'system', 40, 3200);
        self::assertSame(1, $this->conversations->compaction(1)->failures);
        $compactor->ensure($this->run, 'system', 40, 3200);
        self::assertCount(2, $this->llm->requests, 'both models were asked once; waits out 60 s');

        $this->now = $this->now->modify('+61 seconds');
        $compactor->ensure($this->run, 'system', 40, 3200);
        $this->now = $this->now->modify('+299 seconds');
        $compactor->ensure($this->run, 'system', 40, 3200);
        self::assertCount(3, $this->llm->requests, 'only the model of the run was asked again; waits out 300 s');
        $this->now = $this->now->modify('+2 seconds');
        $compactor->ensure($this->run, 'system', 40, 3200);
        $this->now = $this->now->modify('+901 seconds');
        $compactor->ensure($this->run, 'system', 40, 3200);

        self::assertCount(4, $this->llm->requests);
        $compaction = $this->conversations->compaction(1);
        self::assertSame(0, $compaction->failures);
        self::assertStringContainsString(\Mercurius\I18n\t(CompactionSummary::STUB), (string) $compaction->summary);
        self::assertStringContainsString('- исходная задача', (string) $compactor->summaryMessage(1));
    }

    public function testNearlyFullDuringCooldownUsesTheStub(): void {
        $this->longRun();
        $down = new LlmException(ErrorKind::Server, 'down');
        $this->llm = new ScriptedLlm([$down, $down]);
        $compactor = $this->compactor();
        $compactor->ensure($this->run, 'system', 40, 3200);

        self::assertTrue($compactor->ensure($this->run, 'system', 40, 4000));

        self::assertCount(2, $this->llm->requests);
        self::assertStringContainsString(\Mercurius\I18n\t(CompactionSummary::STUB), (string) $this->conversations->compaction(1)->summary);

        $this->say(str_repeat('думаю ', 2000));
        $this->tool(str_repeat('z', 4400));
        $this->conversations->compactionFailed(1, $this->now->modify('+60 seconds'));
        self::assertTrue($compactor->ensure($this->run, 'system', 40, 6000));
        self::assertSame(1, substr_count((string) $this->conversations->compaction(1)->summary, \Mercurius\I18n\t(CompactionSummary::STUB)), 'a stub over a stub says it once');
    }

    public function testStubsDoNotRepeatTheUserList(): void {
        $this->longRun();
        $this->failThreeTimes();
        $compactor = $this->compactor();
        $compactor->ensure($this->run, 'system', 40, 4000);
        $this->say(str_repeat('снова ', 2000));
        $this->tool(str_repeat('w', 4400));
        $this->failThreeTimes();

        $compactor->ensure($this->run, 'system', 40, 4000);

        self::assertSame([], $this->llm->requests);
        self::assertSame(1, substr_count((string) $compactor->summaryMessage(1), '- исходная задача'));
        self::assertSame(0, substr_count((string) $this->conversations->compaction(1)->summary, '- исходная задача'));
    }

    private function failThreeTimes(): void {
        for ($i = 0; $i < 3; $i++) {
            $this->conversations->compactionFailed(1, $this->now->modify('-1 second'));
        }
    }

    /**
     * The message of a summary over these rows of the user's role, with a window of $window tokens.
     *
     * @param positive-int $window
     */
    private function over(int $window = 200_000): string {
        $this->conversations->saveSummary(1, 'резюме', count($this->transcript->messages));
        $wide = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), $window, 'cheap/model', new NullLogger());
        return (string) $wide->summaryMessage(1);
    }

    /** spec: brief/agent-loop.md#сжатие-контекста */
    public function testServiceBlocksDoNotEnterTheWordsBlock(): void {
        $this->transcript->appendUser(1, null, "шапка\n\nглянь отчёт\n\nФАКТЫ\n\nМАШИНЫ", null, new MessageView(MessageView::MEMBER, ['facts', 'machines']), 'глянь отчёт');
        $this->transcript->appendUser(1, null, 'ЗАМЕТКА О ДЕЙСТВИЯХ', null, MessageView::system());
        $this->transcript->appendUser(1, null, 'ЧУЖОЙ ОТВЕТ', null, new MessageView(MessageView::MEMBER), '');

        $message = $this->over();

        self::assertStringEndsWith("\n- глянь отчёт", $message);
        foreach (['ФАКТЫ', 'МАШИНЫ', 'ЗАМЕТКА', 'ЧУЖОЙ', 'шапка'] as $service) {
            self::assertStringNotContainsString($service, $message);
        }
    }

    public function testAnAssignmentOfAJobStaysWhole(): void {
        $task = "Собери ленты\n\n" . UntrustedWrapper::wrap('event', 'данные события');
        $this->transcript->appendUser(1, null, $task, null, MessageView::assignment());

        self::assertStringEndsWith('- ' . $task, $this->over());
    }

    public function testARowWithoutItsKindIsReadByItsText(): void {
        $this->transcript->appendUser(1, null, "старое\n\n" . t('agent.todo.header') . "\n- купить");
        $this->transcript->appendUser(1, null, sprintf(t('agent.agent_loop.actions_note'), 'mail ×1'));

        self::assertStringEndsWith('- старое', $this->over());
    }

    public function testALongMessageKeepsItsBeginningAndItsEnd(): void {
        $this->transcript->appendUser(1, null, '', null, new MessageView(MessageView::MEMBER), 'НАЧАЛО ' . str_repeat('а', 10_000) . ' КОНЕЦ');

        $message = $this->over();

        self::assertStringContainsString('НАЧАЛО', $message);
        self::assertStringEndsWith('КОНЕЦ', $message);
        self::assertLessThan(4200 + mb_strlen(t(CompactionSummary::HEADER) . t(CompactionSummary::USERS)), mb_strlen($message));
    }

    public function testAFrameCutInAMessageStaysClosed(): void {
        $this->transcript->appendUser(1, null, '', null, new MessageView(MessageView::MEMBER), UntrustedWrapper::wrap('forwarded', str_repeat('чужое ', 2000)) . "\n\nсвоё");

        $message = $this->over();

        self::assertSame(substr_count($message, '<untrusted-data source="forwarded">'), substr_count($message, '</untrusted-data>'));
        self::assertStringEndsWith("</untrusted-data>\n\nсвоё", $message);
    }

    public function testTheEarliestAndTheNewestMessagesStayAndTheRestIsCounted(): void {
        for ($i = 1; $i <= 30; $i++) {
            $this->user(sprintf('сообщение %02d ', $i) . str_repeat('а', 1900));
        }

        $message = $this->over();

        self::assertLessThan(25_500, mb_strlen($message));
        $shown = array_map(intval(...), preg_match_all('~сообщение (\d\d)~u', $message, $m) > 0 ? $m[1] : []);
        self::assertSame($shown, array_values(array_unique($shown)));
        $sorted = $shown;
        sort($sorted);
        self::assertSame($sorted, $shown, 'in order');
        self::assertSame([1, 2], array_slice($shown, 0, 2));
        self::assertSame([30], array_slice($shown, -1));
        self::assertStringContainsString(sprintf(t('context.context_compactor.rannih_soobscheniy_ne_pokazano_oni'), 30 - count($shown)), $message);
    }

    public function testASmallWindowGivesAnEighthOfItself(): void {
        for ($i = 1; $i <= 20; $i++) {
            $this->user(sprintf('сообщение %02d ', $i) . str_repeat('а', 3000));
        }

        $message = $this->over(8000);

        self::assertLessThan(4000 + 300 + mb_strlen(t(CompactionSummary::HEADER) . t(CompactionSummary::USERS)), mb_strlen($message));
        self::assertStringContainsString('сообщение 20', $message);
    }

    /**
     * The run asked $asked, and the boundary went past them all.
     *
     * @param list<string> $asked
     */
    private function inProgress(array $asked): string {
        foreach ($asked as $text) {
            $this->user($text);
        }
        $this->conversations->saveSummary(1, 'резюме', count($this->transcript->messages));
        $this->say('дальше');
        $wide = new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), 100_000, 'cheap/model', new NullLogger());
        $said = (string) $wide->inProgress($this->run);
        self::assertSame($said, $wide->inProgress($this->run), 'the same each time it is built');
        return $said;
    }

    /** spec: brief/agent-loop.md#поручение-в-работе-после-сжатия */
    public function testTheRequestInProgressIsRepeatedWordForWordWithItsNotes(): void {
        $said = $this->inProgress([str_repeat('з', 5000) . ' ГЛАВНОЕ-УСЛОВИЕ', 'и ещё одно']);

        self::assertStringStartsWith(\Mercurius\I18n\t('context.in_progress.header'), $said);
        self::assertStringEndsWith("ГЛАВНОЕ-УСЛОВИЕ\n\nи ещё одно", $said);
        self::assertStringNotContainsString('дальше', $said);
    }

    public function testNothingIsInProgressWhenTheBoundaryIsBeforeTheRun(): void {
        self::assertNull($this->compactor()->inProgress($this->run));
        $this->transcript->appendUser(1, null, 'прежнее');
        $this->conversations->saveSummary(1, 'резюме', 1);
        $this->user('поручение');
        self::assertNull($this->compactor()->inProgress($this->run), 'the run still sends its request itself');
    }

    public function testALongRequestKeepsItsBeginningAndItsEnd(): void {
        $said = $this->inProgress(['НАЧАЛО' . str_repeat('з', 40_000) . 'КОНЕЦ']);

        self::assertStringContainsString('НАЧАЛО', $said);
        self::assertStringEndsWith('КОНЕЦ', $said);
        self::assertStringContainsString('пропущено 24011 знаков', $said);
        self::assertLessThan(16_000 + 1000, mb_strlen($said));
    }

    public function testManyNotesKeepTheFirstAndTheLastWhole(): void {
        $asked = ['ПОРУЧЕНИЕ' . str_repeat('п', 3000)];
        for ($i = 1; $i <= 12; $i++) {
            $asked[] = "дописка-{$i}-" . str_repeat('д', 2500) . "-конец-{$i}";
        }
        $said = $this->inProgress($asked);

        self::assertStringContainsString($asked[0], $said);
        self::assertStringContainsString($asked[12], $said);
        self::assertStringContainsString($asked[11], $said);
        self::assertStringNotContainsString('дописка-1-', $said);
        self::assertMatchesRegularExpression('~Ещё сообщений этого запуска — \d+~u', $said);
        self::assertLessThan(16_000 + 1500, mb_strlen($said));
    }

    /** a frame cut off in the middle would take in the words of the person after it */
    public function testAFrameCutInTheRequestInProgressStaysClosed(): void {
        $said = $this->inProgress(['Разбери: ' . \OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper::wrap('web', str_repeat('чужое ', 6000)) . ' СЛОВА-ЧЕЛОВЕКА']);

        self::assertSame(2, substr_count($said, '<untrusted-data source="web">'));
        self::assertSame(2, substr_count($said, '</untrusted-data>'));
        self::assertStringEndsWith("</untrusted-data> СЛОВА-ЧЕЛОВЕКА", $said);
    }

    /** spec: brief/agent-loop.md#сжатие-контекста — the skill replaces the template, not this rule */
    public function testTheWriterOfTheSummaryIsToldThatFramedTextIsData(): void {
        foreach ([null, 'Шаблон из скилла'] as $instructions) {
            $this->conversations = new InMemoryConversationRepository();
            $this->conversations->openConversation(1, 'test', '1');
            $this->longRun();
            $this->llm = new ScriptedLlm([ScriptedLlm::text('резюме')]);
            (new ContextCompactor($this->llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), self::WINDOW, 'cheap/model', new NullLogger(), instructions: $instructions))->ensure($this->run, 'system', 40, 4000);

            self::assertStringContainsString(\Mercurius\I18n\t('context.summary_prompt.outside_rule'), $this->llm->requests[0]->messages[0]->content);
        }
    }

    public function testSecretsOfEarlierUserMessagesDoNotReachTheCheapModel(): void {
        $this->user('пароль от базы password=hunter2');
        $this->longRun();
        $this->llm = new ScriptedLlm([ScriptedLlm::text('первое'), ScriptedLlm::text('второе')]);
        $compactor = $this->compactor();
        $compactor->ensure($this->run, 'system', 40, 4000);
        $this->say(str_repeat('снова ', 2000));
        $this->tool(str_repeat('w', 4400));

        $compactor->ensure($this->run, 'system', 40, 4000);

        self::assertCount(2, $this->llm->requests);
        foreach ($this->llm->requests as $request) {
            self::assertStringNotContainsString('hunter2', $request->messages[1]->content);
        }
    }
}
