<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Job;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Mercurius\Llm\ToolCall;
use OpenCCK\App\Agent\Tool\Messaging\AskChoiceTool;
use OpenCCK\App\Agent\Tool\Projects\JobManageTool;
use OpenCCK\App\Agent\Tool\Projects\JobQuestionTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Job\JobQuestions;
use OpenCCK\App\Job\Scheduler;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Job\JobQuestion;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryJobQuestionRepository;
use OpenCCK\Test\Support\InMemoryJobRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/** spec: brief/scheduler.md#вопрос-задания */
final class JobQuestionTest extends AsyncTestCase {
    private InMemoryJobRepository $jobs;
    private InMemoryJobQuestionRepository $store;
    private AgentStack $stack;
    private Member $agentOwner;
    private DateTimeImmutable $now;
    private JobQuestions $questions;

    protected function setUp(): void {
        parent::setUp();
        $this->jobs = new InMemoryJobRepository();
        $this->store = new InMemoryJobQuestionRepository();
        $this->now = new DateTimeImmutable('2026-12-21 18:00 UTC');
    }

    private function scheduler(ScriptedLlm $llm): Scheduler {
        $this->stack = new AgentStack($llm);
        $this->agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $scheduler = new Scheduler(
            $this->jobs,
            $this->stack->loop,
            $this->stack->runs,
            $this->stack->transcript,
            $this->stack->conversations,
            $this->stack->members,
            $this->stack->policies,
            $this->stack->registry,
            $this->stack->messenger,
            'test/model',
            new DateTimeZone('UTC'),
            [22, 8],
            new NullLogger(),
            fn(): DateTimeImmutable => $this->now,
        );
        $this->questions = new JobQuestions($this->store, $this->jobs, $scheduler, $this->stack->messenger, new NullLogger(), null, fn(): DateTimeImmutable => $this->now);
        $scheduler->useQuestions($this->questions);
        $this->stack->registry->register(new JobQuestionTool($this->questions, $this->jobs, $this->stack->conversations));
        return $scheduler;
    }

    private function topic(Member $member): ToolContext {
        return new ToolContext(1, $this->stack->conversations->openConversation($member->id, 'telegram', '-100', '7'), $member, new NullCancellation());
    }

