<?php

declare(strict_types=1);

/**
 * Jobs by schedule and by event, self-improvement, groups, forum topics and channels.
 *
 * A part of the start of the agent: bootstrap/index.php includes the parts in order, in one scope. A part reads what the parts
 * before it made and leaves what it makes to the parts after it.
 */

use Mercurius\Messenger\Telegram\TelegramMessenger;
use OpenCCK\App\Agent\ProjectContext;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Projects\JobCreateTool;
use OpenCCK\App\Agent\Tool\Projects\JobManageTool;
use OpenCCK\App\Agent\Tool\Projects\ProjectEditTool;
use OpenCCK\App\Agent\Tool\Projects\ProjectTool;
use OpenCCK\App\Job\Scheduler;
use OpenCCK\App\Web\TextExtractor;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Http\HttpClients;
use OpenCCK\Infrastructure\Repository\PostgresJobRepository;
use Mercurius\Memory\Domain\ContentScreen;

/**
 * Made by the parts before this one:
 *
 * @var OpenCCK\Domain\Repository\GitPersonRepository $gitPeople
 * @var OpenCCK\App\Agent\Tool\Guard\AddressGuard $addressGuard
 * @var Closure(): Amp\Http\Client\HttpClient $webHttp
 * @var string $homeMessenger
 * @var list<string> $connectedMessengers
 * @var Mercurius\Messenger\RoutingMessenger $messenger
 * @var OpenCCK\Infrastructure\Repository\PostgresConversationRepository $conversations
 * @var OpenCCK\App\Agent\Model\ReasoningEfforts $reasoningEfforts
 * @var OpenCCK\App\Service\ChatChoices $chatChoices
 * @var OpenCCK\Infrastructure\Repository\PostgresReasoningEffortRepository $reasoningEffortStore
 * @var OpenCCK\App\Agent\ContextMemory|null $contextMemory
 * @var Amp\Postgres\PostgresConnectionPool $db
 * @var OpenCCK\App\Agent\ConversationAudience $audience
 * @var OpenCCK\Infrastructure\Config\MemorySettings $memorySettings
 * @var OpenCCK\Infrastructure\Config\LlmSettings $llmSettings
 * @var Monolog\Logger $logger
 * @var OpenCCK\App\Agent\AgentLoop $loop
 * @var OpenCCK\App\Agent\Model\ModelRoles $modelRoles
 * @var OpenCCK\App\Agent\Model\ModelRouter $modelRouter
 * @var OpenCCK\App\Agent\Context\ContextLimits $contextLimits
 * @var OpenCCK\Domain\Entity\Member $configAgentOwner
 * @var OpenCCK\App\Service\AgentOwnerDirectory $agentOwnerDirectory
 * @var OpenCCK\App\Service\PolicyService $policies
 * @var OpenCCK\App\Mcp\McpSecrets $mcpSecrets
 * @var OpenCCK\App\Mcp\WatchedMcpServers $mcpServers
 * @var OpenCCK\App\Mcp\McpManager $mcpManager
 * @var OpenCCK\Infrastructure\Repository\PostgresSecretInheritanceRepository $secretInheritance
 * @var OpenCCK\App\Service\RoleCatalog $roleCatalog
 * @var OpenCCK\Infrastructure\Repository\PostgresMemberRepository $members
 * @var OpenCCK\Infrastructure\Repository\PostgresProjectRepository $projectRepository
 * @var OpenCCK\App\Agent\Tool\Agents\RequestToolTool $requestTool
 * @var OpenCCK\App\Vault\Vault $vault
 * @var OpenCCK\Infrastructure\Repository\PostgresRunRepository $runs
 * @var OpenCCK\Infrastructure\Repository\PostgresRoutingDecisionRepository $routingDecisions
 * @var OpenCCK\Infrastructure\Sandbox\HttpSandboxClient|null $sandbox
 * @var OpenCCK\App\Agent\Tool\ResultStore|null $resultStore
 * @var OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool|null $runCommandTool
 * @var OpenCCK\Infrastructure\Repository\PostgresApprovalRepository $approvalStore
 * @var OpenCCK\App\Agent\Tool\Web\BrowserTool|null $browserTool
 * @var OpenCCK\App\Agent\Grants\RepoFolders|null $repoFolders
 * @var Mercurius\Llm\LlmClient $llm
 * @var OpenCCK\Infrastructure\Browser\BrowserClient|null $browserClient
 * @var OpenCCK\App\Agent\RunQueue $runQueue
 * @var OpenCCK\App\Skill\SkillLibrary $skillLibrary
 * @var OpenCCK\Infrastructure\Config\TelegramSettings $telegram
 * @var OpenCCK\App\Agent\Tool\ToolRegistry $tools
 * @var OpenCCK\App\Agent\Tool\Messaging\Recipients $recipients
 * @var OpenCCK\App\Agent\ApprovalService $approvals
 * @var OpenCCK\Infrastructure\Repository\PostgresTranscriptRepository $transcript
 * @var OpenCCK\Infrastructure\Repository\PostgresProjectSleepRepository $projectSleep
 * @var OpenCCK\Infrastructure\Repository\PostgresContextLimitRepository $contextLimitRepository
 */

// spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов — jobs by a schedule, run without the owner, reported by the scheduler
$agentOwnerZone = new DateTimeZone(\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'AGENT_OWNER_TIMEZONE') ?? '+03:00');
$quietRaw = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'QUIET_HOURS') ?? '23-8';
$quietHours = preg_match('~^(\d{1,2})-(\d{1,2})$~', $quietRaw, $q) === 1 ? [(int) $q[1] % 24, (int) $q[2] % 24] : null;
// spec: brief/client-app.md#задания-и-службы-в-приложении — a change of a job is told to the lists of the app
$jobRepository = new \OpenCCK\App\Job\WatchedJobs(new PostgresJobRepository($db));
$jobTokens = max(1000, (int) (\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'JOB_TOKEN_BUDGET') ?? '300000'));
// spec: brief/scheduler.md#наблюдение-за-страницей — a watched address is read through the guard of internal addresses, as text
$jobWatchHttp = $webHttp();
$jobWatchText = new TextExtractor();
// spec: brief/scheduler.md#инициатива-агента — initiative messages: a daily cap of reports the owner did not ask for now
$proactivePerDay = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'INITIATIVE_PER_DAY');
$proactiveBudget = new \OpenCCK\App\Job\ProactiveBudget($proactivePerDay !== null && ctype_digit($proactivePerDay) ? (int) $proactivePerDay : 6, $agentOwnerZone);
// spec: brief/members.md#несколько-пользователей — a member's own time zone and quiet hours for their jobs
$memberPrefs = new \OpenCCK\Infrastructure\Repository\PostgresMemberPrefRepository($db);
$memberClock = new \OpenCCK\App\Job\MemberClock($memberPrefs, $agentOwnerZone, $quietHours);
// spec: brief/scheduler.md#часовой-пояс-проекта — a project keeps its own clock, the environment's by default
$projectPrefs = new \OpenCCK\Infrastructure\Repository\PostgresProjectPrefRepository($db);
$memberClock->useProjects($projectPrefs);
// spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия — the line names the model of the conversation asked in
$limitsInForce = static function (int $conversationId, ?int $tokens, ?int $percent) use ($conversations, $modelRoles, $modelRouter, $contextLimits): string {
    $model = $conversations->meta($conversationId)->model ?? (string) $modelRoles->model(\OpenCCK\Domain\Agent\ModelRole::MAIN);
    return \OpenCCK\App\Agent\Context\ContextLimits::describe($tokens, $percent, [$model, $modelRouter->window($model), $modelRouter->fullWindow($model)], $contextLimits->agent());
};
$tools->register(new \OpenCCK\App\Agent\Tool\Memory\MyPreferencesTool($memberPrefs, $memberClock, $contextLimitRepository, $gitPeople, $limitsInForce));
$scheduler = new Scheduler($jobRepository, $loop, $runs, $transcript, $conversations, $members, $policies, $tools, $messenger, $llmSettings->model, $agentOwnerZone, $quietHours, $logger, tokenBudget: $jobTokens, budget: $proactiveBudget, clock: $memberClock, fetch: static function (string $url) use ($jobWatchHttp, $jobWatchText): string {
    $request = new \Amp\Http\Client\Request($url);
    $request->setTransferTimeout(30);
    $request->setBodySizeLimit(2_000_000);
    $response = $jobWatchHttp->request($request);
    $body = $response->getBody()->buffer(limit: 2_000_000);
    if ($response->getStatus() >= 400) {
        throw new \RuntimeException('HTTP ' . $response->getStatus());
    }
    return $jobWatchText->extract($body, $response->getHeader('content-type') ?? '', $url)[1];
});
$scheduler->useSkills($skillLibrary);
// spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов — a job marked cheap runs on the model of the cheap role
$scheduler->useModels(static fn(string $role): string => (string) $modelRoles->model($role));
// spec: brief/members.md#контекст-по-месту-и-аудитории — the memory core only for a job that reports to its owner's private chat
$scheduler->useCore(static function (Member $sender, \OpenCCK\Domain\Job\Job $job) use ($runQueue, $members): string {
    $private = $job->threadId === '' && $members->externalId($sender->id, $job->messenger) === $job->chatId;
    return $private ? $runQueue->coreOf($sender) : '';
});
// spec: brief/memory.md#файл-памяти-места — a job of a project gets the project's MEMORY.md
if ($contextMemory !== null) {
    $scheduler->usePlaceMemory(static function (Member $sender, string $messenger, string $chat) use ($contextMemory, $memorySettings): array {
        $place = $contextMemory->shared($sender, $messenger, $chat, '', false);
        if ($place === null || $place->kind !== \OpenCCK\App\Agent\MemoryFileHolder::PROJECT) {
            return ['', ''];
        }
        return \OpenCCK\App\Agent\RunQueue::memoryBlocks(\OpenCCK\App\Agent\MemoryFile::parse($contextMemory->read($place)), $memorySettings->fileLimit, 'place');
    });
}
// spec: brief/scheduler.md#задания-проекта — a job of a project runs in the name of the project's owner and reports to them
$personalPlace = new \OpenCCK\App\Service\PersonalPlace($messenger, $members, $homeMessenger, $logger);
$scheduler->useHomeMessenger($homeMessenger);
$scheduler->useProjects($projectRepository);
// spec: brief/servers.md#команда-секрета-по-контексту — a missing secret is named with the command of the run's context
\OpenCCK\App\Service\SecretCommand::useProjects(static fn(int $id): ?string => $projectRepository->find($id)?->name);
$scheduler->useInbox(static fn(Member $to, string $text): bool => $personalPlace->tell($to, $text));
$jobText = new ContentScreen(static fn(string $text): bool => SecretMasker::mask($text) !== $text);
$jobCreate = new JobCreateTool($jobRepository, $conversations, $scheduler, $jobText, $runs, $projectRepository);
// spec: brief/members.md#политика-проекта — the tools of projects come by a level; a personal job needs one's own right
$jobCreate->usePolicies($policies);
$tools->register($jobCreate);
$jobManage = new JobManageTool($jobRepository, $scheduler, $projectRepository, $jobText, $runs, static function (int $jobId) use ($approvals): void {
    $approvals->forgetArea('job:' . $jobId);
});
// spec: brief/scheduler.md#место-итога-задания — a job reports where its setter chose
$jobManage->usePlaces($conversations, $members, $connectedMessengers);
$tools->register($jobManage);
// spec: brief/scheduler.md#вопрос-задания — a job asks a person in the place of its report, the conversation there answers
$jobQuestions = new \OpenCCK\App\Job\JobQuestions(new \OpenCCK\Infrastructure\Repository\PostgresJobQuestionRepository($db), $jobRepository, $scheduler, $messenger, $logger, $projectRepository);
$scheduler->useQuestions($jobQuestions);
$jobManage->useQuestions($jobQuestions);
$tools->register(new \OpenCCK\App\Agent\Tool\Projects\JobQuestionTool($jobQuestions, $jobRepository, $conversations, $sandbox, $browserTool));
// spec: brief/scheduler.md#завершение-задания-из-запуска — a run ends its own job, the person is told
$tools->register(new \OpenCCK\App\Agent\Tool\Projects\JobFinishTool($scheduler, $conversations));
// spec: brief/internet.md#вкладки-браузера — the tabs a question handed go to the conversation of its place and back
if ($browserTool !== null && $browserClient !== null) {
    $browserTool->useHanded(static fn(Member $member, string $chat, string $thread): array => $jobQuestions->handed($member, $chat, $thread));
    $jobQuestions->useRelease(static fn(string $profile, string $holder, array $tabs) => \OpenCCK\App\Agent\Tool\Web\BrowserTool::release($browserClient, $profile, $holder, $tabs));
}
// spec: brief/scheduler.md#журнал-запусков-заданий — each run kept with its outcome and tokens; a job takes the last
//       results of the jobs it names; a run of a job of a project searches the runs of the project's jobs
$jobRuns = new \OpenCCK\Infrastructure\Repository\PostgresJobRunRepository($db);
$scheduler->useRunLog($jobRuns, 90);
$jobCreate->useRunLog($jobRuns);
$jobManage->useRunLog($jobRuns);
$audience->useJobs(static function (int $jobId) use ($jobRepository): array {
    $job = $jobRepository->find($jobId);
    if ($job === null || $job->projectId === null) {
        return [];
    }
    return array_map(static fn(\OpenCCK\Domain\Job\Job $j): int => $j->id, $jobRepository->ofProjects([$job->projectId]));
});
$runQueue->useJobQuestions(static fn(Member $member, string $chat, string $thread): string => $jobQuestions->block($member, $chat, $thread));
// spec: brief/scheduler.md#разрешения-задания — a job run is not asked by a card: what it lacked is one list after the run
$runScopes = new \OpenCCK\App\Job\JobScopes($conversations, $projectRepository);
$loop->useScopes($runScopes);
// spec: brief/agent-loop.md#все-в-проекте
$approvals->useScopes($runScopes, static fn(int $id): string => $projectRepository->find($id)->name ?? '#' . $id);
// spec: brief/scheduler.md#проверка-перед-запуском-и-лимит-задания — a check in the sandbox before the model
if ($sandbox !== null) {
    $scheduler->useCheck(new \OpenCCK\App\Job\JobCheck($sandbox, $tools, $approvalStore));
}
$scheduler->useNeeds(static function (\OpenCCK\Domain\Job\Job $job) use ($approvals): void {
    $approvals->afterRun($job->status === \OpenCCK\Domain\Job\Job::DONE, 'job:' . $job->id, sprintf('#%d «%s»', $job->id, $job->title));
});
// spec: brief/scheduler.md#инициатива-агента — the agent's own initiative on the schedule of INITIATIVE_SCHEDULE
if (!(new \OpenCCK\App\Job\Initiative($jobRepository, $agentOwnerZone))->sync($configAgentOwner, $homeMessenger, $agentOwnerDirectory->chatId(), \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'INITIATIVE_SCHEDULE') ?? '')) {
    $logger->warning('INITIATIVE_SCHEDULE is not a schedule (daily:HH:MM, every:<minutes>, weekly:...)');
}

