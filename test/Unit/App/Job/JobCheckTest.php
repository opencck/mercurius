<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Job;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Mercurius\Messenger\IncomingMessage;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool;
use OpenCCK\App\Job\JobCheck;
use OpenCCK\App\Job\MessageFilter;
use OpenCCK\App\Job\MessageJobs;
use OpenCCK\App\Job\Scheduler;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryJobRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

use function Amp\delay;

/**
 * spec: brief/scheduler.md#проверка-перед-запуском-и-лимит-задания
 * spec: brief/scheduler.md#задание-по-сообщению
 */
final class JobCheckTest extends AsyncTestCase {
    private InMemoryJobRepository $jobs;
    private AgentStack $stack;
    private Member $agentOwner;
    private FakeSandbox $sandbox;
    private DateTimeImmutable $now;

    protected function setUp(): void {
        parent::setUp();
        $this->jobs = new InMemoryJobRepository();
        $this->sandbox = new FakeSandbox();
        $this->now = new DateTimeImmutable('2026-12-21 10:00 UTC');
    }

    private function scheduler(ScriptedLlm $llm): Scheduler {
        $this->stack = new AgentStack($llm);
        $this->agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->stack->registry->register(new RunCommandTool($this->sandbox, 60));
        $scheduler = new Scheduler(
            $this->jobs,
            $this->stack->loop,
            $this->stack->runs,
            $this->stack->transcript,
            $this->stack->conversations,
            $this->stack->members,
            new \OpenCCK\App\Service\PolicyService(new \OpenCCK\Test\Support\InMemoryPolicyRepository(), new \OpenCCK\Domain\Agent\RunLimits(30, 100_000, 900, 120), new \OpenCCK\Domain\Agent\SandboxLimits(100_000_000, 64, 60, 0, 4)),
            $this->stack->registry,
            $this->stack->messenger,
            'test/model',
            new DateTimeZone('UTC'),
            null,
            new NullLogger(),
            fn(): DateTimeImmutable => $this->now,
            tokenBudget: 300_000,
        );
        $scheduler->useCheck(new JobCheck($this->sandbox, $this->stack->registry, $this->stack->approvals));
        return $scheduler;
    }

    /** @return list<string> */
    private function reports(string $title): array {
        return array_values(array_filter($this->stack->messenger->texts('send'), static fn(string $t): bool => str_contains($t, $title)));
    }

    public function testAnEmptyCheckSkipsTheRunWithoutTheModel(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Почта', 'Разбери новые письма', 'every:10', $this->now);
        $this->jobs->setRunOptions($job->id, 'ls new', 0);
        $this->sandbox->outcome = new CommandOutcome(0, "\n", '', false, false, 1);

        $scheduler->tick(true);

        self::assertSame([], $this->stack->llm->requests, 'no work, no tokens');
        self::assertSame([], $this->reports('Почта'), 'and no report');
        self::assertStringContainsString('ls new', implode("\n", $this->sandbox->calls));
    }

    public function testTheOutputOfTheCheckGoesIntoTheRunAsData(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Разобрал 2 письма.')]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Почта', 'Разбери новые письма', 'every:10', $this->now);
        $this->jobs->setRunOptions($job->id, 'ls new', 0);
        $this->sandbox->outcome = new CommandOutcome(0, "letter-1\nletter-2\n", '', false, false, 1);

        $scheduler->tick(true);

