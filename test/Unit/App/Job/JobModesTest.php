<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Job;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use DateTimeZone;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Tool\Projects\JobManageTool;
use OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Job\JobCheck;
use OpenCCK\App\Job\Scheduler;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Job\JobRun;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryJobRepository;
use OpenCCK\Test\Support\InMemoryJobRunRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/**
 * spec: brief/scheduler.md#задание-без-модели
 * spec: brief/scheduler.md#сторож-изменений
 * spec: brief/scheduler.md#инструменты-задания
 */
final class JobModesTest extends AsyncTestCase {
    private InMemoryJobRepository $jobs;
    private InMemoryJobRunRepository $log;
    private InMemoryProjectRepository $projects;
    private AgentStack $stack;
    private Member $agentOwner;
    private FakeSandbox $sandbox;
    private DateTimeImmutable $now;

    protected function setUp(): void {
        parent::setUp();
        $this->jobs = new InMemoryJobRepository();
        $this->log = new InMemoryJobRunRepository();
        $this->projects = new InMemoryProjectRepository();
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
        $scheduler->useProjects($this->projects);
        $scheduler->useRunLog($this->log, 90);
        return $scheduler;
    }

    /** The next slot of a job every 10 minutes. */
    private function later(int $jobId): void {
        $this->now = $this->now->modify('+11 minutes');
        $this->jobs->setNext($jobId, $this->now->modify('-1 minute'));
    }

    private function output(string $text, int $code = 0): void {
        $this->sandbox->outcome = new CommandOutcome($code, $text, '', false, false, 1);
    }

    /** @return list<string> */
    private function sent(): array {
        return $this->stack->messenger->texts('send');
    }

    /** @return list<string> the tools offered in a request of the model */
    private function offered(int $request): array {
        return array_map(static fn($tool): string => $tool->name, $this->stack->llm->requests[$request]->tools);
    }

    public function testTheOutputOfTheCheckIsTheReportWithoutTheModel(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Диск', '-', 'every:10', $this->now);
        $this->jobs->setRunOptions($job->id, 'df', 0, true);

        $this->output("занято **91%**\n```\nконец");
        $scheduler->tick(true);
        self::assertSame([], $this->stack->llm->requests);
        self::assertCount(1, $this->sent());
        self::assertStringContainsString("```\nзанято **91%**\n", $this->sent()[0]);
        self::assertSame(2, substr_count($this->sent()[0], '```'), 'the output does not close its block');
        self::assertSame([JobRun::DONE, null, 0], [$this->log->runs[0]->outcome, $this->log->runs[0]->runId, $this->log->runs[0]->tokens]);

        $this->later($job->id);
        $this->output("\n");
        $scheduler->tick(true);
        self::assertCount(1, $this->sent(), 'nothing said — nothing sent');
        self::assertSame(JobRun::SKIPPED, $this->log->runs[1]->outcome);
    }

    public function testALongOutputIsCutAtALine(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Список', '-', 'every:10', $this->now);
        $this->jobs->setRunOptions($job->id, 'ls', 0, true);
        $this->output(implode("\n", array_map(static fn(int $n): string => sprintf('строка-%04d', $n), range(1, 500))));

        $scheduler->tick(true);

        self::assertMatchesRegularExpression('~строка-\d{4}\n```\n\(ещё \d+ символов вывода\)~u', $this->sent()[0]);
    }

    public function testTheSameFailureIsToldOnce(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Диск', '-', 'every:10', $this->now);
        $this->jobs->setRunOptions($job->id, 'df', 0, true);
        $this->output('', 2);
        $scheduler->tick(true);
        $this->later($job->id);
        $scheduler->tick(true);
        self::assertCount(1, $this->sent());
        self::assertSame([JobRun::FAILED, JobRun::FAILED], array_map(static fn(JobRun $r): string => $r->outcome, $this->log->runs));

        $this->later($job->id);
        $this->output('ожил');
        $scheduler->tick(true);
        $this->later($job->id);
        $this->output('', 2);
        $scheduler->tick(true);
        self::assertCount(3, $this->sent(), 'a failure after a good run is news again');
    }

    public function testOnlyAChangedOutputStartsTheModel(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('первый'), ScriptedLlm::text('второй'), ScriptedLlm::text('третий')]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Релизы', 'Расскажи', 'every:10', $this->now);
        $this->jobs->setRunOptions($job->id, 'tags', 0, false, true);

        $this->output('v1');
        $scheduler->tick(true);
        self::assertCount(1, $this->stack->llm->requests, 'the first look is a change');
        $this->later($job->id);
        $scheduler->tick(true);
        self::assertCount(1, $this->stack->llm->requests);
        self::assertSame(JobRun::UNCHANGED, $this->log->runs[1]->outcome);

        $this->later($job->id);
        $this->output('', 1);
        $scheduler->tick(true);
        $this->later($job->id);
        $this->output('v1');
        $scheduler->tick(true);
        self::assertCount(1, $this->stack->llm->requests, 'a failure does not move the baseline');

        $this->later($job->id);
        $this->output('v2');
        $scheduler->tick(true);
        self::assertCount(2, $this->stack->llm->requests);