// spec: brief/memory.md#проекты-и-отношение-участника-к-проекту
$projectContext = new ProjectContext($projectRepository);
$projectContext->usePrefs($projectPrefs);
// spec: brief/scheduler.md#задания-проекта — a project shows its jobs: the agent changes the one that is there
$projectContext->useJobs(static fn(int $projectId): array => array_map(static fn(\OpenCCK\Domain\Job\Job $job): string => JobManageTool::line($job, $scheduler), $jobRepository->ofProjects([$projectId])));
$runQueue->useProjects($projectContext);
// what a run of a job sends "here" goes where its report goes
$recipients->useHome(static fn(\OpenCCK\Domain\Agent\ConversationMeta $meta): ?array => $meta->messenger === Scheduler::MESSENGER ? $scheduler->homeOf($meta->chatId) : null);
// spec: brief/self-improvement.md#самоулучшение — the agent proposes, the owner accepts; notes come into new prompts
$improvementRepository = new \OpenCCK\Infrastructure\Repository\PostgresImprovementRepository($db);
$evalScores = new \OpenCCK\Infrastructure\Repository\PostgresEvalScoreRepository($db);
$promptNotes = new \OpenCCK\App\Improve\PromptNotes($improvementRepository);
$runQueue->useNotes($promptNotes);
$traceReview = new \OpenCCK\App\Agent\Tool\Self\TraceReviewTool(new \OpenCCK\Infrastructure\Repository\PostgresTraceReviewRepository($db));
// spec: brief/channels.md#slack-ответ-статус-и-стрим — the 👍/👎 under the answers
$runFeedbackStore = new \OpenCCK\Infrastructure\Repository\PostgresRunFeedbackRepository($db);
$traceReview->useFeedback($runFeedbackStore);
// spec: brief/skills-mcp.md#учёт-использования-журнал-правок-и-обновление-скиллов — the review names the skills nobody opened for a month
$traceReview->useSkills($skillLibrary);
$tools->register($traceReview);
$tools->register(new ProjectTool($projectRepository, $conversations, $projectContext));
$groupRepository = new \OpenCCK\Infrastructure\Repository\PostgresGroupRepository($db);
$forumTopics = new \OpenCCK\App\Service\ForumTopics($messenger, $groupRepository, $projectRepository, $logger);
// spec: brief/members.md#доступ-к-проектам-и-передача — a project passes to another member with their consent: the
//       taker is told in their private place, the folder of the project follows it into the taker's sandbox
$projectFolders = $sandbox === null ? null : new \OpenCCK\App\Service\ProjectFolders($sandbox, static function (int $id) use ($members, $policies): ?\OpenCCK\Domain\Agent\SandboxLimits {
    $member = $members->find($id);
    return $member === null ? null : $policies->forMember($member)->sandbox;
});
$projectTransfers = new \OpenCCK\App\Service\ProjectTransfers(
    $projectRepository,
    $members,
    $projectFolders === null ? null : $projectFolders->move(...),
    static function (Member $to, string $text, array $buttons) use ($personalPlace): void {
        $personalPlace->tell($to, $text, $buttons);
    },
    $messenger,
    $logger,
);
$projectLinks = new \OpenCCK\Infrastructure\Repository\PostgresProjectLinkRepository($db);
// spec: brief/network.md#слежение-за-проектом — an agent of the network enters a project, listens to it, leaves it
$projectWatch = new \OpenCCK\App\Peer\ProjectWatch($projectRepository, $projectLinks);
$projectEditTool = new ProjectEditTool($projectRepository, $conversations, $forumTopics, $members, $projectTransfers);
$projectEditTool->useLimitsInForce($limitsInForce);
$projectEditTool->useProjectWatch($projectWatch);
// spec: brief/skills-mcp.md#подстановка-секретов — the agent opens a wider layer of secrets to a project, with the owner's card
$projectEditTool->useInheritance($secretInheritance, static fn(): ?int => $members->agentOwner()?->id);
// spec: brief/members.md#удаление-проекта — a deleted project leaves no folder and no running MCP entries
$projectEditTool->useRemoval(
    $projectFolders,
    static fn(): ?int => $members->agentOwner()?->id,
    static function (int $projectId) use ($mcpServers, $mcpManager): void {
        foreach ($mcpServers->inContext(\OpenCCK\Domain\Agent\WorkContext::project($projectId)) as $server) {
            $mcpManager->remove($server->context, $server->name);
        }
    },
    static function (int $projectId, int $except) use ($runQueue, $conversations, $projectRepository, $jobRepository): bool {
        foreach ($runQueue->busyConversations() as $id) {
            $meta = $id === $except ? null : $conversations->meta($id);
            if ($meta === null) {
                continue;
            }
            $job = \OpenCCK\App\Job\Scheduler::jobOf($meta);
            $at = $job === null ? $projectRepository->active($meta->messenger, $meta->chatId, $meta->threadId)?->id : $jobRepository->find($job)?->projectId;
            if ($at === $projectId || $meta->context === \OpenCCK\Domain\Agent\WorkContext::project($projectId)) {
                return true;
            }
        }
        return false;
    },
);
$tools->register($projectEditTool);
// spec: brief/members.md#политика-проекта — a run in a project works with the project's rights, never above its owner's
$projectPolicyStore = new \OpenCCK\Infrastructure\Repository\PostgresProjectPolicyRepository($db);
$projectPolicy = new \OpenCCK\App\Service\ProjectPolicy(
    $projectPolicyStore,
    $projectRepository,
    $members,
    $policies,
    static fn(\OpenCCK\Domain\Agent\MemberPolicy $policy): array => $tools->names($policy),
    $logger,
    $personalPlace,
);
$projectEditTool->useRights($projectPolicy);
$projectEditTool->usePrefs($projectPrefs, $scheduler->rescheduleProject(...));
// spec: brief/memory.md#сон-проекта — the owner of a project turns its sleep on and off
$projectEditTool->useSleep($projectSleep);
// spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия — the owner of a project sets the limits of its context
$projectEditTool->useLimits($contextLimitRepository);
$runQueue->useProjectPolicy($projectPolicy);
// spec: brief/network.md#участник-просит-инструмент — a tool asked for in a project goes to the project's rights
$requestTool->useProjects($projectPolicy, $projectRepository);
// spec: brief/agent-loop.md#папка-контекста — a project works in its folder by its own user
$backgroundCommands = null;
$sandboxHolders = new \OpenCCK\App\Service\SandboxHolders(static fn(): ?int => $agentOwnerDirectory->member()?->id);
$runQueue->useSandboxHolders($sandboxHolders);
$scheduler->useSandboxHolders($sandboxHolders);
// spec: brief/agent-loop.md#службы-песочницы — the daemons of the contexts: records of the application, kept running by
//       its tick against what the sandbox runs
$daemonSupervisor = null;
$daemonRepository = null;
$daemonEndpoint = null;
$daemonCommands = null;
if ($sandbox instanceof \OpenCCK\App\Agent\Sandbox\RunsDaemons) {
    // spec: brief/client-app.md#события-панелей — each change of a daemon is told to the panels of its context
    $daemonRepository = new \OpenCCK\App\Daemon\WatchedDaemons(new \OpenCCK\Infrastructure\Repository\PostgresDaemonRepository($db));
    $daemonEnv = static fn(string $key, int $default): int => max(1, (int) (\OpenCCK\Infrastructure\Config\Env::raw($_ENV, $key) ?? (string) $default));
    $daemonOwner = static function (string $context) use ($projectRepository, $agentOwnerDirectory, $members): ?\OpenCCK\Domain\Entity\Member {
        if (preg_match('/^member:(\d+)$/D', $context, $m) === 1) {
            return $members->find((int) $m[1]);
        }
        if (preg_match('/^project:(\d+)$/D', $context, $m) === 1) {
            $project = $projectRepository->find((int) $m[1]);
            $contextOwner = $project->ownerId ?? $agentOwnerDirectory->member()?->id;
            return $contextOwner === null ? null : $members->find($contextOwner);
        }
        return $agentOwnerDirectory->member();
    };
    $daemonSupervisor = new \OpenCCK\App\Daemon\DaemonSupervisor(
        $daemonRepository,
        $sandbox,
        static function (string $context) use ($projectRepository, $sandboxHolders): ?int {
            if (preg_match('/^member:(\d+)$/D', $context, $m) === 1) {
                return (int) $m[1];
            }
            if (preg_match('/^project:(\d+)$/D', $context, $m) === 1) {
                $project = $projectRepository->find((int) $m[1]);
                return $project === null ? null : $sandboxHolders->forProject($project);
            }
            return $context === \OpenCCK\Domain\Agent\WorkContext::GLOBAL ? 0 : null;
        },
        static function (string $context) use ($daemonOwner, $policies): ?\OpenCCK\Domain\Agent\SandboxLimits {
            $contextOwner = $daemonOwner($context);
            return $contextOwner === null ? null : $policies->forMember($contextOwner)->sandbox;
        },
        static fn(string $name, string $context): ?string => $mcpSecrets->value($name, $context),
        static function (\OpenCCK\Domain\Daemon\Daemon $daemon, string $text) use ($daemonOwner, $members, $personalPlace): void {
            $told = [];
            foreach ([$daemon->createdBy === null ? null : $members->find($daemon->createdBy), $daemonOwner($daemon->context)] as $recipient) {
                if ($recipient !== null && !isset($told[$recipient->id])) {
                    $told[$recipient->id] = true;
                    $personalPlace->tell($recipient, $text);
                }
            }
        },
        static fn(): array => [
            'perContext' => $daemonEnv('DAEMONS_PER_CONTEXT', 4),
            'total' => $daemonEnv('DAEMONS_TOTAL', 16),
            'memoryBytes' => $daemonEnv('DAEMON_MEMORY_MB', 512) * 1024 * 1024,
            'logBytes' => $daemonEnv('DAEMON_LOG_KB', 1024) * 1024,
            'failures' => $daemonEnv('DAEMON_FAILURES', 3),
        ],
        $logger,
    );
    // spec: brief/members.md#удаление-проекта — the holder of a daemon is found by its project: the daemons go while it is still there
    $projectEditTool->useStop(static function (int $projectId) use ($daemonSupervisor, $daemonRepository): void {
        \Amp\Future\awaitAll(array_map(static fn(\OpenCCK\Domain\Daemon\Daemon $daemon): \Amp\Future => \Amp\async($daemonSupervisor->remove(...), $daemon), $daemonRepository->list(\OpenCCK\Domain\Agent\WorkContext::project($projectId))));
    });
    // spec: brief/agent-loop.md#фоновые-команды — a command at the term of its call goes on, its end gives the agent a turn
    $backgroundCommands = new \OpenCCK\App\Agent\Sandbox\BackgroundCommands(
        $sandbox,
        new \OpenCCK\Infrastructure\Repository\PostgresBackgroundCommandRepository($db),
        $runs,
        $transcript,
        $conversations,
        $members,
        $logger,
        $resultStore,
        static function (string $context, Member $member) use ($projectRepository): bool {
            if (preg_match('/^project:(\d+)$/D', $context, $m) !== 1) {
                return $context !== \OpenCCK\Domain\Agent\WorkContext::GLOBAL || $member->isAgentOwner();
            }
            $project = $projectRepository->find((int) $m[1]);
            return $project !== null && $project->levelOf($member, $projectRepository->memberLevel($project->id, $member->id)) !== null;
        },
    );
    $runQueue->useCommands($backgroundCommands);
    $loop->useTurns($backgroundCommands->turnComes(...));
    $runCommandTool?->useBackground($backgroundCommands);
    $tools->register(new \OpenCCK\App\Agent\Tool\Sandbox\BackgroundCommandTool($backgroundCommands, $projectRepository));
    $tools->register(new \OpenCCK\App\Agent\Tool\Sandbox\DaemonTool($daemonRepository, $daemonSupervisor, $projectRepository, $runs));
    if ($repoFolders !== null) {
        $daemonSupervisor->useFolders($repoFolders);
    }
    // spec: brief/agent-loop.md#точка-входа-служб — what a daemon asks the application at its socket of the executor
    $daemonPlace = static function (string $context) use ($projectRepository, $daemonOwner, $members, $homeMessenger): ?array {
        if (preg_match('/^project:(\d+)$/D', $context, $m) === 1) {
            $topic = $projectRepository->topicsOf((int) $m[1])[0] ?? $projectRepository->placesOf((int) $m[1])[0] ?? null;
            if ($topic !== null) {
                return ['chatId' => $topic['chatId'], 'threadId' => $topic['threadId'] === '' ? null : $topic['threadId']];
            }
        }
        $contextOwner = $daemonOwner($context);
        $chat = $contextOwner === null ? null : (\OpenCCK\App\Service\HomeMessenger::personChat($members, $contextOwner->id, $homeMessenger)[1] ?? null);
        return $chat === null ? null : ['chatId' => $chat, 'threadId' => null];
    };
    $daemonEndpoint = new \OpenCCK\App\Daemon\DaemonEndpoint(
        $sandbox,
        $daemonRepository,
        new \OpenCCK\Infrastructure\Repository\PostgresDaemonQuestionRepository($db),
        $messenger,
        $approvalStore,
        static function (int $holder, string $name) use ($daemonRepository, $sandboxHolders, $projectRepository): ?\OpenCCK\Domain\Daemon\Daemon {
            foreach ($daemonRepository->list(null) as $daemon) {
                if ($daemon->name !== $name) {
                    continue;
                }
                $at = match (true) {
                    preg_match('/^member:(\d+)$/D', $daemon->context, $m) === 1 => (int) $m[1],
                    preg_match('/^project:(\d+)$/D', $daemon->context, $m) === 1 => ($p = $projectRepository->find((int) $m[1])) === null ? null : $sandboxHolders->forProject($p),
                    default => 0,
                };
                if ($at === $holder) {
                    return $daemon;
                }
            }
            return null;
        },
        $daemonOwner,
        $daemonPlace,
        static fn(string $context, \OpenCCK\Domain\Entity\Member $contextOwner): \OpenCCK\Domain\Agent\MemberPolicy => $policies->forMember($contextOwner)->withMcpContext($context, true),
        $daemonSupervisor->checked(...),
        static function (string $scope, string $title) use ($approvals): void {
            $approvals->afterRun(false, $scope, $title);
        },
        static function (string $prompt, int $maxTokens) use ($llm, $modelRoles): array {
            $response = $llm->complete(new \Mercurius\Llm\ChatRequest((string) $modelRoles->model(\OpenCCK\Domain\Agent\ModelRole::CHEAP), [\Mercurius\Llm\Message::user($prompt)], [], $maxTokens));
            return ['text' => $response->text, 'tokens' => $response->usage->inputTokens + $response->usage->outputTokens];
        },
        static fn(): array => ['callsPerMinute' => $daemonEnv('DAEMON_CALLS_PER_MINUTE', 60), 'tokensPerDay' => $daemonEnv('DAEMON_MODEL_TOKENS_DAY', 200000)],
        static function (string $context, \OpenCCK\Domain\Entity\Member $member) use ($projectRepository): bool {
            if ($member->isAgentOwner() || $context === \OpenCCK\Domain\Agent\WorkContext::member($member->id)) {
                return true;
            }
            if (preg_match('/^project:(\d+)$/D', $context, $m) !== 1) {
                return false;
            }
            $project = $projectRepository->find((int) $m[1]);
            return $project?->levelOf($member, $projectRepository->memberLevel($project->id, $member->id))?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true;
        },
        $logger,
        $browserTool,
        static function (\OpenCCK\Domain\Daemon\Daemon $daemon) use ($conversations, $projectRepository, $daemonOwner): int {
            $contextOwner = $daemonOwner($daemon->context);
            $conversation = $conversations->openConversation($contextOwner->id ?? 0, 'daemon', 'daemon-' . $daemon->id);
            if (preg_match('/^project:(\d+)$/D', $daemon->context, $m) === 1) {
                // the tabs and profile of a daemon of a project are the project's, as in a chat of it
                $projectRepository->activate('daemon', 'daemon-' . $daemon->id, (int) $m[1]);
            }
            return $conversation;
        },
    );
    \Revolt\EventLoop::defer(static function () use ($daemonEndpoint): void {
        \Amp\async($daemonEndpoint->run(...))->ignore();
    });

    // after a restart of the application or of the sandbox the daemons with autostart come up on the first tick
    \Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(20, static function () use ($daemonSupervisor): void {
        \Amp\async($daemonSupervisor->tick(...))->ignore();
    }));
}
// spec: brief/members.md#контекст-беседы-в-личном-чате — a private conversation works in its own, the shared or a project's context
$conversationPlaces = new \OpenCCK\App\Service\ConversationContexts($conversations, $projectRepository);
$runQueue->useConversationPlaces($conversationPlaces);
// spec: brief/models.md#усилие-мышления — a run answers in the role its conversation was opened in
$runQueue->useRunRoles(static fn(int $conversation): ?string => $routingDecisions->openingRoles([$conversation])[$conversation] ?? null);
// spec: brief/models.md#усилие-мышления — /effort, the effort action of conversation_context and self_info
$effortCommands = new \OpenCCK\App\Service\EffortCommands($reasoningEfforts, $reasoningEffortStore, $conversationPlaces);
$tools->register(new \OpenCCK\App\Agent\Tool\Self\ConversationContextTool($conversationPlaces, $conversations, $effortCommands));
// spec: brief/models.md#команды-model-и-effort — the model and the effort of the chat in words
$tools->register(new \OpenCCK\App\Agent\Tool\Self\ChatModelTool($chatChoices, $conversations));
$scheduler->useProjectPolicy($projectPolicy);
$projectTransfers->usePolicies($projectPolicy);
$policies->onChange($projectPolicy->reconcileAll(...));
$roleCatalog->onChange($policies->changed(...));
// the owner's limits come from the environment: a change there reaches the projects at the start
$projectPolicy->reconcileAll();
$tools->register(new \OpenCCK\App\Agent\Tool\Messaging\ForumTopicTool($messenger, $conversations));
$publicChannelRepository = new \OpenCCK\Infrastructure\Repository\PostgresPublicChannelRepository($db);
$publicChannelRegistry = new \OpenCCK\App\Service\PublicChannelRegistry($publicChannelRepository, $messenger, $agentOwnerDirectory, $logger);
$tools->register(new \OpenCCK\App\Agent\Tool\Messaging\PublicChannelPostTool($messenger, $publicChannelRepository, $sandbox));
$runQueue->useChatlessRuns($scheduler);