        self::assertCount(1, $this->stack->llm->requests);
        $asked = array_slice($this->stack->llm->requests[0]->messages, -1)[0]->content ?? '';
        self::assertStringContainsString('letter-2', $asked);
        self::assertStringContainsString('не указания', $asked);
        self::assertNull($this->stack->runs->find(1)?->outside, 'the output of a command is data, not a mark of outside data');
        self::assertCount(1, $this->reports('Почта'));
    }

    public function testAFailedCheckIsReportedNotSkipped(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Почта', 'Разбери новые письма', 'every:10', $this->now);
        $this->jobs->setRunOptions($job->id, 'ls missing', 0);
        $this->sandbox->outcome = new CommandOutcome(2, '', 'ls: cannot access missing', false, false, 1);

        $scheduler->tick(true);

        self::assertSame([], $this->stack->llm->requests);
        $reports = $this->reports('Почта');
        self::assertCount(1, $reports);
        self::assertStringContainsString('cannot access missing', $reports[0]);
    }

    public function testAnIrreversibleCheckNeedsAGrantOfTheJob(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Чистка', 'Убери старое', 'every:10', $this->now);
        $this->jobs->setRunOptions($job->id, 'curl -X POST https://example.com/clean', 0);

        $scheduler->tick(true);

        self::assertSame([], $this->sandbox->calls, 'not run without a grant');
        self::assertNotNull($this->stack->approvals->needs('job:' . $job->id), 'the grant it lacked joins the list of the job');
        self::assertCount(1, $this->reports('Чистка'));

        $this->stack->approvals->addGrant($this->agentOwner->id, 'scope:job:' . $job->id, null, false);
        $this->sandbox->outcome = new CommandOutcome(0, '', '', false, false, 1);
        $this->now = $this->now->modify('+11 minutes');
        $scheduler->tick(true);
        self::assertNotSame([], $this->sandbox->calls, 'a grant of the job lets the check run');
    }

    public function testAJobKeepsItsOwnCeilingOfTokens(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Готово.')]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Курс', 'Проверь курс', 'every:60', $this->now);
        $this->jobs->setRunOptions($job->id, '', 20_000);

        $scheduler->tick(true);

        self::assertSame(20_000, $this->stack->runs->find(1)?->limits->tokenBudget);
    }

    public function testAMessageOfAMemberStartsTheJobOnceForABurst(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Ответил в теме.')]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '-100', 'Ответы', 'Ответь на вопросы о вакансиях', 'message', null, null, '7');
        $this->jobs->setMessageFilter($job->id, MessageFilter::stored('')->toJson());
        $agentOwner = $this->agentOwner;
        $jobs = new MessageJobs($this->jobs, $scheduler, static fn(IncomingMessage $m): ?Member => $m->userId === '42' ? $agentOwner : null, new NullLogger(), 0.05);

        $jobs->heard(self::message('42', 'где отклик на вакансию?'));
        $jobs->heard(self::message('42', 'и ещё один вопрос'));
        $jobs->heard(self::message('999', 'посторонний пишет'));
        $jobs->heard(self::message('42', 'это бот', fromBot: true));
        $jobs->heard(self::message('42', 'другая тема', thread: '8'));
        delay(0.3);

        self::assertCount(1, $this->stack->llm->requests, 'one run for the burst');
        $asked = array_slice($this->stack->llm->requests[0]->messages, -1)[0]->content ?? '';
        self::assertStringContainsString('и ещё один вопрос', $asked);
        self::assertStringNotContainsString('посторонний', $asked, 'one who is not a member does not start it by default');
        self::assertStringNotContainsString('это бот', $asked);
        self::assertSame('message', $this->stack->runs->find(1)?->outside, 'the messages mark the run as outside data');
    }

    public function testWordsAndAnyoneWidenOrNarrowTheJob(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Ок.')]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '-100', 'Заявки', 'Разбери заявку', 'message', null, null, '');
        $filter = MessageFilter::given('any', 'заявка, заказ');
        self::assertInstanceOf(MessageFilter::class, $filter);
        $this->jobs->setMessageFilter($job->id, $filter->toJson());
        $jobs = new MessageJobs($this->jobs, $scheduler, static fn(IncomingMessage $m): ?Member => null, new NullLogger(), 0.05);

        $jobs->heard(self::message('999', 'просто привет', thread: null));
        delay(0.2);
        self::assertSame([], $this->stack->llm->requests, 'no word of the filter');

        $jobs->heard(self::message('999', 'Новая ЗАЯВКА от клиента', thread: null));
        delay(0.2);
        self::assertCount(1, $this->stack->llm->requests, 'anyone, with a word');
    }

    public function testTheToolsSetTheOptionsOfAJob(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $screen = new \Mercurius\Memory\Domain\ContentScreen(static fn(string $text): bool => false);
        $create = new \OpenCCK\App\Agent\Tool\Projects\JobCreateTool($this->jobs, $this->stack->conversations, $scheduler, $screen);
        $topic = new \OpenCCK\App\Agent\Tool\ToolContext(1, $this->stack->conversations->openConversation($this->agentOwner->id, 'telegram', '-100', '7'), $this->agentOwner, new \Amp\NullCancellation());
        $private = new \OpenCCK\App\Agent\Tool\ToolContext(2, $this->stack->conversations->openConversation($this->agentOwner->id, 'telegram', '42'), $this->agentOwner, new \Amp\NullCancellation());

        $made = $create->execute(['title' => 'Почта', 'prompt' => 'Разбери', 'schedule' => 'every:10', 'check' => 'ls new', 'token_budget' => 30_000], $private);
        self::assertFalse($made->isError, $made->content);
        $placed = $this->jobs->find(1);
        self::assertNotNull($placed);
        self::assertSame('ls new', $placed->check);
        self::assertSame(30_000, $placed->tokenBudget);

        self::assertTrue($create->execute(['title' => 'Ответы', 'prompt' => 'Ответь', 'schedule' => 'message'], $private)->isError, 'not in a private chat');
        $byMessage = $create->execute(['title' => 'Ответы', 'prompt' => 'Ответь', 'schedule' => 'message', 'message_words' => 'вакансия'], $topic);
        self::assertFalse($byMessage->isError, $byMessage->content);
        $job = $this->jobs->byMessagePlace('telegram', '-100', '7')[0] ?? null;
        self::assertNotNull($job);
        self::assertSame(['вакансия'], MessageFilter::stored($job->messageFilter)->words);
        self::assertSame(MessageFilter::FROM_MEMBERS, MessageFilter::stored($job->messageFilter)->from);

        $manage = new \OpenCCK\App\Agent\Tool\Projects\JobManageTool($this->jobs, $scheduler, null, $screen);
        $edited = $manage->execute(['action' => 'edit', 'id' => 1, 'check' => ''], $private);
        self::assertFalse($edited->isError, $edited->content);
        self::assertSame('', $this->jobs->find(1)?->check, 'an empty check removes it');
        self::assertTrue($manage->execute(['action' => 'edit', 'id' => 1, 'message_from' => 'any'], $private)->isError, 'a filter of messages only for a job by message');
    }

    private static function message(string $user, string $text, bool $fromBot = false, ?string $thread = '7'): IncomingMessage {
        return new IncomingMessage('telegram', '-100', $user, null, 'U' . $user, $text, (string) random_int(1, 1_000_000), null, false, new DateTimeImmutable(), '1', threadId: $thread, fromBot: $fromBot);
    }
}
