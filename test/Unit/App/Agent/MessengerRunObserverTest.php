<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\SendErrorKind;
use Mercurius\Messenger\SendResult;
use OpenCCK\App\Agent\MessengerRunObserver;
use OpenCCK\App\Agent\Step\StepKey;
use OpenCCK\Domain\Agent\AnswerDelivery;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryAnswerDeliveryRepository;
use OpenCCK\Test\Support\RecordingLogger;

/**
 * The final answer reaches the chat whatever happens to the streamed preview.
 */
final class MessengerRunObserverTest extends AsyncTestCase {
    private float $now = 1000.0;

    private function observer(FakeMessenger $messenger): MessengerRunObserver {
        return new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now);
    }

    private static function finishedRun(): Run {
        return new Run(1, 1, 1, null, 'm', RunStatus::Done, StopReason::Answered, new RunLimits(30, 1000, 900, 120));
    }

    public function testAnAnswerOfMoreThanEightPartsGoesAsAFile(): void {
        // spec: brief/channels.md#мессенджер-необязательные-возможности-и-разрезанные-тексты — a long answer is a file, not a flood
        $messenger = new FakeMessenger(maxLength: 100);
        $observer = $this->observer($messenger);
        $observer->start();
        $answer = str_repeat('Строка ответа номер такая-то. ', 40);

        $observer->finished(self::finishedRun(), $answer, StopReason::Answered);

        self::assertSame([['42', 'answer-1.md', $answer]], $messenger->files);
        $texts = array_merge($messenger->texts('send'), $messenger->texts('edit'));
        self::assertLessThanOrEqual(2, count(array_filter($texts, static fn(string $t): bool => str_contains($t, 'Строка ответа'))), 'only the beginning in the chat');
        self::assertStringContainsString(\Mercurius\I18n\t('agent.channel_run_observer.answer_in_file'), implode("\n", $texts));
    }

    public function testAChannelWithoutEditsGetsOnlyWhatIsFinal(): void {
        // spec: brief/agent-loop.md#сообщения-в-мессенджере — the core reads what a channel can do: no edits, no status message
        $messenger = new FakeMessenger(canEdit: false);
        $observer = $this->observer($messenger);
        $observer->start();

        $observer->textDelta(self::finishedRun(), 'Сейчас посмотрю.');
        $observer->commentary(self::finishedRun(), 'Сейчас посмотрю.');
        $observer->toolStarted(self::finishedRun(), 'spending', '{}');
        $observer->finished(self::finishedRun(), 'Токены: 9012.', StopReason::Answered);

        self::assertSame([['send', '42', 'Сейчас посмотрю.'], ['send', '42', 'Токены: 9012.']], array_values(array_filter($messenger->log, static fn(array $e): bool => $e[0] === 'send')));
        self::assertSame([], array_values(array_filter($messenger->log, static fn(array $e): bool => $e[0] === 'edit')));
    }

    public function testTheAnswerCarriesTheMarkOfTheContext(): void {
        // spec: brief/members.md#контекст-беседы-в-личном-чате — outside one's own context each answer is marked
        $messenger = new FakeMessenger(canEdit: false);
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, mark: '📁 Shop');
        $observer->start();

        $observer->finished(self::finishedRun(), 'Готово.', StopReason::Answered);

        self::assertSame([['send', '42', "📁 Shop\n\nГотово."]], array_values(array_filter($messenger->log, static fn(array $e): bool => $e[0] === 'send')));
    }

    public function testCommentaryStaysAsItsOwnMessageAndTheRunGoesOnBelow(): void {
        $messenger = new FakeMessenger();
        $observer = $this->observer($messenger);
        $observer->start();

        $observer->textDelta(self::finishedRun(), 'Вы отвечаете на #288.');
        $observer->commentary(self::finishedRun(), 'Вы отвечаете на #288.');
        $observer->toolStarted(self::finishedRun(), 'spending', '{}');
        $observer->commentary(self::finishedRun(), '  ');
        $observer->commentary(self::finishedRun(), '[SILENT]');
        $observer->finished(self::finishedRun(), 'Токены: 9012.', StopReason::Answered);

        self::assertSame([['send', '42', MessengerRunObserver::PLACEHOLDER], ['send', '42', MessengerRunObserver::PLACEHOLDER]], array_values(array_filter($messenger->log, static fn(array $e): bool => $e[0] === 'send')));
        $edits = array_values(array_filter($messenger->log, static fn(array $e): bool => $e[0] === 'edit'));
        self::assertContains(['edit', '100', 'Вы отвечаете на #288.'], $edits, 'the first message keeps the commentary');
        self::assertSame(['edit', '101', 'Токены: 9012.'], end($edits), 'the answer replaces the new status message below');
        self::assertNotContains(['edit', '100', 'Токены: 9012.'], $edits);
    }

    public function testFinalEditWaitsOutAShortFlood(): void {
        $messenger = new FakeMessenger();
        $messenger->editResults = [SendResult::failed(SendErrorKind::RateLimited, 'flood', 0)];
        $observer = $this->observer($messenger);
        $observer->start();

        $observer->finished(self::finishedRun(), 'Итог', StopReason::Answered);

        self::assertSame(['Итог'], $messenger->texts('edit'));
    }

    public function testTheStatusIsNotAskedForAgainWhileTheFloodLasts(): void {
        $messenger = new FakeMessenger();
        $messenger->editResults = [SendResult::failed(SendErrorKind::RateLimited, 'flood', 20)];
        $observer = $this->observer($messenger);
        $observer->start();
        $tries = static fn(): int => count(array_filter($messenger->log, static fn(array $e): bool => $e[0] === 'edit'));

        $observer->busy(self::finishedRun(), 'первый');
        $after = $tries();
        $observer->busy(self::finishedRun(), 'второй');
        self::assertSame($after, $tries(), 'the messenger said when');

        $this->now += 21.0;
        $observer->busy(self::finishedRun(), 'третий');
        self::assertContains('третий', $messenger->texts('edit'));
    }

    public function testFailedFinalEditBecomesANewMessage(): void {
        $messenger = new FakeMessenger();
        $messenger->editResults = [SendResult::failed(SendErrorKind::Transient, 'down'), SendResult::failed(SendErrorKind::Transient, 'down')];
        $observer = $this->observer($messenger);
        $observer->start();

        $observer->finished(self::finishedRun(), 'Итог', StopReason::Answered);

        self::assertContains('Итог', $messenger->texts('send'), 'the answer is not lost');
    }

    public function testLostAnswerIsLogged(): void {
        $messenger = new FakeMessenger(sendFails: true);
        $logger = new RecordingLogger();
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, logger: $logger);
        $observer->start();

        $observer->finished(self::finishedRun(), 'Итог', StopReason::Answered);

        self::assertContains('Run answer was not delivered', array_column($logger->records, 'message'));
    }

    public function testLongFloodIsSatOutInTheBackground(): void {
        $messenger = new FakeMessenger();
        // The flood is longer than the observer waits in line: the answer goes once it is over.
        $messenger->editResults = [SendResult::failed(SendErrorKind::RateLimited, 'flood', 1)];
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, maxFloodWait: 0.5);
        $observer->start();

        $observer->finished(self::finishedRun(), 'Итог', StopReason::Answered);
        self::assertNotContains('Итог', $messenger->texts('edit'), 'not yet');
        \Amp\delay(2.2);

        self::assertContains('Итог', $messenger->texts('edit'));
    }

    public function testAnAnswerWaitingOutAFloodIsDeliveredOnlyOnceItIsSent(): void {
        $messenger = new FakeMessenger(maxLength: 20);
        $messenger->editResults = [SendResult::failed(SendErrorKind::RateLimited, 'flood', 1)];
        $deliveries = new InMemoryAnswerDeliveryRepository();
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, maxFloodWait: 0.5, deliveries: $deliveries);
        $observer->start();

        $observer->finished(self::finishedRun(), str_repeat('а', 15) . "

" . str_repeat('б', 15), StopReason::Answered);

        self::assertSame(AnswerDelivery::ATTEMPTING, $deliveries->all()[0]->status, 'nothing has reached the chat yet');
        self::assertNotContains(str_repeat('б', 15), $messenger->texts('send'), 'the rest waits for the first part');
        \Amp\delay(2.2);

        self::assertSame(AnswerDelivery::DELIVERED, $deliveries->all()[0]->status);
        self::assertSame(2, $deliveries->all()[0]->sent);
        self::assertContains(str_repeat('б', 15), $messenger->texts('send'), 'the rest follows the first part');
    }

    public function testSilenceIsShownWhereAnAnswerIsExpected(): void {
        $messenger = new FakeMessenger();
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now);
        $observer->start();

        $observer->finished(self::finishedRun(), '[SILENT]', StopReason::Answered);

        self::assertSame([], $messenger->deleted, 'someone asked: the status is not removed');
        self::assertNotContains('[SILENT]', $messenger->texts('edit'));
        self::assertNotSame([], $messenger->texts('edit'));

        $quiet = new FakeMessenger();
        $free = new MessengerRunObserver($quiet, '-100', null, 0.0, fn(): float => $this->now, silenceAllowed: true);
        $free->start();
        $free->finished(self::finishedRun(), '[SILENT]', StopReason::Answered);
        self::assertSame([['-100', '100']], $quiet->deleted, 'nobody asked: the agent may keep quiet');
    }

    public function testAGroupSeesTheToolButNotItsArguments(): void {
        $messenger = new FakeMessenger();
        $group = new MessengerRunObserver($messenger, '-100500', null, 0.0, fn(): float => $this->now);
        $group->start();
        $group->toolStarted(self::finishedRun(), 'read_file', '{"path":"/srv/secret/plan.md"}');

        self::assertStringNotContainsString('plan.md', implode("\n", $messenger->texts('edit')));
        self::assertStringContainsString('read_file', implode("\n", $messenger->texts('edit')));

        $private = new FakeMessenger();
        $own = new MessengerRunObserver($private, '42', null, 0.0, fn(): float => $this->now);
        $own->start();
        $own->toolStarted(self::finishedRun(), 'read_file', '{"path":"/srv/plan.md"}');
        self::assertStringContainsString('plan.md', implode("\n", $private->texts('edit')), 'the owner\'s chat keeps the details');
    }

    public function testAThreadOfAStreamingChannelShowsTheStepsAndTheAnswerInTheStream(): void {
        // spec: brief/channels.md#slack-ответ-статус-и-стрим — status, steps and the answer of a run in the stream of Slack
        $messenger = new FakeMessenger();
        $messenger->streaming = true;
        $deliveries = new InMemoryAnswerDeliveryRepository();
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, threadId: '4.0', deliveries: $deliveries, feedback: 'fb');

        $observer->start();
        $observer->toolStarted(self::finishedRun(), 'read_file', '{"path":"a.md"}');
        $observer->textDelta(self::finishedRun(), 'черновик');
        $observer->toolStarted(self::finishedRun(), 'web_search', '{"q":"x"}');
        $observer->finished(self::finishedRun(), 'Ответ', StopReason::Answered);

        self::assertSame([], $messenger->texts('send'), 'no status message: the stream shows the run');
        self::assertSame([
            ['status', 'working'],
            ['start', '42', '4.0', ''],
            ['step', 'c1', sprintf(\Mercurius\I18n\t('agent.channel_run_observer.vypolnyayu'), 'read_file', '{"path":"a.md"}'), 'running'],
            ['step', 'c1', sprintf(\Mercurius\I18n\t('agent.channel_run_observer.vypolnyayu'), 'read_file', '{"path":"a.md"}'), 'done'],
            ['step', 'c2', sprintf(\Mercurius\I18n\t('agent.channel_run_observer.vypolnyayu'), 'web_search', '{"q":"x"}'), 'running'],
            ['step', 'c2', sprintf(\Mercurius\I18n\t('agent.channel_run_observer.vypolnyayu'), 'web_search', '{"q":"x"}'), 'done'],
            ['stop', 'Ответ', 'fb:1'],
            ['status', 'idle'],
        ], $messenger->stream);
        self::assertSame([], $deliveries->undelivered(), 'the answer in the stream is delivered');
    }

    /**
     * spec: brief/agent-loop.md#приостановленный-вызов-и-исход — a run paused on a card goes on with another observer
     * and its own stream: the stream of the pause ends when the decision comes, else the chat shows work forever
     */
    public function testTheStreamOfAPausedRunEndsWhenTheDecisionComes(): void {
        $messenger = new FakeMessenger();
        $messenger->streaming = true;
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, threadId: '4.0', feedback: 'fb');

        $observer->start();
        $observer->waiting(self::finishedRun(), 'Жду решения');
        $observer->settled('Решение получено');

        self::assertSame([['stop', null, null], ['status', 'idle']], array_slice($messenger->stream, -2), 'the stream of the pause ends');
    }

    /** spec: brief/agent-loop.md#сжатие-контекста — a summary of the context may take minutes */
    public function testWhatKeepsTheRunBusyIsAStepThatEndsWithTheAnswer(): void {
        $messenger = new FakeMessenger();
        $messenger->streaming = true;
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, threadId: '4.0', feedback: 'fb');

        $observer->start();
        $observer->busy(self::finishedRun(), 'Сжимаю');
        self::assertStringContainsString('Сжимаю', (string) json_encode(array_slice($messenger->stream, -1), JSON_UNESCAPED_UNICODE));
        self::assertStringContainsString('running', (string) json_encode(array_slice($messenger->stream, -1)));

        $observer->textDelta(self::finishedRun(), 'Ответ');
        $steps = array_values(array_filter($messenger->stream, static fn(array $e): bool => $e[0] === 'step'));
        self::assertCount(2, $steps);
        self::assertStringNotContainsString('running', (string) json_encode($steps[1]));
    }

    public function testAnAnswerTheStreamCannotTakeGoesAsMessages(): void {
        $messenger = new FakeMessenger();
        $messenger->streaming = true;
        $messenger->streamFits = false;
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, threadId: '4.0', feedback: 'fb');

        $observer->start();
        $observer->finished(self::finishedRun(), 'Длинный ответ', StopReason::Answered);

        self::assertSame(['Длинный ответ'], $messenger->texts('send'));
        self::assertSame(['status', 'idle'], end($messenger->stream));
    }

    public function testWithoutAThreadTheRunIsShownAsBefore(): void {
        $messenger = new FakeMessenger();
        $messenger->streaming = true;
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, feedback: 'fb');

        $observer->start();
        $observer->finished(self::finishedRun(), 'Ответ', StopReason::Answered);

        self::assertSame([], $messenger->stream);
        self::assertSame(['Ответ'], $messenger->texts('edit'), 'the status message becomes the answer');
    }

    public function testASilentRunClosesItsStreamWithoutAWord(): void {
        $messenger = new FakeMessenger();
        $messenger->streaming = true;
        $observer = new MessengerRunObserver($messenger, '-100500', null, 0.0, fn(): float => $this->now, threadId: '4.0', silenceAllowed: true, feedback: 'fb');

        $observer->start();
        $observer->finished(self::finishedRun(), '[SILENT]', StopReason::Answered);

        self::assertSame([], $messenger->texts('send'));
        self::assertNotContains(['status', 'working'], $messenger->stream, 'a message the agent may let pass shows no work');
        self::assertNotContains(['status', 'idle'], $messenger->stream);
    }

    public function testAFreeRunShowsItsWorkFromItsFirstStep(): void {
        // spec: brief/channels.md#slack-ответ-статус-и-стрим — in a free group the status comes with the first step or text:
        //      a message the agent stays silent on leaves no «working» behind
        $messenger = new FakeMessenger();
        $messenger->streaming = true;
        $observer = new MessengerRunObserver($messenger, '-100500', null, 0.0, fn(): float => $this->now, threadId: '4.0', silenceAllowed: true, feedback: 'fb');

        $observer->start();
        $observer->toolStarted(self::finishedRun(), 'web_search', '{}');
        $observer->finished(self::finishedRun(), 'Ответ', StopReason::Answered);

        self::assertContains(['status', 'working'], $messenger->stream);
        self::assertSame(['status', 'idle'], end($messenger->stream));
    }

    public function testEveryDeliveredMessageRemembersItsRun(): void {
        $messenger = new FakeMessenger(maxLength: 20);
        $messages = new \OpenCCK\Test\Support\InMemoryRunMessageRepository();
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, messages: $messages);
        $observer->start();

        $observer->commentary(self::finishedRun(), 'Сначала проверю.');
        $observer->finished(self::finishedRun(), str_repeat('итог ', 6), StopReason::Answered);

        self::assertSame(['telegram:42:100' => 1, 'telegram:42:101' => 1, 'telegram:42:102' => 1], $messages->runs, 'the commentary, the answer and its continuation');
    }

    public function testAnswerOfALongRunComesAsANewMessage(): void {
        $messenger = new FakeMessenger();
        $observer = $this->observer($messenger);
        $observer->start();
        // Telegram does not notify on edits: the owner of a long run must hear that it ended.
        $this->now += 120.0;

        $observer->finished(self::finishedRun(), 'Итог', StopReason::Answered);

        self::assertContains('Итог', $messenger->texts('send'));
        self::assertSame([\Mercurius\I18n\t(MessengerRunObserver::ANSWER_BELOW)], $messenger->texts('edit'));
    }

    public function testQuickAnswerReplacesThePreview(): void {
        $messenger = new FakeMessenger();
        $observer = $this->observer($messenger);
        $observer->start();
        $this->now += 5.0;

        $observer->finished(self::finishedRun(), 'Итог', StopReason::Answered);

        self::assertSame(['Итог'], $messenger->texts('edit'));
        self::assertNotContains('Итог', $messenger->texts('send'));
    }

    /**
     * A chat of the WebSocket API and the client app's routing to it.
     *
     * @return array{\Mercurius\Messenger\RoutingMessenger, object{frames: list<array<array-key, mixed>>}}
     */
    private static function websocket(): array {
        $ws = new \Mercurius\Messenger\Websocket\WebsocketMessenger();
        $client = new class implements \Mercurius\Messenger\Websocket\Connection {
            /** @var list<array<array-key, mixed>> */
            public array $frames = [];
            public function send(string $frame): bool {
                /** @var mixed $decoded */
                $decoded = json_decode($frame, true);
                $this->frames[] = is_array($decoded) ? $decoded : [];
                return true;
            }
        };
        $ws->attach('ws:p1', $client);
        return [new \Mercurius\Messenger\RoutingMessenger(new FakeMessenger(), ['ws:' => $ws]), $client];
    }

    /**
     * spec: brief/client-app.md#устройство-протокола — a chat of the messenger ws has no threads: the run is
     *       its own stream of steps and the answer, not a status message edited again and again
     */
    public function testAWebsocketChatStreamsTheStepsAndTheAnswerWithoutAThread(): void {
        [$routing, $client] = self::websocket();
        $observer = new MessengerRunObserver($routing, 'ws:p1', null, 0.0, fn(): float => $this->now);

        $observer->start();
        $observer->toolStarted(self::finishedRun(), 'web_search', 'погода');
        $observer->finished(self::finishedRun(), 'Ответ', StopReason::Answered);

        $types = array_map(static fn(array $f): mixed => $f['type'] ?? null, $client->frames);
        self::assertSame(['typing', 'status', 'stream.start', 'stream.step', 'stream.step', 'stream.stop', 'status'], $types);
        self::assertSame('Ответ', $client->frames[5]['text'] ?? null);
        self::assertNotContains('message', $types, 'no status message');
    }

    /** spec: brief/client-app.md#подробности-шага — a step ends with the outcome of its own call, two at once too */
    public function testAStepEndsWithItsCallAndIsKept(): void {
        [$routing, $client] = self::websocket();
        $kept = new \OpenCCK\Test\Support\InMemoryRunStepRepository();
        $observer = new MessengerRunObserver($routing, 'ws:p1', null, 0.0, fn(): float => $this->now, kept: $kept);
        $call = static fn(string $id): \OpenCCK\App\Agent\Tool\ValidatedCall => new \OpenCCK\App\Agent\Tool\ValidatedCall(
            new \Mercurius\Llm\ToolCall($id, 'write_file', '{}'), null, ['path' => $id], null, \OpenCCK\Domain\Agent\DangerClass::Write,
        );
        $detail = \OpenCCK\App\Agent\Step\StepDetail::files('member:1', \OpenCCK\App\Agent\Step\FileChange::of('a', null, "secret words\n"));

        $observer->start();
        foreach (['x', 'y', 'z'] as $id) {
            $observer->toolStarted(self::finishedRun(), 'write_file', '{}', $id, \OpenCCK\App\Agent\Step\StepOutcome::begun($call($id)));
        }
        $observer->toolFinished(self::finishedRun(), 'y', \OpenCCK\App\Agent\Step\StepOutcome::of($call('y'), new \OpenCCK\App\Agent\Tool\ToolResult('No room', true), false));
        $observer->toolFinished(self::finishedRun(), 'x', \OpenCCK\App\Agent\Step\StepOutcome::of($call('x'), \OpenCCK\App\Agent\Tool\ToolResult::ok('ok', $detail), true));
        $observer->finished(self::finishedRun(), 'Ответ', StopReason::Answered);

        $steps = array_values(array_filter($client->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'stream.step'));
        self::assertSame(
            [[$x = StepKey::of(1, 'x'), 'running'], [$y = StepKey::of(1, 'y'), 'running'], [$z = StepKey::of(1, 'z'), 'running'], [$y, 'failed'], [$x, 'done'], [$z, 'failed']],
            array_map(static fn(array $f): array => [$f['step'] ?? null, $f['state'] ?? null], $steps),
            'the one the run left without an end is not shown as running for ever',
        );
        self::assertSame(['No room', null, '+1 −0', 2, true], [$steps[3]['reason'] ?? null, $steps[3]['detail'] ?? null, $steps[4]['note'] ?? null, $steps[4]['detail'] ?? null, $steps[4]['approved'] ?? null]);
        self::assertStringNotContainsString('secret words', (string) json_encode($client->frames), 'the content is asked for, never sent with the event');
        self::assertSame('member:1', $kept->find('ws:p1', 2)?->scope);
    }

    /** The text of the message `$back` from the end of what the chat got. */
    private static function lastText(FakeMessenger $messenger, int $back = 1): string {
        return array_slice($messenger->log, -$back)[0][2] ?? '';
    }

    /** A run of one written file and `$reads` reads in a chat, told with a summary. */
    private function worked(FakeMessenger $messenger, string $chat, string $summary = 'auto', string $answer = 'Готово.', bool $link = true, bool $write = true, int $reads = 1, StopReason $reason = StopReason::Answered): void {
        $observer = new MessengerRunObserver($messenger, $chat, null, 0.0, fn(): float => $this->now, kept: new \OpenCCK\Test\Support\InMemoryRunStepRepository(), summary: $summary,
            link: $link ? static fn(int $run, ?int $step): string => 'https://t.me/bot?startapp=run_' . $run . ($step === null ? '' : '_' . $step) : null);
        $observer->start();
        $call = static fn(string $id, string $tool): \OpenCCK\App\Agent\Tool\ValidatedCall => new \OpenCCK\App\Agent\Tool\ValidatedCall(new \Mercurius\Llm\ToolCall($id, $tool, '{}'), null, ['path' => 'src/plan.md'], null, \OpenCCK\Domain\Agent\DangerClass::Write);
        for ($i = 0; $i < $reads; $i++) {
            $observer->toolStarted(self::finishedRun(), 'read_file', '{}', 'r' . $i, \OpenCCK\App\Agent\Step\StepOutcome::begun($call('r' . $i, 'read_file')));
            $observer->toolFinished(self::finishedRun(), 'r' . $i, \OpenCCK\App\Agent\Step\StepOutcome::of($call('r' . $i, 'read_file'), \OpenCCK\App\Agent\Tool\ToolResult::ok('x'), false));
        }
        if ($write) {
            $observer->toolStarted(self::finishedRun(), 'write_file', '{}', 'w', \OpenCCK\App\Agent\Step\StepOutcome::begun($call('w', 'write_file')));
            $observer->toolFinished(self::finishedRun(), 'w', \OpenCCK\App\Agent\Step\StepOutcome::of($call('w', 'write_file'),
                \OpenCCK\App\Agent\Tool\ToolResult::ok('ok', \OpenCCK\App\Agent\Step\StepDetail::files('member:1', \OpenCCK\App\Agent\Step\FileChange::of('src/plan.md', 'a', "b\nc"))), false));
        }
        $observer->finished(self::finishedRun(), $answer, $reason);
    }

    /** spec: brief/channels.md#сводка-хода */
    public function testTheAnswerEndsWithWhatTheRunDid(): void {
        $private = new FakeMessenger();
        $this->worked($private, '42');
        $last = self::lastText($private);
        self::assertStringStartsWith("Готово.\n\n[", $last);
        self::assertStringContainsString('(https://t.me/bot?startapp=run_1)', $last);
        self::assertStringContainsString('[plan.md](https://t.me/bot?startapp=run_1_2) +2 −1', $last);
        self::assertStringContainsString("\n[" . \Mercurius\I18n\t('run.digest.step', ['count' => 2]) . '](', implode('|', $private->texts('edit')), 'the status tells how far the run is');

        $group = new FakeMessenger();
        $this->worked($group, '-100500');
        $all = implode('|', [...$group->texts('edit'), ...$group->texts('send')]);
        self::assertStringNotContainsString('plan.md', $all, 'others read the chat');
        self::assertStringContainsString('[' . \Mercurius\I18n\t('run.digest.details') . '](https://t.me/bot?startapp=run_1)', $all);
    }

    public function testASummaryIsToldOnlyWhenThereIsSomethingToTell(): void {
        foreach ([['auto', false, 2, false], ['always', false, 2, true], ['auto', false, 5, true], ['off', true, 1, false]] as [$mode, $write, $reads, $told]) {
            $messenger = new FakeMessenger();
            $this->worked($messenger, '42', $mode, write: $write, reads: $reads);
            self::assertSame($told, self::lastText($messenger) !== 'Готово.', $mode . ' ' . $reads);
        }
    }

    public function testALongAnswerIsNotCutForTheSummary(): void {
        $messenger = new FakeMessenger(maxLength: 200);
        $answer = rtrim(str_repeat('слово ', 33));
        $this->worked($messenger, '42', answer: $answer);
        self::assertSame($answer, self::lastText($messenger, 2));
        self::assertStringContainsString('plan.md', self::lastText($messenger), 'a message of its own');

        $noEdits = new FakeMessenger(canEdit: false);
        $this->worked($noEdits, '42', link: false);
        self::assertStringEndsWith('`plan.md` +2 −1', self::lastText($noEdits), 'no address — the line without links');
    }

    public function testAStoppedRunTellsWhatItManagedWithoutMarkup(): void {
        $messenger = new FakeMessenger();
        $this->worked($messenger, '42', answer: 'Остановлено.', reason: StopReason::Stopped);
        self::assertStringEndsWith('plan.md +2 −1', self::lastText($messenger));
    }

    /** the line under the console counts as the status line does, after a restart or a card too */
    public function testTheStepsOfARunThatGoesOnAreCountedFromItsBeginning(): void {
        $before = new \OpenCCK\App\Agent\Step\RunDigest();
        $call = new \OpenCCK\App\Agent\Tool\ValidatedCall(new \Mercurius\Llm\ToolCall('x', 'run_command', '{}'), null, [], null, \OpenCCK\Domain\Agent\DangerClass::Read);
        for ($i = 0; $i < 27; $i++) {
            $before->add(false, \OpenCCK\App\Agent\Step\StepOutcome::begun($call), null, null);
        }
        $running = new \OpenCCK\App\Agent\Step\RunningSteps();
        $observer = new MessengerRunObserver(new FakeMessenger(), '42', null, 0.0, fn(): float => $this->now, digest: $before, running: $running);
        $observer->start();
        $observer->toolStarted(self::finishedRun(), 'run_command', 'ls', 'x', \OpenCCK\App\Agent\Step\StepOutcome::begun($call));
        self::assertSame(28, $running->count(1));
        $observer->toolFinished(self::finishedRun(), 'x', \OpenCCK\App\Agent\Step\StepOutcome::of($call, \OpenCCK\App\Agent\Tool\ToolResult::ok('ok'), false));
        $observer->toolStarted(self::finishedRun(), 'run_command', 'ls', 'y', \OpenCCK\App\Agent\Step\StepOutcome::begun($call));
        self::assertSame(29, $running->count(1));
    }

    /**
     * The status line of a run that goes on leads to its steps; what the model wrote stays text there.
     *
     * spec: brief/channels.md#сводка-хода
     */
    public function testTheStatusLineOfARunThatGoesOnLeadsToItsSteps(): void {
        $messenger = new FakeMessenger();
        $running = new \OpenCCK\App\Agent\Step\RunningSteps();
        $link = static fn(int $run, ?int $step): string => 'https://t.me/bot?startapp=run_' . $run . ($step === null ? '' : '_' . $step);
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, link: $link, running: $running);
        $call = new \OpenCCK\App\Agent\Tool\ValidatedCall(new \Mercurius\Llm\ToolCall('x', 'run_command', '{}'), null, [], null, \OpenCCK\Domain\Agent\DangerClass::Read);
        $observer->start();
        $observer->toolStarted(self::finishedRun(), 'run_command', "[x](http://evil.example)\n`*a*`", 'x', \OpenCCK\App\Agent\Step\StepOutcome::begun($call));
        [, $text, $mode] = array_slice($messenger->modes, -1)[0] ?? ['', '', null];
        self::assertSame(\Mercurius\Messenger\ParseMode::Markdown, $mode);
        [$what, $progress] = explode("\n", $text);
        self::assertStringContainsString("`run_command`: `[x](http://evil.example) '*a*'`", $what);
        self::assertStringContainsString('](https://t.me/bot?startapp=run_1)', $progress, 'from the first step on');
        self::assertSame(1, substr_count(\Mercurius\Messenger\Telegram\MarkdownToTelegramHtml::convert($text), '<a '), 'the only link is ours');
        self::assertSame('telegram:42', $running->of(1)[0]['chat'] ?? null);

        $observer->toolFinished(self::finishedRun(), 'x', \OpenCCK\App\Agent\Step\StepOutcome::of($call, \OpenCCK\App\Agent\Tool\ToolResult::ok('ok'), false));
        self::assertSame([], $running->of(1));
        $observer->toolStarted(self::finishedRun(), 'run_command', '', 'y', \OpenCCK\App\Agent\Step\StepOutcome::begun($call));
        self::assertStringNotContainsString('``', self::lastText($messenger), 'nothing to show of the arguments');
        $observer->finished(self::finishedRun(), 'Готово.', StopReason::Answered);
        self::assertSame([], $running->of(1), 'a call the run left without an end');
    }

    public function testALongPreviewDoesNotCutTheLinkOfTheStatusLine(): void {
        $messenger = new FakeMessenger(maxLength: 200);
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, link: static fn(int $run, ?int $step): string => 'https://t.me/bot?startapp=run_' . $run);
        $observer->start();
        $observer->toolStarted(self::finishedRun(), 'run_command', str_repeat('щ', 200), 'x');
        self::assertStringEndsWith('](https://t.me/bot?startapp=run_1)', self::lastText($messenger));
        self::assertLessThanOrEqual(200, mb_strlen(self::lastText($messenger)));
    }

    /** spec: brief/client-app.md#подробности-шага — the steps of a run are kept in any chat, under the address the app knows */
    public function testTheStepsOfARunInAnotherMessengerAreKeptToo(): void {
        $kept = new \OpenCCK\Test\Support\InMemoryRunStepRepository();
        $call = new \OpenCCK\App\Agent\Tool\ValidatedCall(new \Mercurius\Llm\ToolCall('x', 'write_file', '{}'), null, ['path' => 'a'], null, \OpenCCK\Domain\Agent\DangerClass::Write);
        $detail = \OpenCCK\App\Agent\Step\StepDetail::files('member:1', \OpenCCK\App\Agent\Step\FileChange::of('a', null, "x\n"));
        foreach ([['42', null, 'telegram:42'], ['-100500', '7', 'telegram:-100500#7']] as [$chat, $thread, $address]) {
            $observer = new MessengerRunObserver(new FakeMessenger(), $chat, null, 0.0, fn(): float => $this->now, threadId: $thread, kept: $kept);
            $observer->start();
            $observer->toolStarted(self::finishedRun(), 'write_file', '{}', 'x', \OpenCCK\App\Agent\Step\StepOutcome::begun($call));
            $observer->toolFinished(self::finishedRun(), 'x', \OpenCCK\App\Agent\Step\StepOutcome::of($call, \OpenCCK\App\Agent\Tool\ToolResult::ok('ok', $detail), false));
            self::assertSame([$address], array_values(array_unique(array_map(static fn(\OpenCCK\Domain\Agent\RunStep $s): string => $s->chatId, array_filter($kept->ofRun(1), static fn(\OpenCCK\Domain\Agent\RunStep $s): bool => $s->chatId === $address)))));
        }
        self::assertCount(2, $kept->ofRun(1));
        self::assertSame(['steps' => 1, 'failed' => 0, 'changed' => 1], $observer->digest()->counts());
    }

    /** spec: brief/client-app.md#рендер-ответа-и-быстродействие — the console shows the answer while it is written */
    public function testAWebsocketChatStreamsTheAnswerWhileItIsWritten(): void {
        [$routing, $client] = self::websocket();
        $observer = new MessengerRunObserver($routing, 'ws:p1', null, 0.0, fn(): float => $this->now);

        $observer->start();
        $observer->textDelta(self::finishedRun(), 'Сначала ');
        $observer->textDelta(self::finishedRun(), 'посмотрю.');
        $this->now += 1.0;
        $observer->toolStarted(self::finishedRun(), 'web_search', 'погода');
        $observer->textDelta(self::finishedRun(), 'Отв');
        $this->now += 1.0;
        $observer->textDelta(self::finishedRun(), 'ет');
        $observer->finished(self::finishedRun(), 'Ответ', StopReason::Answered);

        $deltas = array_values(array_map(static fn(array $f): mixed => $f['text'] ?? null,
            array_filter($client->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'stream.delta')));
        // pieces closer than the gap wait for the next one; a thought ends with a break before the tool runs
        self::assertSame(['Сначала ', "посмотрю.\n\n", 'Ответ'], $deltas);
        $stop = array_values(array_filter($client->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'stream.stop'));
        self::assertSame('Ответ', $stop[0]['text'] ?? null, 'the final text replaces the draft');
    }

    /** spec: brief/agent-loop.md#обрыв-ответа-по-пределу — the model is asked again: its old words do not stand before the new */
    public function testARetractedDraftDoesNotKeepTheOldWords(): void {
        [$routing, $client] = self::websocket();
        $observer = new MessengerRunObserver($routing, 'ws:p1', null, 0.0, fn(): float => $this->now);

        $observer->start();
        $observer->textDelta(self::finishedRun(), 'Сейчас запишу.');
        $observer->retracted(self::finishedRun());
        $this->now += 1.0;
        $observer->textDelta(self::finishedRun(), 'Готово');
        $observer->finished(self::finishedRun(), 'Готово', StopReason::Answered);

        $deltas = array_values(array_map(static fn(array $f): mixed => $f['text'] ?? null,
            array_filter($client->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'stream.delta')));
        self::assertSame(['Сейчас запишу.', "\n\n", 'Готово'], $deltas);
        $stop = array_values(array_filter($client->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'stream.stop'));
        self::assertSame('Готово', $stop[0]['text'] ?? null);
    }

    /**
     * spec: brief/client-app.md#мысли-агента — the loop names a thought whole once the model ended it: it becomes a step in
     *       its place, and what the chat already shows of it is not written again
     */
    public function testAThoughtBecomesAStepInItsPlace(): void {
        [$routing, $client] = self::websocket();
        $kept = new \OpenCCK\Test\Support\InMemoryRunStepRepository();
        $observer = new MessengerRunObserver($routing, 'ws:p1', null, 0.0, fn(): float => $this->now, kept: $kept);
        $call = new \OpenCCK\App\Agent\Tool\ValidatedCall(new \Mercurius\Llm\ToolCall('x', 'read_file', '{}'), null, [], null, \OpenCCK\Domain\Agent\DangerClass::Read);

        $observer->start();
        $observer->textDelta(self::finishedRun(), 'Нач');
        $observer->textDelta(self::finishedRun(), 'инаю с роадмапа.');
        $observer->commentary(self::finishedRun(), "Начинаю с роадмапа.\n");
        $observer->toolStarted(self::finishedRun(), 'read_file', 'ROADMAP.md', 'x', \OpenCCK\App\Agent\Step\StepOutcome::begun($call));
        $observer->toolFinished(self::finishedRun(), 'x', \OpenCCK\App\Agent\Step\StepOutcome::of($call, \OpenCCK\App\Agent\Tool\ToolResult::ok('ok'), false));
        // a thought the stream has not shown at all; one that names a secret; a silent one
        $observer->commentary(self::finishedRun(), 'Ключ sk-ant-api03-' . str_repeat('b', 90));
        $observer->commentary(self::finishedRun(), '[SILENT]');

        $told = array_values(array_filter($client->frames, static fn(array $f): bool => in_array($f['type'] ?? null, ['stream.delta', 'stream.step'], true)));
        self::assertSame(
            [['Нач', null, null, null], ['Начинаю с роадмапа.', 'thought', 'done', 1], [null, 'other', 'running', 1], [null, 'other', 'done', 1]],
            array_map(static fn(array $f): array => [$f['text'] ?? null, $f['kind'] ?? null, $f['state'] ?? null, $f['run'] ?? null], array_slice($told, 0, 4)),
        );
        self::assertCount(5, $told);
        self::assertStringNotContainsString('bbbb', (string) json_encode($told[4]));
        self::assertSame(['Начинаю с роадмапа.', null], array_map(static fn(\OpenCCK\Domain\Agent\RunStep $s): mixed => $s->info['text'] ?? null, array_slice($kept->ofRun(1), 0, 2)));
        self::assertSame(StepKey::of(1, $kept->ofRun(1)[0]->callId), $told[1]['step'] ?? null, 'the event and the history name it alike');
        self::assertSame(1, $observer->digest()->steps(), 'a thought is not an action');
        self::assertSame(1, \OpenCCK\App\Agent\Step\RunDigest::recalled($kept, 1)->steps());

        // the run waited for a card: the stream ends without a final text, and the thoughts do not become a message
        $observer->settled('');
        self::assertSame('', array_values(array_filter($client->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'stream.stop'))[0]['text'] ?? null);
    }

    public function testAThoughtOfAnotherMessengerIsNotKept(): void {
        $kept = new \OpenCCK\Test\Support\InMemoryRunStepRepository();
        $messenger = new FakeMessenger();
        $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, kept: $kept);
        $observer->start();
        $observer->commentary(self::finishedRun(), 'Посмотрю.');
        self::assertSame([], $kept->ofRun(1));
        self::assertContains('Посмотрю.', $messenger->texts('edit'));
    }

    public function testAWebsocketChatDoesNotStreamASilentAnswer(): void {
        [$routing, $client] = self::websocket();
        $observer = new MessengerRunObserver($routing, 'ws:p1', null, 0.0, fn(): float => $this->now);

        $observer->start();
        $observer->textDelta(self::finishedRun(), '[SIL');
        $observer->textDelta(self::finishedRun(), 'ENT]');

        $types = array_map(static fn(array $f): mixed => $f['type'] ?? null, $client->frames);
        self::assertNotContains('stream.delta', $types);
    }

    public function testAWebsocketChatStreamsWhatWaitedOnceTheSilenceIsRuledOut(): void {
        [$routing, $client] = self::websocket();
        $observer = new MessengerRunObserver($routing, 'ws:p1', null, 0.0, fn(): float => $this->now);

        $observer->start();
        $observer->textDelta(self::finishedRun(), '[S');
        $this->now += 1.0;
        $observer->textDelta(self::finishedRun(), 'ee]');

        $deltas = array_values(array_map(static fn(array $f): mixed => $f['text'] ?? null,
            array_filter($client->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'stream.delta')));
        self::assertSame(['[See]'], $deltas);
    }

    /** spec: brief/channels.md#возможности-мессенджера — an answer longer than one message of the chat goes as messages */
    public function testAWebsocketAnswerLongerThanAMessageGoesAsMessages(): void {
        [$routing, $client] = self::websocket();
        $observer = new MessengerRunObserver($routing, 'ws:p1', null, 0.0, fn(): float => $this->now);
        $observer->start();

        $observer->finished(self::finishedRun(), str_repeat('word ', 14000), StopReason::Answered);

        $messages = array_values(array_filter($client->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'message'));
        self::assertCount(2, $messages, '70 000 characters in two messages of 65 536 at most');
        $stop = array_values(array_filter($client->frames, static fn(array $f): bool => ($f['type'] ?? null) === 'stream.stop'));
        self::assertCount(1, $stop);
        self::assertArrayHasKey('message', $stop[0]);
        self::assertNull($stop[0]['message'], 'the stream ends without becoming a message');
    }

    public function testAThreadlessChatOfAnotherStreamingChannelIsShownAsBefore(): void {
        $messenger = new FakeMessenger();
        $messenger->streaming = true;
        $observer = new MessengerRunObserver($messenger, 'slack:D1', null, 0.0, fn(): float => $this->now);

        $observer->start();
        $observer->finished(self::finishedRun(), 'Ответ', StopReason::Answered);

        self::assertSame([], $messenger->stream);
        self::assertSame(['Ответ'], $messenger->texts('edit'));
    }

    /** spec: brief/agent-loop.md#пульс-и-долг-статуса */
    public function testALongCallMovesTheStatus(): void {
        $messenger = new FakeMessenger();
        $zone = new \DateTimeZone('Europe/Moscow');
        $observer = new MessengerRunObserver($messenger, '42', null, 1.5, fn(): float => $this->now, turn: new \OpenCCK\App\Agent\Step\TurnClock($zone, $this->now));
        $observer->start();
        $this->now += 2.0;
        $since = (new \DateTimeImmutable('@' . (int) $this->now))->setTimezone($zone)->format('H:i');
        $observer->toolStarted(self::finishedRun(), 'run_command', '{"command":"render"}', 'c1');
        $edits = [];
        for ($i = 0; $i < 95; $i++) {
            $this->now += 1.0;
            $before = count($messenger->texts('edit'));
            $observer->tick();
            if (count($messenger->texts('edit')) > $before) {
                $edits[] = $i + 1;
            }
        }
        self::assertSame([30, 90], $edits);
        $texts = $messenger->texts('edit');
        self::assertStringContainsString('run_command', (string) end($texts));
        self::assertStringEndsWith(' · с ' . $since . ' · 1 мин', explode("\n", (string) end($texts))[0]);
        self::assertStringEndsWith(' · с ' . $since, explode("\n", (string) prev($texts))[0], 'no seconds: they stand still between the edits');

        $observer->waiting(self::finishedRun(), 'Жду подтверждения.');
        $count = count($messenger->texts('edit'));
        $this->now += 300.0;
        $observer->tick();
        self::assertCount($count, $messenger->texts('edit'), 'a run that waits has no pulse');
    }

    /** spec: brief/channels.md#сводка-хода */
    public function testALongTurnSaysHowLongItWentWhenItEndedAndWhatGoesOn(): void {
        $zone = new \DateTimeZone('Asia/Tokyo');
        $command = static fn(int $id): \OpenCCK\Domain\Agent\BackgroundCommand => new \OpenCCK\Domain\Agent\BackgroundCommand($id, 'member:1', 1, 1, 1, 1, 'c', 'k', 'h', true, 0, 'running', '', null, 60, new \DateTimeImmutable('2027-01-02T09:43:00Z'), null, null, false);
        $last = function (float $went, int $commands) use ($zone, $command): string {
            $messenger = new FakeMessenger();
            $observer = new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, summary: 'always', turn: new \OpenCCK\App\Agent\Step\TurnClock($zone, $this->now - $went), pending: static fn(int $run): array => array_map($command, $commands === 0 ? [] : range(1, $commands)));
            $observer->start();
            $observer->toolStarted(self::finishedRun(), 'run_command', '{}', 'c1');
            $call = new \OpenCCK\App\Agent\Tool\ValidatedCall(new \Mercurius\Llm\ToolCall('c1', 'run_command', '{}'), null, [], null, \OpenCCK\Domain\Agent\DangerClass::Write);
            $observer->toolFinished(self::finishedRun(), 'c1', \OpenCCK\App\Agent\Step\StepOutcome::of($call, \OpenCCK\App\Agent\Tool\ToolResult::ok('ok'), false));
            $observer->finished(self::finishedRun(), 'Готово.', StopReason::Answered);
            $texts = $messenger->texts('edit');
            return (string) end($texts);
        };
        $now = (new \DateTimeImmutable('@' . (int) $this->now))->setTimezone($zone)->format('H:i');
        self::assertStringContainsString(' · 52 мин · до ' . $now, $last(3130.0, 0));
        self::assertStringContainsString(' · 1 ч 2 мин · до ' . $now, $last(3725.0, 0));
        self::assertStringNotContainsString(' · до ', $last(59.0, 0), 'less than a minute is not said');
        self::assertStringEndsWith("\nв фоне: команда №1, с 18:43 — отвечу, когда кончится", $last(5.0, 1));
        self::assertStringEndsWith("\nещё 2", $last(5.0, 5));
    }

    /** spec: brief/agent-loop.md#пульс-и-долг-статуса */
    public function testARefusedStatusIsShownOnceTheFloodWindowEnds(): void {
        $messenger = new FakeMessenger();
        $observer = new MessengerRunObserver($messenger, '42', null, 1.5, fn(): float => $this->now);
        $observer->start();
        $this->now += 2.0;
        $messenger->editResults[] = SendResult::failed(SendErrorKind::RateLimited, 'flood', 12);
        $observer->toolStarted(self::finishedRun(), 'first', '{}', 'c1');
        $this->now += 3.0;
        $observer->toolStarted(self::finishedRun(), 'second', '{}', 'c2');
        $observer->tick();
        self::assertSame([], $messenger->texts('edit'), 'nothing while the messenger takes no edits');

        $this->now += 10.0;
        $observer->tick();
        self::assertCount(1, $messenger->texts('edit'), 'the last one only');
        self::assertStringContainsString('second', implode('|', $messenger->texts('edit')));

        $this->now += 5.0;
        $observer->textDelta(self::finishedRun(), 'Почти');
        self::assertCount(1, $messenger->texts('edit'), 'after a flood the interval is longer');
        $observer->finished(self::finishedRun(), 'Готово.', StopReason::Answered);
        $count = count($messenger->log);
        $this->now += 60.0;
        $observer->tick();
        self::assertCount($count, $messenger->log, 'the debt ends with the run');
    }

    /** spec: brief/agent-loop.md#пульс-и-долг-статуса */
    public function testAStatusThatCameTooSoonInASharedChatIsShownLater(): void {
        $messenger = new FakeMessenger();
        $observer = new MessengerRunObserver($messenger, '-100500', null, 1.5, fn(): float => $this->now);
        $observer->start();
        $this->now += 5.0;
        $observer->toolStarted(self::finishedRun(), 'first', '{}', 'c1');
        $this->now += 1.0;
        $observer->toolStarted(self::finishedRun(), 'second', '{}', 'c2');
        self::assertCount(1, $messenger->texts('edit'));
        $this->now += 3.0;
        $observer->tick();
        self::assertCount(2, $messenger->texts('edit'));
        self::assertStringContainsString('second', $messenger->texts('edit')[1]);
    }
}
