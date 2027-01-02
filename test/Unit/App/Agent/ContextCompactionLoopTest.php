<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\FinishReason;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\MessageRole;
use Mercurius\Llm\ToolCall;
use Mercurius\Llm\Usage;
use OpenCCK\App\Agent\AgentLoop;
use OpenCCK\App\Agent\Context\ContextCompactor;
use OpenCCK\App\Agent\Context\CompactionPoint;
use OpenCCK\App\Agent\Context\CompactionSummary;
use OpenCCK\App\Agent\Context\PointInForce;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolExecutor;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role as MemberRole;
use OpenCCK\Test\Support\FakeTool;
use OpenCCK\Test\Support\InMemoryConversationRepository;
use OpenCCK\Test\Support\InMemoryLlmCallRepository;
use OpenCCK\Test\Support\InMemoryRunRepository;
use OpenCCK\Test\Support\InMemoryTranscriptRepository;
use OpenCCK\Test\Support\RecordingObserver;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/**
 * Compaction inside the loop: a 4096-token window; scripted answers report no prompt tokens, so the loop estimates
 * by characters, as it does right after a compaction.
 */
final class ContextCompactionLoopTest extends AsyncTestCase {
    private InMemoryRunRepository $runs;
    private InMemoryTranscriptRepository $transcript;
    private InMemoryConversationRepository $conversations;
    private ToolRegistry $registry;

    protected function setUp(): void {
        parent::setUp();
        $this->runs = new InMemoryRunRepository();
        $this->transcript = new InMemoryTranscriptRepository();
        $this->conversations = new InMemoryConversationRepository();
        $this->conversations->openConversation(1, 'test', '1');
        $this->registry = new ToolRegistry();
        $this->registry->register(new FakeTool('read', handler: static fn(array $args, ToolContext $c): ToolResult => ToolResult::ok(str_repeat('r', 5000) . ' #' . bin2hex(random_bytes(4)))));
    }

    private static function call(string $id, string $thought = ''): ChatResponse {
        return new ChatResponse($thought, [new ToolCall($id, 'read', '{}')], FinishReason::ToolCalls, new Usage(0, 10), 'test/model', 'gen');
    }

    private static function answer(string $text): ChatResponse {
        return new ChatResponse($text, [], FinishReason::Stop, new Usage(0, 10), 'test/model', 'gen');
    }