    public function testARunAsksAndGoesOnTheQuestionReachesThePlaceAtNight(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'job_question', '{"action":"ask","text":"Капча на hh.ru: что на картинке?","then":"введи ответ во вкладке hh и отправь отклик","minutes":0}')),
            ScriptedLlm::text('Упёрся в капчу, спросил. Откликов: 0.'),
        ]));
        $this->now = new DateTimeImmutable('2026-12-21 23:30 UTC');
        $this->jobs->create($this->agentOwner->id, 'telegram', '-100', 'Отклики', 'Откликнись на вакансии', 'every:30', $this->now, null, '7');

        $scheduler->tick(true);

        $sent = $this->stack->messenger->texts('send');
        $asked = array_values(array_filter($sent, static fn(string $t): bool => str_contains($t, 'Капча на hh.ru')));
        self::assertCount(1, $asked, 'the question goes at once, quiet hours or not');
        self::assertStringContainsString('без срока', $asked[0]);
        $question = $this->store->openFor(1);
        self::assertNotNull($question);
        self::assertSame(['-100', '7'], [$question->chatId, $question->threadId]);
        self::assertCount(2, $this->stack->llm->requests, 'the run did not wait for the answer');

        $this->now = $this->now->modify('+31 minutes');
        $scheduler->tick(true);
        self::assertCount(2, $this->stack->llm->requests, 'while the question is open the job does not run');
    }

    public function testTheConversationOfThePlaceSeesAndClosesTheQuestion(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '-100', 'Отклики', 'Откликнись', 'every:30', $this->now->modify('+30 minutes'), null, '7');
        $question = $this->questions->ask($job, 3, 'Что на картинке?', 'введи ответ во вкладке', 30, true);
        self::assertInstanceOf(JobQuestion::class, $question);

        $block = $this->questions->block($this->agentOwner, '-100', '7');
        self::assertStringContainsString('Что на картинке?', $block);
        self::assertStringContainsString('введи ответ во вкладке', $block);
        self::assertStringContainsString('<untrusted', $block, 'the text of a run of a job is data');
        self::assertSame('', $this->questions->block($this->agentOwner, '-100', '8'), 'another topic does not see it');

        $visitor = new Member(77, MemberType::Human, Role::user(), 'Гость');
        $this->stack->members->put($visitor, 'telegram', '77');
        self::assertSame('', $this->questions->block($visitor, '-100', '7'), 'one who may not answer does not see it');
        $refused = (new JobQuestionTool($this->questions, $this->jobs, $this->stack->conversations))->execute(['action' => 'answered', 'id' => $question->id], $this->topic($visitor));
        self::assertStringContainsString('владелец агента', $refused->content);
        self::assertTrue($this->store->openFor($job->id) !== null, 'and does not close it');

        $closed = (new JobQuestionTool($this->questions, $this->jobs, $this->stack->conversations))->execute(['action' => 'answered', 'id' => $question->id, 'answer' => 'ответ 4821'], $this->topic($this->agentOwner));
        self::assertStringContainsString('запустится', $closed->content, 'run_after runs the job now');
        self::assertNull($this->store->openFor($job->id));
        self::assertLessThanOrEqual(new DateTimeImmutable(), $this->jobs->find($job->id)?->nextRunAt);
        self::assertStringContainsString('Ответ получен', implode("\n", $this->stack->messenger->texts('edit')));
    }

    public function testTheRunOfThePlaceGetsTheOpenQuestionWithTheMessage(): void {
        $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Ввёл код.')]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Вход', 'Войди', 'every:60', $this->now->modify('+60 minutes'));
        $this->questions->ask($job, 1, 'Код из SMS для входа?', 'введи код во вкладке входа', 30, false);
        $this->stack->scheduler->useJobQuestions(fn(Member $m, string $chat, string $thread): string => $this->questions->block($m, $chat, $thread));

        $this->stack->say('4821');
        \Amp\delay(0.1);

        $asked = array_slice($this->stack->llm->requests[0]->messages ?? [], -1)[0]->content ?? '';
        self::assertStringContainsString('4821', $asked);
        self::assertStringContainsString('Код из SMS для входа?', $asked);
        self::assertStringContainsString('job_question action=answered', $asked);
    }

    /** spec: brief/internet.md#вкладки-браузера — a question hands the tabs of its job to the place and takes them back */
    public function testTheTabsOfAQuestionGoToThePlaceAndBack(): void {
        $this->scheduler(new ScriptedLlm([]));
        $released = [];
        $this->questions->useRelease(static function (string $profile, string $holder, array $tabs) use (&$released): void {
            $released[] = [$profile, $holder, $tabs];
        });
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '-100', 'Отклики', 'Откликнись', 'every:30', $this->now->modify('+30 minutes'), null, '7');
        // spec: brief/internet.md#ссылка-на-вкладку — the question carries the way to the tab
        $this->questions->useTabLinks(static fn(string $chat, ?int $project, string $tab): string => 'https://a.example/?tab=' . $tab . '&chat=' . $chat);
        $question = $this->questions->ask($job, 1, 'Капча?', 'введи во вкладке hh', 30, false, null, ['profile' => 'p1/projects/3/main', 'tabs' => ['hh'], 'ids' => ['a1b2c3']]);
        self::assertInstanceOf(JobQuestion::class, $question);
        self::assertStringContainsString('https://a.example/?tab=a1b2c3&chat=-100', implode("\n", $this->stack->messenger->texts('send')));

        self::assertSame(['job:' . $job->id], $this->questions->handed($this->agentOwner, '-100', '7'));
        $visitor = new Member(77, MemberType::Human, Role::user(), 'Гость');
        self::assertSame([], $this->questions->handed($visitor, '-100', '7'), 'one who may not answer gets no tabs');
        self::assertStringContainsString('hh (профиль main)', $this->questions->block($this->agentOwner, '-100', '7'));

        $this->questions->answered($this->agentOwner, $question->id, '-100', '7', 'ввёл', false);
        self::assertSame([['p1/projects/3/main', 'job:' . $job->id, ['hh']]], $released, 'the mark goes when the question closes');
        self::assertSame(['job:' . $job->id], $this->questions->handed($this->agentOwner, '-100', '7'), 'the one who answered acts in the tabs a while after closing');
        self::assertSame([], $this->questions->handed($visitor, '-100', '7'));
        $this->now = $this->now->modify('+16 minutes');
        self::assertSame([], $this->questions->handed($this->agentOwner, '-100', '7'));
    }

    public function testAQuestionPastItsTimeClosesAndTheJobGoesOn(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Готово.')]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '-100', 'Отклики', 'Откликнись', 'every:30', $this->now->modify('+40 minutes'), null, '7');
        $this->questions->ask($job, 1, 'Код из SMS?', '', 30, false);

        $this->now = $this->now->modify('+41 minutes');
        $scheduler->tick(true);

        self::assertSame(JobQuestion::EXPIRED, $this->store->find(1)?->status);
        self::assertStringContainsString('Не дождался', implode("\n", $this->stack->messenger->texts('edit')));
        self::assertCount(1, $this->stack->llm->requests, 'the job ran by its schedule');
    }

    public function testJobManageShowsAndWithdrawsTheQuestion(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '-100', 'Отклики', 'Откликнись', 'every:30', $this->now->modify('+30 minutes'), null, '7');
        $this->questions->ask($job, 1, 'Код из SMS?', '', 0, false);
        $manage = new JobManageTool($this->jobs, $scheduler);
        $manage->useQuestions($this->questions);
        $context = $this->topic($this->agentOwner);

        self::assertStringContainsString('ждёт ответа на вопрос #1', $manage->execute(['action' => 'list'], $context)->content);
        self::assertFalse($manage->execute(['action' => 'unask', 'id' => $job->id], $context)->isError);
        self::assertSame(JobQuestion::WITHDRAWN, $this->store->find(1)?->status);

        $this->questions->ask($job, 2, 'Ещё вопрос', '', 0, false);
        $manage->execute(['action' => 'pause', 'id' => $job->id], $context);
        self::assertNull($this->store->openFor($job->id), 'a pause withdraws the question');
        self::assertSame(Job::PAUSED, $this->jobs->find($job->id)?->status);
    }

    public function testAskOnlyInAJobRunAndAskChoiceSendsThereToo(): void {
        $this->scheduler(new ScriptedLlm([]));
        $tool = new JobQuestionTool($this->questions, $this->jobs, $this->stack->conversations);
        self::assertTrue($tool->execute(['action' => 'ask', 'text' => 'Что?'], $this->topic($this->agentOwner))->isError);

        $run = new ToolContext(1, $this->stack->conversations->openConversation($this->agentOwner->id, Scheduler::MESSENGER, 'job-1-1'), $this->agentOwner, new NullCancellation());
        $choice = new AskChoiceTool(new \OpenCCK\App\Agent\ChoiceQuestions($this->stack->messenger, $this->stack->members), $this->stack->conversations, ['telegram']);
        self::assertStringContainsString('job_question', $choice->execute(['question' => 'Что?', 'options' => ['да', 'нет']], $run)->content);
    }
}
