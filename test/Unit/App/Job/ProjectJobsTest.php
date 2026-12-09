<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Job;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Mercurius\Memory\Domain\ContentScreen;
use OpenCCK\App\Agent\Tool\Projects\JobCreateTool;
use OpenCCK\App\Agent\Tool\Projects\JobManageTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Job\Scheduler;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryJobRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/**
 * spec: brief/scheduler.md#задания-проекта
 */
final class ProjectJobsTest extends AsyncTestCase {
    private DateTimeImmutable $now;
    private InMemoryJobRepository $jobs;
    private InMemoryProjectRepository $projects;
    private AgentStack $stack;
    private Member $agentOwner;
    private Member $agent;
    /** @var list<array{int, string}> who was told what in their private place */
    private array $told = [];

    protected function setUp(): void {
        parent::setUp();
        $this->now = new DateTimeImmutable('2026-11-17 10:00:00 UTC');
        $this->jobs = new InMemoryJobRepository();
        $this->projects = new InMemoryProjectRepository();
    }

    private function scheduler(ScriptedLlm $llm): Scheduler {
        $this->stack = new AgentStack($llm);
        $this->agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $this->agent = $this->stack->members->createAgent('helper', Role::user());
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
            null,
            new NullLogger(),
            fn(): DateTimeImmutable => $this->now,
        );
        $scheduler->useProjects($this->projects);
        $scheduler->useInbox(function (Member $to, string $text): bool {
            $this->told[] = [$to->id, $text];
            return true;
        });
        return $scheduler;
    }

    private function as(Member $sender, string $messenger = 'a2a'): ToolContext {
        return new ToolContext($sender->id, $this->stack->conversations->openConversation($sender->id, $messenger, 'chat-' . $sender->id), $sender, new NullCancellation());
    }

    private function create(Scheduler $scheduler): JobCreateTool {
        return new JobCreateTool($this->jobs, $this->stack->conversations, $scheduler, new ContentScreen(), null, $this->projects);
    }

    public function testAJobOfAProjectRunsInTheNameOfItsAgentOwnerAndReportsToThem(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Откликов: 3.')]));
        $project = $this->projects->create('Поиск', 'работа');
        $job = $this->jobs->create($this->agent->id, 'a2a', 'a2a-ctx', 'Отклики', 'Сделай отклики', 'every:60', $this->now->modify('-1 minute'));
        $this->jobs->setProject($job->id, $project->id);

        $scheduler->tick(true);

        $run = $this->stack->runs->find(1);
        self::assertSame($this->agentOwner->id, $run?->memberId, 'the project is the owner\'s: the run is theirs, with their sandbox and browser profile');
        self::assertStringContainsString('Поиск', $this->stack->llm->requests[0]->messages[0]->content ?? '', 'the run knows its project');
        self::assertNull($this->projects->active(Scheduler::MESSENGER, 'job-1-1'), 'the run is unbound from the project when it ends');
        self::assertSame($this->agentOwner->id, $this->told[0][0], 'no topic: the report goes to the owner of the project');
        self::assertStringContainsString('Откликов: 3.', $this->told[0][1]);
        self::assertSame([], $this->stack->messenger->texts('send'), 'not into the chat of whoever set the job');
    }

    public function testAJobRunsInItsRoleAndTheContextOfItsEffort(): void {
        // spec: brief/models.md#усилие-мышления — the project of the job, else the personal context of its author
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('ok'), ScriptedLlm::text('ok')]));
        $project = $this->projects->create('Поиск', 'работа');
        $inProject = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Отклики', 'Сделай отклики', 'every:60', $this->now->modify('-1 minute'));
        $this->jobs->setProject($inProject->id, $project->id);
        $this->jobs->setModelRole($inProject->id, 'cheap');
        $own = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Сводка', 'Сделай сводку', 'every:60', $this->now->modify('-1 minute'));

        $scheduler->tick(true);

        $runs = [$this->stack->runs->find(1), $this->stack->runs->find(2)];
        $byScope = [];
        foreach ($runs as $run) {
            $byScope[(string) $run?->effortScope] = $run?->role;
        }
        self::assertSame(['project:' . $project->id => 'cheap', 'member:' . $this->agentOwner->id => 'main'], $byScope);
    }

    /** spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — a job of a project gets its connections */
    public function testAJobOfAProjectGetsTheConnectionsOfTheProject(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Готово.')]));
        $project = $this->projects->create('Поиск', 'работа');
        $this->stack->registry->registerIn('project:' . $project->id, new \OpenCCK\Test\Support\FakeTool('mcp_docs_search'));
        $this->stack->registry->registerIn('project:999', new \OpenCCK\Test\Support\FakeTool('mcp_other_search'));
        $job = $this->jobs->create($this->agent->id, 'a2a', 'a2a-ctx', 'Отклики', 'Сделай отклики', 'every:60', $this->now->modify('-1 minute'));
        $this->jobs->setProject($job->id, $project->id);

        $scheduler->tick(true);

        $tools = array_map(static fn(\Mercurius\Llm\ToolDefinition $d): string => $d->name, $this->stack->llm->requests[0]->tools);
        self::assertContains('mcp_docs_search', $tools);
        self::assertNotContains('mcp_other_search', $tools);
    }

    /**
     * spec: brief/agent-loop.md#папка-контекста — a job of a project works in the project's folder: its commands find
     * what the chat of the project left there (a job ran in the owner's own folder and did not find the keys of the project)
     */
    public function testAJobOfAProjectWorksInTheFolderOfTheProject(): void {
        $seen = [];
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::calls(new \Mercurius\Llm\ToolCall('c1', 'where_am_i', '{}')), ScriptedLlm::text('Готово.')]));
        $this->stack->registry->register(new \OpenCCK\Test\Support\FakeTool('where_am_i', handler: static function (array $args, ToolContext $context) use (&$seen): \OpenCCK\App\Agent\Tool\ToolResult {
            $seen[] = \OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context);
            return \OpenCCK\App\Agent\Tool\ToolResult::ok('ok');
        }));
        $scheduler->useSandboxHolders(new \OpenCCK\App\Service\SandboxHolders(fn(): int => $this->agentOwner->id));
        $project = $this->projects->create('Мультики', 'шортсы');
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Выпуск', 'Сделай выпуск', 'every:60', $this->now->modify('-1 minute'));
        $this->jobs->setProject($job->id, $project->id);

        $scheduler->tick(true);

        self::assertSame([\OpenCCK\Sandbox\Workspace::projectHolder($project->id, $this->agentOwner->id)], $seen);
    }

    /** spec: brief/self-improvement.md#самоулучшение — the self-review keeps its white list: no connections of the owner */
    public function testTheSelfReviewGetsNoConnections(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Готово.')]));
        $this->stack->registry->registerIn('member:' . $this->agentOwner->id, new \OpenCCK\Test\Support\FakeTool('mcp_docs_write'));
        $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'self-review', 'Проверь себя', 'every:60', $this->now->modify('-1 minute'));

        $scheduler->tick(true);

        $tools = array_map(static fn(\Mercurius\Llm\ToolDefinition $d): string => $d->name, $this->stack->llm->requests[0]->tools);
        self::assertNotContains('mcp_docs_write', $tools);
    }

    public function testAJobOfAProjectGetsTheProjectsMemoryFile(): void {
        // spec: brief/memory.md#файл-памяти-места — a job of a project gets the project's MEMORY.md as a chat of the project does
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Готово.')]));
        $project = $this->projects->create('Поиск', 'работа');
        $seen = [];
        $scheduler->usePlaceMemory(function (Member $sender, string $messenger, string $chat) use (&$seen): array {
            $seen[] = [$messenger, $this->projects->active($messenger, $chat)?->name];
            return ['ПРАВИЛА ПРОЕКТА: откликаться только на удалёнку', 'ЗАМЕТКИ ПРОЕКТА'];
        });
        $job = $this->jobs->create($this->agent->id, 'a2a', 'a2a-ctx', 'Отклики', 'Сделай отклики', 'every:60', $this->now->modify('-1 minute'));
        $this->jobs->setProject($job->id, $project->id);

        $scheduler->tick(true);

        $system = $this->stack->llm->requests[0]->messages[0]->content ?? '';
        self::assertSame([[Scheduler::MESSENGER, 'Поиск']], $seen, 'read while the run is bound to the project');
        self::assertStringContainsString('ПРАВИЛА ПРОЕКТА: откликаться только на удалёнку', $system);
        self::assertStringContainsString('ЗАМЕТКИ ПРОЕКТА', $system);
    }

    public function testAJobOfAProjectReportsIntoTheTopicOfTheProject(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Готово.')]));
        $project = $this->projects->create('Поиск', 'работа');
        $this->projects->activate('telegram', '-100500', $project->id, '4');
        $job = $this->jobs->create($this->agent->id, 'a2a', 'a2a-ctx', 'Отклики', 'Сделай отклики', 'every:60', $this->now->modify('-1 minute'));
        $this->jobs->setProject($job->id, $project->id);

        $scheduler->tick(true);

        self::assertContains('4', $this->stack->messenger->threads);
        self::assertStringContainsString('Готово.', implode("\n", $this->stack->messenger->texts('send')));
        // spec: brief/scheduler.md#задания-проекта — the agent that set the job hears its outcome too: it is not in the topic
        self::assertSame([$this->agent->id], array_map(static fn(array $told): int => $told[0], $this->told));
        self::assertStringContainsString('Готово.', $this->told[0][1]);
    }

    public function testTheOutcomeOfAProjectJobIsMirroredFromItsTopic(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Готово.')]));
        $mirrored = [];
        $scheduler->useMirror(static function (int $project, string $chat, string $thread, string $text) use (&$mirrored): void {
            $mirrored[] = [$project, $chat, $thread, $text];
        });
        $project = $this->projects->create('Поиск', 'работа');
        $this->projects->activate('telegram', '-100500', $project->id, '4');
        $job = $this->jobs->create($this->agent->id, 'a2a', 'a2a-ctx', 'Отклики', 'Сделай отклики', 'every:60', $this->now->modify('-1 minute'));
        $this->jobs->setProject($job->id, $project->id);

        $scheduler->tick(true);

        // spec: brief/channels.md#поток-проекта-в-нескольких-местах — the other places of the project get the outcome
        self::assertCount(1, $mirrored);
        self::assertSame([$project->id, '-100500', '4'], array_slice($mirrored[0], 0, 3));
        self::assertStringContainsString('Готово.', $mirrored[0][3]);
    }

    public function testAJobAnAgentSetForItselfReportsToThatAgent(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([ScriptedLlm::text('Сделано.')]));
        $this->jobs->create($this->agent->id, 'a2a', 'a2a-ctx', 'Проверка', 'Проверь', 'every:60', $this->now->modify('-1 minute'));

        $scheduler->tick(true);

        self::assertSame($this->agent->id, $this->told[0][0], 'a chat of the network of agents is not a chat of the channel: the agent is told over the network');
        self::assertSame([], $this->stack->messenger->texts('send'));
    }

    public function testAMemberSetsAJobOfAProjectOnlyByTheAgentOwnersCard(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $project = $this->projects->create('Поиск', 'работа');
        $this->projects->share($project->id, $this->agent->id, 'write', null);
        $tool = $this->create($scheduler);
        $args = ['title' => 'Отклики', 'prompt' => 'Сделай отклики', 'schedule' => 'every:60', 'project' => 'Поиск'];

        $prepared = $tool->prepare($args, $this->agent, $this->stack->policies->forMember($this->agent), new NullCancellation());
        self::assertIsArray($prepared);
        self::assertSame(DangerClass::Irreversible, $tool->danger($prepared), 'the job will run in the name of the project\'s owner: the owner of the agent sees it first');
        self::assertSame('job-create:project:' . $project->id, $tool->grantKey($prepared));

        self::assertFalse($tool->execute($prepared, $this->as($this->agent))->isError);
        $job = $this->jobs->find(1) ?? self::fail('no job');
        self::assertSame($project->id, $job->projectId);
        self::assertTrue($job->trusted, 'the owner saw the job on the card: saved grants apply in its runs');

        $own = $tool->prepare($args, $this->agentOwner, $this->stack->policies->forMember($this->agentOwner), new NullCancellation());
        self::assertIsArray($own);
        self::assertSame(DangerClass::Write, $tool->danger($own), 'the owner of the project sets its jobs without a card');
    }

    public function testAJobSetInARunOfAProjectWithoutAProjectNameIsAJobOfThatProject(): void {
        // spec: brief/scheduler.md#задания-проекта — in a project a member manages its jobs by the level, not by a personal grant
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $project = $this->projects->create('Поиск', 'работа');
        $this->projects->share($project->id, $this->agent->id, 'write', null);
        $tool = $this->create($scheduler);
        $inProject = $this->stack->policies->forMember($this->agent)->withMcpContext(\OpenCCK\Domain\Agent\WorkContext::project($project->id));

        $prepared = $tool->prepare(['title' => 'Отклики', 'prompt' => 'Сделай отклики', 'schedule' => 'every:60'], $this->agent, $inProject, new NullCancellation());

        self::assertIsArray($prepared);
        self::assertSame($project->id, $prepared['project_id'] ?? null, 'not a personal job of the writer');
        self::assertSame(DangerClass::Irreversible, $tool->danger($prepared), 'in the name of the project\'s owner: by the card');
    }

    public function testAPersonalJobNeedsTheMembersOwnRightToSetJobs(): void {
        // spec: brief/participants.md#политика-проекта — the tools of projects do not give personal jobs
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $tool = $this->create($scheduler);
        $tool->usePolicies($this->stack->policies);
        $args = ['title' => 'Отклики', 'prompt' => 'Сделай отклики', 'schedule' => 'every:60'];

        self::assertIsString($tool->prepare($args, $this->agent, $this->stack->policies->forMember($this->agent)->withTool('job_create'), new NullCancellation()), 'no job_create of their own');
        $this->stack->policies->update($this->agent, ['tools' => ['job_create']]);
        self::assertIsArray($tool->prepare($args, $this->agent, $this->stack->policies->forMember($this->agent), new NullCancellation()));
    }

    public function testAJobOfAProjectNeedsTheWriteLevel(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $project = $this->projects->create('Поиск', 'работа');
        $tool = $this->create($scheduler);
        $args = ['title' => 'Отклики', 'prompt' => 'Сделай отклики', 'schedule' => 'every:60', 'project' => 'Поиск'];

        self::assertIsString($tool->prepare($args, $this->agent, $this->stack->policies->forMember($this->agent), new NullCancellation()), 'a visitor to the project');
        $this->projects->share($project->id, $this->agent->id, 'read', null);
        self::assertIsString($tool->prepare($args, $this->agent, $this->stack->policies->forMember($this->agent), new NullCancellation()), 'read does not set jobs');
    }

    public function testTheAgentOwnerOfAProjectSeesItsJobsAndPutsAJobIntoIt(): void {
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $project = $this->projects->create('Поиск', 'работа');
        $job = $this->jobs->create($this->agent->id, 'a2a', 'a2a-ctx', 'Отклики', 'Сделай отклики', 'every:60', $this->now->modify('+1 hour'));
        $manage = new JobManageTool($this->jobs, $scheduler, $this->projects);

        self::assertFalse($manage->execute(['action' => 'to_project', 'id' => $job->id, 'project' => 'Поиск'], $this->as($this->agentOwner, 'telegram'))->isError);
        self::assertSame($project->id, $this->jobs->find($job->id)?->projectId);

        $member = $this->stack->members->createAgent('second', Role::user());
        self::assertStringNotContainsString('Отклики', $manage->execute(['action' => 'list'], $this->as($member))->content);
        $this->projects->share($project->id, $member->id, 'write', null);
        self::assertStringContainsString('Отклики', $manage->execute(['action' => 'list'], $this->as($member))->content, 'a member sees the jobs of the project');
        self::assertFalse($manage->execute(['action' => 'pause', 'id' => $job->id], $this->as($member))->isError, 'and with the write level manages them');

        self::assertTrue($manage->execute(['action' => 'to_project', 'id' => $job->id, 'project' => 'Поиск'], $this->as($member))->isError, 'only the owner of a project puts a job into it');
        self::assertInstanceOf(Project::class, $project);
    }

    public function testAFileSentFromAJobRunGoesWhereTheReportGoes(): void {
        // spec: brief/scheduler.md#задания-проекта — the conversation of a run is not a chat of the messenger: what the
        //       run sends "here" goes to the topic of the project, else to the chat the job was set in
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $project = $this->projects->create('Новости', 'дайджест');
        $this->projects->activate('telegram', '-100500', $project->id, '4');
        $inTopic = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Дайджест', 'Собери', 'every:60', $this->now->modify('+1 hour'));
        $this->jobs->setProject($inTopic->id, $project->id);
        $plain = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Диск', 'Проверь', 'every:60', $this->now->modify('+1 hour'), null, '7');

        self::assertSame(['-100500', '4'], $scheduler->homeOf(sprintf('job-%d-3', $inTopic->id)));
        self::assertSame(['42', '7'], $scheduler->homeOf(sprintf('job-%d-1', $plain->id)));
        self::assertNull($scheduler->homeOf('job-999-1'));

        $recipients = new \OpenCCK\App\Agent\Tool\Messaging\Recipients($this->stack->members, 'telegram');
        $recipients->useHome(static fn(\OpenCCK\Domain\Agent\ConversationMeta $meta): ?array => $meta->messenger === Scheduler::MESSENGER ? $scheduler->homeOf($meta->chatId) : null);
        $conversation = $this->stack->conversations->openConversation($this->agentOwner->id, Scheduler::MESSENGER, sprintf('job-%d-3', $inTopic->id));
        $context = new ToolContext(1, $conversation, $this->agentOwner, new NullCancellation());
        self::assertSame(['-100500', '4'], $recipients->where(null, $context, $this->stack->conversations));
    }

    public function testTheProjectShowsItsJobsAndItsFolder(): void {
        // spec: brief/scheduler.md#задания-проекта — asked about "the task that collects news", the agent finds the job in
        //       the project instead of setting a second one
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $project = $this->projects->create('Новости', 'дайджест');
        $this->projects->activate('telegram', '-100500', $project->id, '4');
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Утренний дайджест', 'Собери', 'daily:10:00', $this->now->modify('+1 hour'));
        $this->jobs->setProject($job->id, $project->id);
        $context = new \OpenCCK\App\Agent\ProjectContext($this->projects);
        $context->useJobs(fn(int $id): array => array_map(static fn(\OpenCCK\Domain\Job\Job $j): string => JobManageTool::line($j, $scheduler), $this->jobs->ofProjects([$id])));

        $block = $context->block($this->agentOwner, 'telegram', '-100500', '4');
        self::assertStringContainsString('Утренний дайджест', $block);
        self::assertStringContainsString('job_manage', $block);
        self::assertStringContainsString(sprintf('projects/%d/', $project->id), $block);

        $tool = new \OpenCCK\App\Agent\Tool\Projects\ProjectTool($this->projects, $this->stack->conversations, $context);
        $shown = $tool->execute(['name' => 'Новости'], $this->as($this->agentOwner, 'telegram'))->content;
        self::assertStringContainsString('Утренний дайджест', $shown);
        self::assertStringContainsString(sprintf('projects/%d/', $project->id), $shown);
    }

    public function testAnEditNamingAProjectMovesTheJobThereAndSaysSo(): void {
        // spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов — edit with project was silently ignored, the agent
        //       told the owner the job had moved
        $scheduler = $this->scheduler(new ScriptedLlm([]));
        $project = $this->projects->create('Новости', 'дайджест');
        $job = $this->jobs->create($this->agentOwner->id, 'telegram', '42', 'Дайджест', 'Собери новости', 'daily:05:00', $this->now->modify('+1 hour'));
        $manage = new JobManageTool($this->jobs, $scheduler, $this->projects, new \Mercurius\Memory\Domain\ContentScreen());

        $edited = $manage->execute(['action' => 'edit', 'id' => $job->id, 'prompt' => 'Собери новости без источников', 'project' => 'Новости'], $this->as($this->agentOwner, 'telegram'));

        self::assertFalse($edited->isError, $edited->content);
        self::assertSame($project->id, $this->jobs->find($job->id)?->projectId);
        self::assertStringContainsString('«Новости»', $edited->content, 'the answer names the project');
        self::assertTrue($manage->execute(['action' => 'edit', 'id' => $job->id, 'project' => 'Нет такого'], $this->as($this->agentOwner, 'telegram'))->isError, 'a project that cannot be is an error, not silence');
    }

    public function testAJobOfAProjectRunsAtTenByTheProjectsZoneNotItsAgentOwners(): void {
        // spec: brief/scheduler.md#часовой-пояс-проекта
        $this->stack = new AgentStack(new ScriptedLlm([]));
        $this->agentOwner = $this->stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $people = new \OpenCCK\Test\Support\InMemoryMemberPrefRepository();
        $people->save($this->agentOwner->id, 'Europe/Moscow', null);
        $projectPrefs = new \OpenCCK\Test\Support\InMemoryProjectPrefRepository();
        $clock = new \OpenCCK\App\Job\MemberClock($people, new DateTimeZone('UTC'), null);
        $clock->useProjects($projectPrefs);
        $scheduler = new Scheduler($this->jobs, $this->stack->loop, $this->stack->runs, $this->stack->transcript, $this->stack->conversations, $this->stack->members, $this->stack->policies, $this->stack->registry, $this->stack->messenger, 'test/model', new DateTimeZone('UTC'), null, new NullLogger(), fn(): DateTimeImmutable => $this->now, clock: $clock);
        $scheduler->useProjects($this->projects);
        $project = $this->projects->create('Таиланд', '');
        $edit = new \OpenCCK\App\Agent\Tool\Projects\ProjectEditTool($this->projects, $this->stack->conversations);
        $edit->usePrefs($projectPrefs, $scheduler->rescheduleProject(...));
        $agentOwner = $this->as($this->agentOwner, 'telegram');

        self::assertTrue($edit->execute(['action' => 'timezone', 'project' => 'Таиланд', 'text' => 'Mars/Olympus'], $agentOwner)->isError, 'not a zone');
        self::assertFalse($edit->execute(['action' => 'timezone', 'project' => 'Таиланд', 'text' => 'Asia/Bangkok'], $agentOwner)->isError);
        $created = $this->create($scheduler)->execute(['title' => 'Утро', 'prompt' => 'Сводка', 'schedule' => 'daily:10:00', 'project_id' => $project->id], $agentOwner);
        self::assertFalse($created->isError, $created->content);
        $job = $this->jobs->find(1);
        self::assertNotNull($job);

        self::assertSame('10:00', $job->nextRunAt?->setTimezone(new DateTimeZone('Asia/Bangkok'))->format('H:i'), 'ten by the project\'s zone');
        self::assertSame('Asia/Bangkok', $scheduler->zoneOf($job)->getName());
        self::assertStringContainsString('+07', $created->content);
        $this->jobs->setProject($job->id, null);
        self::assertSame('Europe/Moscow', $scheduler->zoneOf($this->jobs->find(1) ?? $job)->getName(), 'out of the project — its owner\'s own zone');

        $this->jobs->setProject($job->id, $project->id);
        self::assertFalse($edit->execute(['action' => 'timezone', 'project' => 'Таиланд', 'text' => ''], $agentOwner)->isError);
        self::assertSame('10:00', $this->jobs->find(1)?->nextRunAt?->setTimezone(new DateTimeZone('UTC'))->format('H:i'), 'back to the environment\'s zone, counted again');
    }
}
