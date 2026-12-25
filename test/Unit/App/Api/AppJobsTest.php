<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use DateTimeZone;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\AppJobs;
use OpenCCK\App\Agent\Tool\Projects\JobManageTool;
use OpenCCK\App\Job\JobQuestions;
use OpenCCK\App\Job\Scheduler;
use OpenCCK\App\Job\WatchedJobs;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryJobQuestionRepository;
use OpenCCK\Test\Support\InMemoryJobRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use Psr\Log\NullLogger;

/** spec: brief/client-app.md#задания-и-службы-в-приложении */
final class AppJobsTest extends AsyncTestCase {
    private WatchedJobs $jobs;
    private InMemoryProjectRepository $projects;
    private AppJobs $app;
    private JobQuestions $questions;
    private Member $agentOwner;
    private Member $ann;
    private Member $bob;

    protected function setUp(): void {
        parent::setUp();
        $stack = new AgentStack();
        $this->agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->ann = new Member(7, MemberType::Human, Role::user(), 'Аня');
        $this->bob = new Member(8, MemberType::Human, Role::user(), 'Боб');
        $stack->members->put($this->ann, 'telegram', '7');
        $stack->members->put($this->bob, 'telegram', '8');
        $this->jobs = new WatchedJobs(new InMemoryJobRepository());
        $this->projects = new InMemoryProjectRepository();
        $scheduler = new Scheduler($this->jobs, $stack->loop, $stack->runs, $stack->transcript, $stack->conversations, $stack->members, $stack->policies, $stack->registry, $stack->messenger, 'test/model', new DateTimeZone('UTC'), null, new NullLogger());
        $this->questions = new JobQuestions(new InMemoryJobQuestionRepository(), $this->jobs, $scheduler, $stack->messenger, new NullLogger(), $this->projects);
        $manage = new JobManageTool($this->jobs, $scheduler, $this->projects);
        $manage->useQuestions($this->questions);
        $this->app = new AppJobs($this->jobs, $scheduler, $manage, $this->projects, $this->questions);
    }

    public function testEachSeesTheContextsTheyMay(): void {
        $project = $this->projects->create('Отклики', 'работа', $this->ann->id);
        self::assertSame(['member:7', 'project:' . $project->id], array_column($this->app->contexts($this->ann), 'id'));
        self::assertSame(['member:8'], array_column($this->app->contexts($this->bob), 'id'));
        self::assertContains('global', array_column($this->app->contexts($this->agentOwner), 'id'));
        self::assertFalse($this->app->sees($this->bob, 'project:' . $project->id));
        self::assertFalse($this->app->sees($this->bob, 'member:7'));
        $this->expectException(AppChatError::class);
        $this->app->list($this->bob, 'global');
    }

    public function testTheListShowsStateAndActionsByRights(): void {
        $project = $this->projects->create('Отклики', 'работа', $this->ann->id);
        $this->projects->share($project->id, $this->bob->id, 'read', null);
        $job = $this->jobs->create($this->ann->id, 'telegram', '-100', 'Отклики hh', 'Откликнись', 'every:30', new DateTimeImmutable('+30 minutes'));
        $this->jobs->setProject($job->id, $project->id);
        $this->jobs->setRunOptions($job->id, 'ls new', 0);
        $own = $this->jobs->create($this->bob->id, 'telegram', '8', 'Своё', 'Напомни', 'daily:09:00', new DateTimeImmutable('+1 day'));

        $ann = $this->app->list($this->ann, 'project:' . $project->id)['items'];
        self::assertSame('Отклики hh', $ann[0]['title']);
        self::assertSame('active', $ann[0]['state']);
        self::assertSame('ls new', $ann[0]['check']);
        self::assertSame(['pause', 'run_now', 'cancel'], $ann[0]['actions']);
        $bob = $this->app->list($this->bob, 'project:' . $project->id)['items'];
        self::assertSame([], $bob[0]['actions'], 'a reader sees the job and does not manage it');
        self::assertSame([$own->id], array_column($this->app->list($this->bob, 'member:8')['items'], 'id'));
        self::assertNotContains($job->id, array_column($this->app->list($this->agentOwner, 'global')['items'], 'id'), 'the shared context has the jobs without a project');
    }

