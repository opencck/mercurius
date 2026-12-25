<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Job;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use DateTimeZone;
use OpenCCK\App\Agent\ConversationAudience;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Tool\Projects\JobCreateTool;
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
 * spec: brief/scheduler.md#журнал-запусков-заданий
 */
final class JobRunLogTest extends AsyncTestCase {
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

    public function testEachRunIsKeptWithItsOutcomeAndTokens(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Откликнулся на 2 вакансии.'), ScriptedLlm::text('[SILENT]')]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Отклики', 'Откликнись', 'every:10', $this->now);
        $this->jobs->setRunOptions($job->id, 'ls new', 0);
        /** @var \ArrayObject<int, int> $ended */
        $ended = new \ArrayObject();
        $scheduler->onEnded(static function (\OpenCCK\Domain\Job\Job $j) use ($ended): void {
            $ended->append($j->id);
        });

        $this->sandbox->outcome = new CommandOutcome(0, '', '', false, false, 1);
        $scheduler->tick(true);
        self::assertSame([], $ended->getArrayCopy(), 'a skipped run has nothing to look at');
        $this->later($job->id);
        $this->sandbox->outcome = new CommandOutcome(0, "vacancy-1\n", '', false, false, 1);
        $scheduler->tick(true);
        $this->later($job->id);
        $scheduler->tick(true);

        self::assertSame([JobRun::SKIPPED, JobRun::DONE, JobRun::SILENT], array_map(static fn(JobRun $r): string => $r->outcome, $this->log->runs));
        self::assertSame(0, $this->log->runs[0]->tokens, 'a run skipped by its check spends nothing');
        self::assertNotNull($this->log->runs[1]->runId);
        self::assertSame($this->stack->runs->find($this->log->runs[1]->runId ?? 0)?->tokensUsed, $this->log->runs[1]->tokens);
        self::assertSame('Откликнулся на 2 вакансии.', $this->log->runs[1]->result);
        self::assertSame([$job->id], $ended->getArrayCopy(), 'only the run with a result is told: not the skipped, not the silent');
        self::assertSame($this->log->runs[2], $this->log->latest($job->id), 'the last that said something');
    }

    public function testTheRunsAreCountedByCodeAndTheirResultsShownOnlyWhenAsked(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $manage = new JobManageTool($this->jobs, $scheduler, $this->projects);
        $manage->useRunLog($this->log);
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Отклики', 'Откликнись', 'every:10', $this->now);
        $today = new DateTimeImmutable('today 09:00');
        $this->log->add($job->id, 1, null, $today, JobRun::DONE, 1200, 'Откликнулся на 2.', 1, true);
        $this->log->add($job->id, 2, null, $today->modify('+10 minutes'), JobRun::SKIPPED, 0, '', null, false);
        $this->log->add($job->id, 3, null, $today->modify('+20 minutes'), JobRun::FAILED, 300, 'Сбой.', 2, false);
        $this->log->add($job->id, 4, null, $today->modify('-2 days'), JobRun::DONE, 900, 'Давно.', 3, false);
        $context = new ToolContext(1, 1, $this->agentOwner, new NullCancellation());

        $counts = $manage->execute(['action' => 'runs'], $context);
        self::assertFalse($counts->isError, $counts->content);
        self::assertStringContainsString('всего 3; с моделью 2 (итог 1, молча 0, ждут решения 0, сбой 1); без модели 1; токенов 1500', $counts->content);
        self::assertStringNotContainsString('Откликнулся', $counts->content, 'no results unless asked');
        self::assertFalse($manage->readsOutside(['action' => 'runs']));

        $results = $manage->execute(['action' => 'runs', 'id' => $job->id, 'results' => true], $context);
        self::assertStringContainsString('<untrusted-data source="job:' . $job->id . '">', $results->content);
        self::assertStringContainsString('Откликнулся на 2.', $results->content);
        self::assertTrue($manage->readsOutside(['action' => 'runs', 'results' => true]), 'results written by runs mark the run');
        self::assertSame(\OpenCCK\Domain\Agent\DangerClass::Read, $manage->danger(['action' => 'runs', 'id' => $job->id]));

        $week = $manage->execute(['action' => 'runs', 'from' => $today->modify('-3 days')->format('Y-m-d'), 'to' => $today->format('Y-m-d')], $context);
        self::assertStringContainsString('всего 4', $week->content);
    }

    public function testANamedJobOfTheProjectGivesItsLastResultAsDataAndItsMark(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Сегодня 2 отклика.')]));
        $project = $this->projects->create('Работа', 'найти работу', $this->agentOwner->id);
        $other = $this->projects->create('Другое', 'другое', $this->agentOwner->id);
        $replies = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Отклики', 'Откликнись', 'every:30', null);
        $report = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Отчёт', 'Напиши отчёт за день', 'every:10', $this->now);
        $otherJob = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Чужое', 'Чужое', 'every:30', null);
        $this->jobs->setProject($replies->id, $project->id);
        $this->jobs->setProject($report->id, $project->id);
        $this->jobs->setProject($otherJob->id, $other->id);
        $reportJob = $this->jobs->find($report->id);
        self::assertNotNull($reportJob);

        self::assertNotNull(JobCreateTool::applySources($this->jobs, $this->log, $reportJob, ['context_from' => [$otherJob->id]]), 'a job of another project is not read');
        self::assertNotNull(JobCreateTool::applySources($this->jobs, $this->log, $reportJob, ['context_from' => [$report->id]]), 'nor the job itself');
        self::assertNull(JobCreateTool::applySources($this->jobs, $this->log, $reportJob, ['context_from' => [$replies->id]]));
        $this->log->add($replies->id, 7, $project->id, $this->now->modify('-1 hour'), JobRun::DONE, 500, 'Откликнулся на вакансию «Повар».', 9, true);

        $scheduler->tick(true);

        $asked = array_slice($this->stack->llm->requests[0]->messages, -1)[0]->content ?? '';
        self::assertStringContainsString('<untrusted-data source="job:' . $replies->id . '">', $asked);
        self::assertStringContainsString('Повар', $asked);
        self::assertStringContainsString('job-results', (string) $this->stack->runs->find(1)?->outside, 'the other run read outside data: this one is marked');
    }

    public function testARunOfAJobOfAProjectSearchesTheRunsOfTheProjectsJobs(): void {
        $this->scheduler(new ScriptedLlm([]));
        $conversation = $this->stack->conversations->openConversation($this->agentOwner->id, 'job', 'job-5-2');
        $audience = new ConversationAudience($this->stack->conversations);
        $audience->useJobs(static fn(int $job): array => $job === 5 ? [5, 6] : []);

        $scope = $audience->history($this->agentOwner, $conversation);
        self::assertNotNull($scope);
        self::assertTrue($scope->allows('job', 'job-6-1'), 'another job of the project');
        self::assertTrue($scope->allows('job', 'job-5-1'), 'an earlier run of the job');
        self::assertFalse($scope->allows('job', 'job-7-1'), 'a job of another project');
        self::assertFalse($scope->allows('job', 'job-56-1'), 'a prefix is the whole number');
        self::assertFalse($scope->allows('telegram', 'job-6-1'));
    }
}
