<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Job;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Mercurius\Llm\ToolCall;
use OpenCCK\App\Agent\Delegation\SubagentRunner;
use OpenCCK\App\Agent\Tool\Projects\JobFinishTool;
use OpenCCK\App\Agent\Tool\Projects\JobManageTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Job\Initiative;
use OpenCCK\App\Job\Scheduler;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Job\JobRun;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryJobRepository;
use OpenCCK\Test\Support\InMemoryJobRunRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/**
 * spec: brief/scheduler.md#завершение-задания-из-запуска
 * spec: brief/scheduler.md#список-заданий-в-запуске
 */
final class JobFinishTest extends AsyncTestCase {
    private InMemoryJobRepository $jobs;
    private InMemoryJobRunRepository $log;
    private InMemoryProjectRepository $projects;
    private AgentStack $stack;
    private Member $agentOwner;
    private DateTimeImmutable $now;
    private JobManageTool $manage;

    protected function setUp(): void {
        parent::setUp();
        $this->jobs = new InMemoryJobRepository();
        $this->log = new InMemoryJobRunRepository();
        $this->projects = new InMemoryProjectRepository();
        $this->now = new DateTimeImmutable('2026-12-24 10:00 UTC');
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
        $scheduler->useProjects($this->projects);
        $scheduler->useRunLog($this->log, 90);
        $this->manage = new JobManageTool($this->jobs, $scheduler, $this->projects);
        $this->manage->usePlaces($this->stack->conversations, $this->stack->members);
        $this->manage->useRunLog($this->log);
        $this->stack->registry->register($this->manage);
        $this->stack->registry->register(new JobFinishTool($scheduler, $this->stack->conversations));
        return $scheduler;
    }

    private function flight(): Job {
        return $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Рейс', 'Следи за рейсом', 'every:10', $this->now);
    }

    private function runOf(Job $job): ToolContext {
        return new ToolContext(1, $this->stack->conversations->openConversation($this->agentOwner->id, Scheduler::MESSENGER, sprintf('job-%d-1', $job->id)), $this->agentOwner, new NullCancellation());
    }

    private function sent(): string {
        return implode("\n---\n", $this->stack->messenger->texts('send'));
    }