    /**
     * @param positive-int $window
     * @param (\Closure(int): PointInForce)|null $pointOf
     */
    private function loop(ScriptedLlm $llm, int $window = 4096, ?\Closure $pointOf = null, ?int $full = null): AgentLoop {
        $compactor = new ContextCompactor($llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), $window, 'cheap/model', new NullLogger(), pointOf: $pointOf, fullWindowOf: $full === null ? null : static fn(string $model): int => $full);
        return new AgentLoop($llm, $this->runs, $this->transcript, $this->conversations, new InMemoryLlmCallRepository(), $this->registry, new ToolExecutor(), 100, null, 40, compactor: $compactor);
    }

    private function execute(AgentLoop $loop, string $task, ?RecordingObserver $observer = null): Run {
        $run = $this->runs->start(1, 1, 'test/model', new RunLimits(30, 1_000_000, 900, 120));
        self::assertNotNull($run);
        $this->transcript->appendUser(1, $run->id, $task);
        $agentOwner = new Member(1, MemberType::Human, MemberRole::admin(), null);
        return $loop->run($run, new MemberPolicy(null, $run->limits, null, false), $agentOwner, $observer ?? new RecordingObserver(), new NullCancellation());
    }

    /** Every tool result in the request follows the call that produced it. */
    private static function assertPairsIntact(ChatRequest $request): void {
        $open = [];
        foreach ($request->messages as $message) {
            foreach ($message->toolCalls as $call) {
                $open[$call->id] = true;
            }
            if ($message->role === MessageRole::Tool) {
                self::assertArrayHasKey((string) $message->toolCallId, $open, 'tool result without its call');
            }
        }
    }

    /** @return list<ChatRequest> requests to the main model */
    private static function main(ScriptedLlm $llm): array {
        return array_values(array_filter($llm->requests, static fn(ChatRequest $r): bool => $r->model === 'test/model'));
    }

    private static function lastMain(ScriptedLlm $llm): ChatRequest {
        $main = self::main($llm);
        self::assertNotSame([], $main);
        $last = end($main);
        self::assertInstanceOf(ChatRequest::class, $last);
        return $last;
    }

    private static function text(ChatRequest $request): string {
        return implode("\n", array_map(static fn(Message $m): string => $m->content, $request->messages));
    }

    public function testLongRunIsCompactedAndContinues(): void {
        $llm = new ScriptedLlm([
            self::call('c1', str_repeat('думаю ', 1000)),
            self::call('c2'),
            ScriptedLlm::text('резюме середины'),
            self::answer('готово'),
        ]);

        $observer = new RecordingObserver();
        $final = $this->execute($this->loop($llm), 'исходная задача', $observer);

        self::assertSame(RunStatus::Done, $final->status);
        self::assertSame(\Mercurius\I18n\t('agent.agent_loop.compacting'), $observer->busy, 'the person sees what takes the time');
        $last = self::lastMain($llm);
        self::assertPairsIntact($last);
        $texts = self::text($last);
        self::assertStringContainsString(\Mercurius\I18n\t(CompactionSummary::HEADER), $texts);
        self::assertStringContainsString('резюме середины', $texts);
        self::assertStringContainsString('исходная задача', $texts);
        self::assertStringNotContainsString('думаю думаю', $texts);
        self::assertSame(MessageRole::User, $last->messages[1]->role);
    }

    /** A model whose real window is far over the volume of the conversation. */
    private function wideLoop(ScriptedLlm $llm): AgentLoop {
        $compactor = new ContextCompactor($llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), 4096, 'cheap/model', new NullLogger(), fullWindowOf: static fn(string $model): int => 200_000);
        return new AgentLoop($llm, $this->runs, $this->transcript, $this->conversations, new InMemoryLlmCallRepository(), $this->registry, new ToolExecutor(), 100, null, 40, compactor: $compactor);
    }

    /** spec: brief/agent-loop.md#резюме-поверх-запроса-хода */
    public function testTheSummaryIsAskedOverTheRequestOfTheTurn(): void {
        $llm = new ScriptedLlm([self::call('c1', str_repeat('думаю ', 1000)), self::call('c2'), self::answer('резюме хода'), self::answer('готово')]);

        $final = $this->execute($this->wideLoop($llm), 'исходная задача');

        self::assertSame(RunStatus::Done, $final->status);
        self::assertSame(['test/model'], array_values(array_unique(array_map(static fn(ChatRequest $r): string => $r->model, $llm->requests))), 'the cheap model is not asked');
        $asked = self::summaryRequest($llm);
        $before = $llm->requests[$asked - 1];
        $summary = $llm->requests[$asked];
        self::assertEquals($before->tools, $summary->tools);
        self::assertEquals($before->messages, array_slice($summary->messages, 0, count($before->messages)), 'the request begins with the one before it, nothing cut');
        self::assertStringContainsString('резюме хода', self::text(self::lastMain($llm)));
    }

    /** the place of the request for a summary among all of them */
    private static function summaryRequest(ScriptedLlm $llm): int {
        $words = explode('%d', \Mercurius\I18n\t('context.summary_prompt.instruction'))[0];
        foreach ($llm->requests as $i => $request) {
            $last = array_slice($request->messages, -1);
            if ($last !== [] && str_contains($last[0]->content, $words)) {
                return $i;
            }
        }
        self::fail('no summary was asked over the request of a turn');
    }

    public function testACallInTheSummaryIsNotRunAndTheCheapModelWrites(): void {
        $llm = new ScriptedLlm([self::call('c1', str_repeat('думаю ', 1000)), self::call('c2'), self::call('bad', 'сейчас прочту'), ScriptedLlm::text('резюме дешёвой'), self::answer('готово')]);

        $this->execute($this->wideLoop($llm), 'исходная задача');

        $asked = self::summaryRequest($llm);
        self::assertSame('cheap/model', $llm->requests[$asked + 1]->model);
        self::assertStringContainsString('резюме дешёвой', self::text(self::lastMain($llm)));
        self::assertArrayNotHasKey('bad', $this->transcript->calls[1] ?? []);
    }

    /** @return list<int> places of the message with the request in progress */
    private static function inProgress(ChatRequest $request): array {
        $header = \Mercurius\I18n\t('context.in_progress.header');
        return array_keys(array_filter($request->messages, static fn(Message $m): bool => str_starts_with($m->content, $header)));
    }

    /** spec: brief/agent-loop.md#поручение-в-работе-после-сжатия */
    public function testTwoCompactionsInARunKeepTheRequestAndDoNotStartAnew(): void {
        $llm = new ScriptedLlm([
            self::answer('прежний ответ'),
            self::call('c1', str_repeat('думаю ', 1500)),
            self::call('c2'),
            self::call('c3', str_repeat('снова ', 1500)),
            self::call('c4'),
            self::answer('готово'),
            self::answer('следующий ответ'),
        ]);
        $llm->byModel['cheap/model'] = array_map(static fn(int $i): ChatResponse => ScriptedLlm::text("резюме {$i}"), range(1, 9));
        $loop = $this->loop($llm);
        $this->execute($loop, 'прежний вопрос');
        $final = $this->execute($loop, str_repeat('з', 2500) . ' ГЛАВНОЕ-УСЛОВИЕ');

        self::assertSame(StopReason::Answered, $final->stopReason);
        self::assertNotContains((string) $this->conversations->compaction(1)->summary, ['', 'резюме 1'], 'compacted more than once');
        $seen = 0;
        foreach (self::main($llm) as $request) {
            $places = self::inProgress($request);
            self::assertLessThanOrEqual(1, count($places));
            self::assertPairsIntact($request);
            if ($places !== []) {
                $seen++;
                self::assertStringEndsWith('ГЛАВНОЕ-УСЛОВИЕ', $request->messages[$places[0]]->content);
                self::assertSame(MessageRole::Assistant, $request->messages[$places[0] + 1]->role, 'the messages of the run go after it');
            }
        }
        self::assertGreaterThanOrEqual(2, $seen);

        $this->execute($loop, 'новый вопрос');
        self::assertSame([], self::inProgress(self::lastMain($llm)), 'the next run has no request in progress');
    }

    public function testTheLimitOfTheConversationCompactsBeforeTheWindowOfTheModelFills(): void {
        // spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия — a place may hold less than the model's window
        $script = static fn(): ScriptedLlm => new ScriptedLlm([
            self::call('c1', str_repeat('думаю ', 2500)),
            self::call('c2'),
            ScriptedLlm::text('резюме середины'),
            self::answer('готово'),
        ]);
        $wide = $script();
        $this->execute($this->loop($wide, 1_000_000), 'исходная задача');
        self::assertStringNotContainsString(\Mercurius\I18n\t(CompactionSummary::HEADER), self::text(self::lastMain($wide)), 'a wide window holds it all');

        $this->conversations->openConversation(1, 'test', '1');
        $limited = $script();
        $asked = [];
        $this->execute($this->loop($limited, 1_000_000, static function (int $conversation) use (&$asked): PointInForce {
            $asked[] = $conversation;
            return new PointInForce(null, PointInForce::PROJECT, 4096);
        }), 'исходная задача');
        self::assertStringContainsString(\Mercurius\I18n\t(CompactionSummary::HEADER), self::text(self::lastMain($limited)));
        self::assertNotSame([], $asked);
    }

    /** spec: brief/agent-loop.md#точка-сжатия — the point goes by the real window, LLM_CONTEXT_WINDOW does not hold it */
    public function testAShareGoesByTheRealWindowAndDoesNotCompactInACircle(): void {
        $script = static fn(): ScriptedLlm => new ScriptedLlm([self::call('c1', str_repeat('думаю ', 2500)), self::call('c2'), self::call('c3'), ScriptedLlm::text('резюме'), self::answer('готово'), self::answer('готово')]);
        $of = static fn(string $value): \Closure => static fn(int $c): PointInForce => new PointInForce(CompactionPoint::parse($value), PointInForce::PROJECT);
        $wide = $script();
        $this->execute($this->loop($wide, 4096, $of('40%'), 200_000), 'исходная задача');
        self::assertStringNotContainsString(\Mercurius\I18n\t(CompactionSummary::HEADER), self::text(self::lastMain($wide)), 'far from 80 000');

        $this->conversations->openConversation(1, 'test', '1');
        $tight = $script();
        $tight->byModel['cheap/model'] = array_map(static fn(int $i): ChatResponse => ScriptedLlm::text("резюме {$i}"), range(1, 9));
        $this->execute($this->loop($tight, 4096, $of('10%'), 8192), 'исходная задача');
        $summaries = array_filter($tight->requests, static fn(ChatRequest $r): bool => $r->model === 'cheap/model');
        self::assertLessThanOrEqual(2, count($summaries), 'the lowest point still leaves room after a compaction');
    }

    /** spec: brief/agent-loop.md#точка-сжатия — a conversation of a big window goes on with a model of a small one */
    public function testAFallbackWithASmallerWindowCompactsBeforeItAnswers(): void {
        $stores = new \OpenCCK\Test\Support\InMemoryModelStores();
        $roles = new \OpenCCK\App\Agent\Model\ModelRoles($stores, $stores);
        $roles->seed();
        $small = (string) $roles->model(\OpenCCK\Domain\Agent\ModelRole::MAIN);
        $llm = new ScriptedLlm([self::call('c1', str_repeat('думаю ', 4000)), self::call('c2', str_repeat('снова ', 4000)), self::call('c3'), new LlmException(ErrorKind::Server, 'down')]);
        $llm->byModel['cheap/model'] = array_map(static fn(int $i): ChatResponse => ScriptedLlm::text("резюме {$i}"), range(1, 9));
        $llm->byModel[$small] = [self::answer('ответ запасной')];
        $window = static fn(string $model): int => $model === $small ? 16_384 : 1_000_000;
        $compactor = new ContextCompactor($llm, $this->transcript, $this->conversations, $this->runs, new InMemoryLlmCallRepository(), 131_072, 'cheap/model', new NullLogger(), windowOf: $window, fullWindowOf: $window, pointOf: static fn(int $c): PointInForce => new PointInForce(CompactionPoint::auto(), PointInForce::AGENT));
        $loop = new AgentLoop($llm, $this->runs, $this->transcript, $this->conversations, new InMemoryLlmCallRepository(), $this->registry, new ToolExecutor(), 100, null, 40, compactor: $compactor, fallback: new \OpenCCK\App\Agent\Model\FallbackModels($roles, $stores, $stores, new NullLogger()));
        $loop->useResponseLimits(static fn(string $model): ?int => null, $window);

        $run = $this->execute($loop, 'исходная задача');

        self::assertSame(StopReason::Answered, $run->stopReason);
        $asked = array_values(array_filter($llm->requests, static fn(ChatRequest $r): bool => $r->model === $small));
        self::assertCount(1, $asked);
        self::assertStringContainsString(\Mercurius\I18n\t(CompactionSummary::HEADER), self::text($asked[0]));
        self::assertLessThan(16_384 * 4, mb_strlen(self::text($asked[0])));
    }

    public function testThePercentOfTheConversationSetsTheThreshold(): void {
        // spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия
        self::assertSame(75_000, \OpenCCK\App\Agent\Context\ContextBudget::threshold(100_000));
        self::assertSame(300_000, \OpenCCK\App\Agent\Context\ContextBudget::threshold(600_000));
        self::assertSame(60_000, \OpenCCK\App\Agent\Context\ContextBudget::threshold(100_000, 60));
        self::assertSame(50_000, \OpenCCK\App\Agent\Context\ContextBudget::window(200_000, 50_000));
        self::assertSame(200_000, \OpenCCK\App\Agent\Context\ContextBudget::window(200_000, null));
        self::assertSame(80_000, \OpenCCK\App\Agent\Context\ContextBudget::window(80_000, 100_000), 'never more than the model holds');
    }

    /** spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия */
    public function testTheThresholdStandsOverThePromptAndTheTools(): void {
        $b = \OpenCCK\App\Agent\Context\ContextBudget::class;
        self::assertSame(98_304, $b::compactsAt(131_072, 131_072, null, 0), 'as before where nothing is known');
        self::assertSame(149_304, $b::compactsAt(1_000_000, 131_072, null, 51_000), 'a big model has room for both');
        self::assertSame(51_000 + 60_054, $b::compactsAt(131_072, 131_072, null, 51_000), 'a small one gives the rest of its window');
        self::assertSame(59_000, $b::compactsAt(1_000_000, 16_000, 50, 51_000), 'the volume of a place is the conversation');
        self::assertSame(95_000, $b::compactsAt(100_000, 100_000, null, 90_000), 'never past the window itself');
    }

    public function testTheCallMeasuresThePromptAndTheToolsForTheNextOne(): void {
        $calls = new InMemoryLlmCallRepository();
        $llm = new ScriptedLlm([new ChatResponse('готово', [], FinishReason::Stop, new Usage(3000, 10), 'test/model', 'gen')]);
        $loop = new AgentLoop($llm, $this->runs, $this->transcript, $this->conversations, $calls, $this->registry, new ToolExecutor(), 100, null, 40);

        $this->execute($loop, str_repeat('з', 4000));

        $last = $calls->lastPrompt(1);
        self::assertNotNull($last);
        self::assertNotNull($last['fixed']);
        self::assertGreaterThan(0, $last['fixed']);
        self::assertLessThan(3000, $last['fixed'], 'the message of the person is not in it');
    }

    public function testResumedRunSeesTheSummary(): void {
        $llm = new ScriptedLlm([
            self::call('c1', str_repeat('думаю ', 1000)),
            self::call('c2'),
            ScriptedLlm::text('резюме середины'),
            self::answer('готово'),
            self::answer('второй ответ'),
        ]);
        $loop = $this->loop($llm);
        $this->execute($loop, 'исходная задача');

        $this->execute($loop, 'новый вопрос');

        $request = self::lastMain($llm);
        self::assertStringStartsWith(\Mercurius\I18n\t(CompactionSummary::HEADER), $request->messages[1]->content);
        $messages = $request->messages;
        $lastMessage = end($messages);
        self::assertInstanceOf(Message::class, $lastMessage);
        self::assertSame('новый вопрос', $lastMessage->content);
        self::assertStringNotContainsString('думаю думаю', self::text($request));
    }

    public function testContextLengthErrorCompactsOnceAndRetries(): void {
        $llm = new ScriptedLlm([new LlmException(ErrorKind::ContextLength, 'too long'), self::answer('ок')]);

        $final = $this->execute($this->loop($llm), 'вопрос');

        self::assertSame(RunStatus::Done, $final->status);
        self::assertCount(2, self::main($llm));
    }

    public function testSecondContextLengthErrorFailsTheRun(): void {
        $tooLong = new LlmException(ErrorKind::ContextLength, 'too long');
        $llm = new ScriptedLlm([$tooLong, $tooLong]);

        $final = $this->execute($this->loop($llm), 'вопрос');

        self::assertSame(StopReason::ModelFailed, $final->stopReason);
    }
}