        $manage = new JobManageTool($this->jobs, $scheduler, $this->projects, new \Mercurius\Memory\Domain\ContentScreen());
        $manage->execute(['action' => 'run_now', 'id' => $job->id], new ToolContext(1, 1, $this->agentOwner, new NullCancellation()));
        $this->now = new DateTimeImmutable('+1 second');
        $scheduler->tick(true);
        self::assertCount(3, $this->stack->llm->requests, 'who asked for a run gets it');
    }

    public function testAJobIsOfferedOnlyItsOwnToolsWithinThePolicy(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('а'), ScriptedLlm::text('б'), ScriptedLlm::text('в')]));
        $this->stack->registry->register(new \OpenCCK\Test\Support\FakeTool('read_page', \OpenCCK\Domain\Agent\DangerClass::Read));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Сводка', 'Собери', 'every:10', $this->now);

        $this->jobs->setToolset($job->id, ['read_page', 'gone_tool'], []);
        $scheduler->tick(true);
        self::assertSame(['read_page'], $this->offered(0));

        $this->later($job->id);
        $this->jobs->setToolset($job->id, [], []);
        $scheduler->tick(true);
        self::assertSame([], $this->offered(1), 'an empty list is nothing, not everything');

        $this->later($job->id);
        $this->jobs->setToolset($job->id, null, []);
        $scheduler->tick(true);
        self::assertContains('run_command', $this->offered(2));
    }

    /** @param array<string, mixed> $args */
    private function edit(JobManageTool $manage, ToolContext $context, int $id, array $args): \OpenCCK\App\Agent\Tool\ToolResult {
        $args['action'] = 'edit';
        $args['id'] = $id;
        return $manage->execute($args, $context);
    }

    public function testTheModesAndTheToolsAreCheckedWhenTheJobIsSet(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Сверка', 'Сверь', 'every:10', $this->now);
        $event = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'PR', 'Разбери', \OpenCCK\Domain\Job\Schedule::EVENT, null);
        $manage = new JobManageTool($this->jobs, $scheduler, $this->projects, new \Mercurius\Memory\Domain\ContentScreen());
        $context = new ToolContext(1, 1, $this->agentOwner, new NullCancellation());

        self::assertTrue($this->edit($manage, $context, $job->id, ['no_model' => true])->isError, 'nothing to report without a check');
        $set = $this->edit($manage, $context, $job->id, ['check' => 'df', 'no_model' => true, 'on_change' => true]);
        self::assertFalse($set->isError, $set->content);
        self::assertSame([true, true], [$this->jobs->find($job->id)?->noModel, $this->jobs->find($job->id)?->onChange]);
        self::assertTrue($this->edit($manage, $context, $job->id, ['check' => ''])->isError, 'the check is not taken from under the mode');
        self::assertSame('df', $this->jobs->find($job->id)?->check);
        self::assertTrue($this->edit($manage, $context, $event->id, ['check' => 'df', 'no_model' => true])->isError);

        $unknown = $this->edit($manage, $context, $job->id, ['tools' => ['run_command', 'wipe_all']]);
        self::assertTrue($unknown->isError);
        self::assertStringContainsString('wipe_all', $unknown->content);
        self::assertNull($this->jobs->find($job->id)?->tools, 'the list stays as it was');
        self::assertFalse($this->edit($manage, $context, $job->id, ['tools' => ['run_command']])->isError);
        self::assertSame(['run_command'], $this->jobs->find($job->id)?->tools);
        self::assertFalse($this->edit($manage, $context, $job->id, ['tools' => ['*']])->isError);
        self::assertNull($this->jobs->find($job->id)?->tools);
        self::assertTrue($this->edit($manage, $context, $job->id, ['skills' => ['нет-такого']])->isError);

        $review = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'self-review', '-', 'every:60', $this->now);
        self::assertTrue($this->edit($manage, $context, $review->id, ['tools' => ['run_command']])->isError, 'the tools of a built-in job are not widened');
    }

    public function testTheSkillsOfAJobComeWithItsFirstMessage(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('а')]));
        $limits = new \OpenCCK\Domain\Agent\SandboxLimits(100_000_000, 64, 60, 0, 4);
        $this->sandbox->files[$this->agentOwner->id]['.mercurius/skills/digest/SKILL.md'] = "---\nname: digest\ndescription: Сводка\n---\nПиши три пункта.";
        $scheduler->useSkills(new \OpenCCK\App\Skill\SkillLibrary([], $this->sandbox, static fn(int $id): \OpenCCK\Domain\Agent\SandboxLimits => $limits, static fn(): int => 1));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Сводка', 'Собери', 'every:10', $this->now);
        $this->jobs->setToolset($job->id, null, ['digest', 'gone']);

        $scheduler->tick(true);

        $first = array_slice($this->stack->llm->requests[0]->messages, -1)[0]->content ?? '';
        self::assertStringContainsString('Пиши три пункта.', $first);
        self::assertStringContainsString('скилла «gone» больше нет', $first);
    }

    public function testTheDayOfTheJobsIsInTheList(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $manage = new JobManageTool($this->jobs, $scheduler, $this->projects, new \Mercurius\Memory\Domain\ContentScreen());
        $manage->useRunLog($this->log);
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Отклики', 'Откликнись', 'every:10', $this->now);
        $this->log->add($job->id, 1, null, new DateTimeImmutable('-1 hour'), JobRun::DONE, 1500, 'x', 1, false);
        $this->log->add($job->id, 2, null, new DateTimeImmutable('-1 hour'), JobRun::SKIPPED, 0, '', null, false);
        $this->log->add($job->id, 3, null, new DateTimeImmutable('-3 days'), JobRun::DONE, 9000, 'x', 2, false);
        $this->log->agentTokens = 6000;
        $this->jobs->hold($job->id, 1, 'итог', 'quiet');

        $list = $manage->execute(['action' => 'list'], new ToolContext(1, 1, $this->agentOwner, new NullCancellation()))->content;

        self::assertStringContainsString('за 24 ч: запусков 2, с моделью 1, токенов 1500, 25.0% расхода агента', $list);
        self::assertStringContainsString('итогов ждёт: 1 (тихие часы)', $list);
    }
}