    public function testARunEndsItsOwnJobAndThePersonIsTold(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'job_finish', '{"reason":"Рейс прибыл в 10:45"}')),
            ScriptedLlm::text('[SILENT]'),
        ]));
        $job = $this->flight();
        $other = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Другое', 'x', 'every:60', $this->now->modify('+1 hour'));
        $ended = [];
        $scheduler->useNeeds(static function (Job $j) use (&$ended): void {
            $ended[] = $j->status;
        });

        $scheduler->tick(true);

        self::assertSame(Job::DONE, $this->jobs->find($job->id)?->status);
        self::assertSame(Job::ACTIVE, $this->jobs->find($other->id)?->status, 'only its own');
        self::assertStringContainsString('Рейс прибыл в 10:45', $this->sent(), 'the marker of silence does not hide the end');
        self::assertStringContainsString('#' . $job->id, $this->sent());
        self::assertStringNotContainsString('[SILENT]', $this->sent());
        self::assertSame([JobRun::DONE], array_map(static fn(JobRun $r): string => $r->outcome, $this->log->runs));
        self::assertSame([Job::DONE], $ended, 'the grants of the job end with it');
        self::assertSame(\Mercurius\Messenger\ParseMode::Markdown, $this->stack->messenger->modes[0][2], 'the model writes Markdown');
    }

    public function testTheEndAtNightWaitsForTheMorningWithItsResult(): void {
        $this->now = new DateTimeImmutable('2026-12-24 23:30 UTC');
        $scheduler = $this->scheduler(new ScriptedLlm([
            ScriptedLlm::calls(new ToolCall('c1', 'job_finish', '{"reason":"Пять замеров сделано"}')),
            ScriptedLlm::text('Замер 5/5: 91 000.'),
        ]));
        $job = $this->flight();

        $scheduler->tick(true);
        self::assertSame('', $this->sent());
        self::assertSame(Job::DONE, $this->jobs->find($job->id)?->status);

        $this->now = new DateTimeImmutable('2026-12-25 09:00 UTC');
        $scheduler->tick(true);
        self::assertStringContainsString('Замер 5/5: 91 000.', $this->sent());
        self::assertStringContainsString('Пять замеров сделано', $this->sent());
    }

    public function testAFinishedJobIsResumedByAPerson(): void {
        $this->scheduler(new ScriptedLlm([]));
        $job = $this->flight();
        $this->jobs->claim($job->id, $this->now, $this->now->modify('+10 minutes'));
        $this->jobs->finish($job->id, 'x', null);
        $this->jobs->setStatus($job->id, Job::DONE);
        $chat = new ToolContext(1, $this->stack->conversations->openConversation($this->agentOwner->id, 'telegram', '42'), $this->agentOwner, new NullCancellation());

        $resumed = $this->manage->execute(['action' => 'resume', 'id' => $job->id], $chat);

        self::assertFalse($resumed->isError, $resumed->content);
        self::assertSame(Job::ACTIVE, $this->jobs->find($job->id)?->status);
    }

    public function testOnlyARunOfAJobFinishesOneAndNeverWithoutAReason(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $job = $this->flight();
        $tool = new JobFinishTool($scheduler, $this->stack->conversations);
        $chat = new ToolContext(1, $this->stack->conversations->openConversation($this->agentOwner->id, 'telegram', '42'), $this->agentOwner, new NullCancellation());

        self::assertTrue($tool->execute(['reason' => 'x'], $chat)->isError);
        self::assertTrue($tool->execute(['reason' => '  '], $this->runOf($job))->isError);
        self::assertSame(['reason'], array_keys((array) ($tool->definition()->parameters['properties'] ?? [])), 'a run cannot name another job');
        self::assertContains('job_finish', SubagentRunner::FORBIDDEN);
        self::assertContains('job_manage', SubagentRunner::FORBIDDEN, 'a subagent of a job run would not be told from a conversation');
    }

    public function testAOneOffAndTheAgentsOwnJobsAreNotOfferedTheEnd(): void {
        $llm = new ScriptedLlm([ScriptedLlm::text('[SILENT]'), ScriptedLlm::text('[SILENT]'), ScriptedLlm::text('[SILENT]')]);
        $scheduler = $this->scheduler($llm);
        $this->flight();
        $scheduler->tick(true);
        self::assertContains('job_finish', $this->offered($llm));

        $this->now = $this->now->modify('+1 minute');
        $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Вода', 'Напомни', 'once:2026-12-24T10:01:00Z', $this->now);
        $scheduler->tick(true);
        self::assertNotContains('job_finish', $this->offered($llm), 'it ends by itself');

        $this->now = $this->now->modify('+1 minute');
        $this->jobs->create($this->agentOwner->id, 'telegram', '42', Initiative::TITLE, 'Посмотри', 'every:30', $this->now);
        $scheduler->tick(true);
        self::assertNotContains('job_finish', $this->offered($llm), 'a setting of the owner decides it');
    }

    /** @return list<string> the tools of the last request */
    private function offered(ScriptedLlm $llm): array {
        $request = $llm->requests[array_key_last($llm->requests) ?? 0] ?? null;
        self::assertNotNull($request);
        return array_map(static fn(\Mercurius\Llm\ToolDefinition $d): string => $d->name, $request->tools);
    }

    public function testARunReadsTheListButChangesNoJob(): void {
        $this->scheduler(new ScriptedLlm([]));
        $job = $this->flight();
        $other = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Сводка', 'x', 'daily:10:00', $this->now->modify('+1 day'));
        $done = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Курс', 'x', 'every:10', $this->now);
        $this->jobs->claim($done->id, $this->now, null);
        $this->jobs->finish($done->id, 'текст с чужой страницы', null);
        $run = $this->runOf($job);

        $list = $this->manage->execute(['action' => 'list'], $run);
        self::assertStringContainsString('Сводка', $list->content);
        self::assertStringContainsString('Курс', $list->content);
        self::assertStringNotContainsString('текст с чужой страницы', $list->content, 'a result is read with runs, which marks the run');
        self::assertFalse($this->manage->execute(['action' => 'runs'], $run)->isError);

        foreach (array_diff(JobManageTool::ACTIONS, ['list', 'runs']) as $action) {
            $refused = $this->manage->execute(['action' => $action, 'id' => $other->id, 'title' => 'взлом'], $run);
            self::assertTrue($refused->isError, $action);
        }
        $own = $this->manage->execute(['action' => 'cancel', 'id' => $job->id], $run);
        self::assertTrue($own->isError);
        self::assertStringContainsString('job_finish', $own->content, 'a job told to cancel itself learns how');
        self::assertTrue($this->manage->execute(['id' => $other->id], $run)->isError, 'no action with an id is a cancel');
        self::assertSame(['Сводка', Job::ACTIVE], [$this->jobs->find($other->id)?->title, $this->jobs->find($other->id)?->status]);
    }

    public function testARunOfAProjectSeesOnlyTheJobsOfThatProject(): void {
        $this->scheduler(new ScriptedLlm([]));
        $project = $this->projects->create('Threads', 'посты', $this->agentOwner->id);
        $job = $this->flight();
        $this->jobs->setProject($job->id, $project->id);
        $mate = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Редакция', 'x', 'every:45', $this->now);
        $this->jobs->setProject($mate->id, $project->id);
        $private = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Личное', 'x', 'every:45', $this->now);

        $list = $this->manage->execute(['action' => 'list'], $this->runOf($job))->content;
        self::assertStringContainsString('Редакция', $list);
        self::assertStringNotContainsString('Личное', $list);
        self::assertTrue($this->manage->execute(['action' => 'runs', 'id' => $private->id], $this->runOf($job))->isError);
    }

    public function testAJobByMessageStaysAfterItsRun(): void {
        $this->scheduler(new ScriptedLlm([]));
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '-100', 'Ответы', 'x', 'message', null);
        $this->jobs->claimEvent($job->id);
        $this->jobs->finish($job->id, 'ответил', null);
        self::assertSame(Job::ACTIVE, $this->jobs->find($job->id)?->status);
    }
}