    /** spec: brief/client-app.md#отметки-проектов */
    public function testTheEventOfAJobNamesItsProjectAndThatARunEnded(): void {
        $project = $this->projects->create('Отклики', 'работа', $this->ann->id);
        $job = $this->jobs->create($this->ann->id, 'telegram', '-100', 'Отклики hh', 'Откликнись', 'every:30', new DateTimeImmutable('+30 minutes'));
        $this->jobs->setProject($job->id, $project->id);
        $job = $this->jobs->find($job->id) ?? $job;
        $members = new \OpenCCK\Test\Support\InMemoryMemberRepository();
        $rows = new \OpenCCK\Test\Support\InMemoryAppChatRepository();
        $protocol = new \OpenCCK\App\Api\AppProtocol(
            new \OpenCCK\App\Api\AppChats($rows, $this->projects, new \OpenCCK\Test\Support\InMemoryGroupRepository(), $members, new NullLogger()),
            new \OpenCCK\App\Api\AppHistory(new \OpenCCK\Test\Support\InMemoryAppMessageRepository(), 'Mercurius', $rows),
            new \Mercurius\Messenger\Websocket\WebsocketMessenger(),
            static fn(\Mercurius\Messenger\IncomingMessage $m): bool => true,
            new NullLogger(),
        );
        $people = [7 => $this->ann, 8 => $this->bob];
        $protocol->useJobs($this->app, static fn(int $id): ?Member => $people[$id] ?? null);
        $told = [];
        foreach ([7, 8] as $id) {
            $protocol->attach($id, static function (string $method, mixed $params) use (&$told, $id): bool {
                $told[] = [$id, $method, $params];
                return true;
            });
        }

        $protocol->jobChanged($job);
        $protocol->jobEnded($job);
        \Amp\delay(1.1);
        $protocol->jobChanged($job);
        \Amp\delay(1.1);
        self::assertSame([
            [7, 'jobs.changed', ['job' => $job->id, 'project' => $project->id, 'ended' => true]],
            [7, 'jobs.changed', ['job' => $job->id, 'project' => $project->id, 'ended' => false]],
        ], $told, 'only who sees the job');
    }

    public function testActionsGoThroughJobManageAndTellWhoWatches(): void {
        $told = [];
        $this->jobs->watch(static function (Job $job) use (&$told): void {
            $told[] = $job->id . ':' . $job->status;
        });
        $job = $this->jobs->create($this->ann->id, 'telegram', '7', 'Почта', 'Разбери', 'every:30', new DateTimeImmutable('+30 minutes'));

        self::assertTrue($this->app->act($this->ann, $job->id, 'pause')['ok']);
        self::assertSame(Job::PAUSED, $this->jobs->find($job->id)?->status);
        self::assertContains($job->id . ':paused', $told);
        self::assertSame('paused', $this->app->list($this->ann, 'member:7')['items'][0]['state']);
        self::assertSame(['resume', 'cancel'], $this->app->list($this->ann, 'member:7')['items'][0]['actions']);
        try {
            $this->app->act($this->bob, $job->id, 'resume');
            self::fail('another member does not see the job');
        } catch (AppChatError $e) {
            self::assertSame(AppChatError::NOT_FOUND, $e->reason);
        }
        $this->expectException(AppChatError::class);
        $this->app->act($this->ann, $job->id, 'edit');
    }

    public function testAWaitingQuestionShowsAndIsWithdrawn(): void {
        $job = $this->jobs->create($this->ann->id, 'telegram', '7', 'Вход', 'Войди', 'every:30', new DateTimeImmutable('+30 minutes'));
        $this->questions->ask($job, 1, 'Код из SMS?', '', 30, false);

        $row = $this->app->list($this->ann, 'member:7')['items'][0];
        self::assertSame('waiting', $row['state']);
        $question = $row['question'];
        self::assertIsArray($question);
        self::assertSame('Код из SMS?', $question['text'] ?? null);
        $actions = $row['actions'];
        self::assertIsArray($actions);
        self::assertContains('unask', $actions);
        self::assertTrue($this->app->act($this->ann, $job->id, 'unask')['ok']);
        self::assertSame('active', $this->app->list($this->ann, 'member:7')['items'][0]['state']);
    }

    /** spec: brief/scheduler.md#журнал-запусков-заданий */
    public function testTheRunsOfAJobAreReadByWhoeverSeesIt(): void {
        $log = new \OpenCCK\Test\Support\InMemoryJobRunRepository();
        $this->app->useRunLog($log);
        $job = $this->jobs->create($this->ann->id, 'telegram', '7', 'Почта', 'Разбери', 'every:30', new DateTimeImmutable('+30 minutes'));
        $log->add($job->id, 1, null, new DateTimeImmutable('-1 hour'), \OpenCCK\Domain\Job\JobRun::DONE, 900, 'Разобрал 3 письма.', 1, false);
        $log->add($job->id, 2, null, new DateTimeImmutable('-30 minutes'), \OpenCCK\Domain\Job\JobRun::SKIPPED, 0, '', null, false);

        $items = $this->app->runs($this->ann, $job->id)['items'];
        self::assertSame([2, 1], array_column($items, 'number'), 'newest first');
        self::assertSame('Разобрал 3 письма.', $items[1]['result']);
        $this->expectException(AppChatError::class);
        $this->app->runs($this->bob, $job->id);
    }
}
