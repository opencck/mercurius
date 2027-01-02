<?php

declare(strict_types=1);

/**
 * Subagents and background delegation, the run scheduler, the memory and its nightly consolidation.
 *
 * A part of the start of the agent: bootstrap/index.php includes the parts in order, in one scope. A part reads what the parts
 * before it made and leaves what it makes to the parts after it.
 */

use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\ConversationAudience;
use OpenCCK\App\Agent\Delegation\BackgroundDelegations;
use OpenCCK\App\Agent\Delegation\DelegateTaskTool;
use OpenCCK\App\Agent\Delegation\SubagentReportTool;
use OpenCCK\App\Agent\Delegation\SubagentRunner;
use OpenCCK\App\Agent\MemoryCards;
use OpenCCK\App\Agent\Model\ModelSelector;
use OpenCCK\App\Agent\RunQueue;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Infrastructure\Repository\PostgresDelegationRepository;
use OpenCCK\Infrastructure\Repository\PostgresExperienceRepository;
use OpenCCK\Infrastructure\Repository\PostgresModelReliabilityRepository;
use OpenCCK\Infrastructure\Repository\PostgresProjectRepository;
use Mercurius\Memory\App\Consolidation;
use Mercurius\Memory\App\MemoryContext;
use Mercurius\Memory\App\MemoryProposals;
use Mercurius\Memory\App\Recall;
use Mercurius\Memory\Domain\ContentScreen;
use Mercurius\Memory\Domain\Fact;
use Mercurius\Memory\Domain\TextAnalyzer;
use Mercurius\Memory\Infrastructure\PostgresConsolidationJournal;
use Mercurius\Memory\Infrastructure\PostgresMemoryStore;

/**
 * Made by the parts before this one:
 *
 * @var OpenCCK\Infrastructure\Config\AgentSettings $agentSettings
 * @var string $homeMessenger
 * @var OpenCCK\App\Agent\ApprovalService $approvals
 * @var Mercurius\Messenger\RoutingMessenger $messenger
 * @var OpenCCK\Infrastructure\Repository\PostgresConversationRepository $conversations
 * @var Amp\Postgres\PostgresConnectionPool $db
 * @var OpenCCK\Infrastructure\Repository\PostgresAnswerDeliveryRepository $deliveryRepository
 * @var OpenCCK\App\Agent\Model\CallCost $callCost
 * @var OpenCCK\Infrastructure\Repository\PostgresLlmCallRepository $llmCalls
 * @var OpenCCK\Infrastructure\Llm\ProviderRouter $llm
 * @var OpenCCK\Infrastructure\Config\LlmSettings $llmSettings
 * @var Monolog\Logger $logger
 * @var OpenCCK\App\Agent\AgentLoop $loop
 * @var OpenCCK\Infrastructure\Config\MemorySettings $memorySettings
 * @var OpenCCK\Infrastructure\Repository\PostgresModelCatalogRepository $modelCatalog
 * @var OpenCCK\App\Agent\Model\ModelRoles $modelRoles
 * @var OpenCCK\App\Agent\Model\ChatModels $chatModels
 * @var OpenCCK\App\Service\ChatChoices $chatChoices
 * @var OpenCCK\App\Agent\Model\ModelRouter $modelRouter
 * @var OpenCCK\App\Settings\SettingsService $settingsService
 * @var OpenCCK\App\Service\AgentOwnerDirectory $agentOwnerDirectory
 * @var OpenCCK\App\Service\PolicyService $policies
 * @var OpenCCK\Infrastructure\Repository\PostgresMemberRepository $members
 * @var OpenCCK\Infrastructure\Repository\PostgresRoutingDecisionRepository $routingDecisions
 * @var OpenCCK\Infrastructure\Repository\PostgresRunMessageRepository $runMessages
 * @var OpenCCK\Infrastructure\Repository\PostgresRunRepository $runs
 * @var OpenCCK\Infrastructure\Sandbox\HttpSandboxClient|null $sandbox
 * @var OpenCCK\Infrastructure\Config\TelegramSettings $telegram
 * @var OpenCCK\App\Agent\Tool\ToolRegistry $tools
 * @var OpenCCK\App\Agent\Trace\Tracer $tracer
 * @var OpenCCK\Infrastructure\Repository\PostgresTraceRepository $traces
 * @var OpenCCK\Infrastructure\Repository\PostgresTranscriptRepository $transcript
 */

// Delegation: subagents run through the same loop, so the tool is registered once the loop exists.
$subagents = new SubagentRunner($loop, $runs, $transcript, $conversations, $tools, $modelRoles, $agentSettings->subagentMaxTurns, $agentSettings->subagentTokenBudget, $logger, new ModelSelector($modelCatalog, $modelRoles, $routingDecisions, $logger, new PostgresModelReliabilityRepository($db)), $agentSettings->maxSubagentsPerRun);
// spec: brief/orchestration.md#белый-список-инструментов-субагента — a subagent gets only tools of the white list
$subagents->allowOnly(explode(',', \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'AGENT_SUBAGENT_TOOLS') ?? implode(',', SubagentRunner::ALLOWED)));
// spec: brief/client-app.md#события-панелей — each change of a delegation is told to the panels of subagents
$delegationRepository = new \OpenCCK\App\Agent\Delegation\WatchedDelegations(new PostgresDelegationRepository($db));
$background = new BackgroundDelegations($subagents, $delegationRepository, $runs, $members, $policies, $logger);
$delegateTask = new DelegateTaskTool($subagents, $background);
// spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов — a job run waits for its subagents: a late report has nobody to reach
$delegateTask->foregroundIn(static fn(int $conversationId): bool => $conversations->meta($conversationId)?->messenger === \OpenCCK\App\Job\Scheduler::MESSENGER);
$tools->register($delegateTask);
$tools->register(new SubagentReportTool($runs, $transcript));
$runQueue = new RunQueue(
    $loop,
    $runs,
    $transcript,
    $conversations,
    $members,
    $policies,
    $messenger,
    $llmSettings->model,
    $logger,
    router: $modelRouter,
    events: $tracer,
    // spec: brief/models.md#google-по-подписке — the providers of the roles hold the subscriptions: with the providers of
    //      the keys only, a conversation on a model of a subscription went to the default model at every run
    providers: $modelRoles->known(...),
    runMessages: $runMessages,
    answers: $deliveryRepository,
);
$runQueue->useApprovals($approvals);
// spec: brief/agent-loop.md#объявления-изменений
$runQueue->useChanges(new \OpenCCK\App\Agent\ChangeNotices(new \OpenCCK\Infrastructure\Repository\PostgresChangeNoticeRepository($db)));
// spec: brief/agent-loop.md#вопрос-с-вариантами — a question with options the run waits on, briefly; presses go by the prefix cq
// the wait stays inside the time of a tool call: what is left of it closes the question
$questionSeconds = max(10, min($agentSettings->questionTimeout, $agentSettings->toolTimeout - 20));
$choiceQuestions = new \OpenCCK\App\Agent\ChoiceQuestions($messenger, $members, (float) $questionSeconds);
$runQueue->useQuestions($choiceQuestions);
$tools->register(new \OpenCCK\App\Agent\Tool\Messaging\AskChoiceTool($choiceQuestions, $conversations, ['telegram', 'slack', \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME], $questionSeconds));
$runQueue->useBackground($background);
// spec: brief/models.md#беседа-после-смены-списков — an open conversation leaves a model the owner took off the lists
$runQueue->useModelLists(static function (string $model) use ($modelRoles): bool {
    try {
        return $modelRoles->allowedText(\OpenCCK\Domain\Agent\ModelRef::parse($model));
    } catch (\InvalidArgumentException) {
        return true;
    }
});
// spec: brief/models.md#модель-чата — the model chosen for a chat leads its conversations
$runQueue->useChatModel($chatModels->choice(...));
// spec: brief/models.md#переход-при-сбое-сети — a chat with a chosen model is answered by it only
$loop->useChosenModel($chatModels->chosen(...));
// spec: brief/models.md#усилие-чата — and the effort chosen for it is the effort of their runs
$runQueue->useChatEffort($chatChoices->effort(...));
$memoryStore = new PostgresMemoryStore($db);
// spec: brief/memory.md#журнал-выдачи-причины-и-срок — the journal of recall keeps 30 days, a line with an outcome 90
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(86400, static function () use ($memoryStore, $logger): void {
    try {
        $removed = $memoryStore->prune(30, 90);
        if ($removed > 0) {
            $logger->info('The journal of recall pruned', ['lines' => $removed]);
        }
    } catch (Throwable $e) {
        $logger->warning('The journal of recall was not pruned', ['error' => $e::class]);
    }
}));
$textAnalyzer = new TextAnalyzer();
// spec: brief/memory.md#словари — the owner's table of words that mean one thing, before facts are keyed again
$memoryAliases = new \Mercurius\Memory\App\WordAliases(
    new \Mercurius\Memory\Infrastructure\PostgresWordAliasStore($db),
    $textAnalyzer,
    $memoryStore,
    new ContentScreen(static fn(string $text): bool => SecretMasker::mask($text) !== $text),
);
try {
    $memoryAliases->load();
} catch (Throwable $e) {
    $logger->warning('Memory aliases were not read', ['error' => $e::class]);
}
// spec: brief/memory.md#как-сделано-области-и-факты — a fact the screen of today refuses is not given
$recall = new Recall($memoryStore, $textAnalyzer, null, $memorySettings->hrrWeight, new ContentScreen(static fn(string $text): bool => SecretMasker::mask($text) !== $text));
try {
    // Facts written before vectors existed get one; a handful, at start.
    $encoded = $memoryStore->encodeMissing(1000);
    if ($encoded > 0) {
        $logger->info('Memory vectors encoded', ['facts' => $encoded]);
    }
} catch (Throwable $e) {
    $logger->warning('Memory vectors were not encoded', ['error' => $e::class]);
}
// spec: brief/memory.md#ключи-и-однокоренные — facts written before a new rule of the analyzer get its keys; in the background
\Amp\async(static function () use ($memoryStore, $textAnalyzer, $logger): void {
    try {
        $rekeyed = $memoryStore->rekey($textAnalyzer->keys(...));
        if ($rekeyed > 0) {
            $logger->info('Memory facts keyed again', ['facts' => $rekeyed]);
        }
    } catch (Throwable $e) {
        $logger->warning('Memory facts were not keyed again', ['error' => $e::class]);
    }
})->ignore();
$projectRepository = new PostgresProjectRepository($db);
// spec: brief/memory.md#проекты-и-отношение-участника-к-проекту — the facts of the active project of a chat, for
// those who may see the project
$audience = new ConversationAudience($conversations, $agentOwnerDirectory->formerAgentOwners(...), static function (\OpenCCK\Domain\Entity\Member $member, string $messenger, string $chatId, string $threadId) use ($projectRepository): ?int {
    if (!$member->role->may(\OpenCCK\Domain\Entity\Permission::Projects)) {
        return null;
    }
    $project = $projectRepository->active($messenger, $chatId, $threadId);
    return $project !== null && $project->visibleTo($member) ? $project->id : null;
});
$memoryContext = new MemoryContext($memoryStore, $recall);
$runQueue->useMemory($memoryContext, $audience);
// spec: brief/agent-loop.md#список-дел-беседы — the plan of a conversation for multistep work, kept by the package todo
$todoStore = new \Mercurius\Todo\Infrastructure\PostgresTodoStore($db);
$conversationPlan = new \OpenCCK\App\Agent\ConversationTodoList($todoStore, $logger);
$tools->register(new \OpenCCK\App\Agent\Tool\Todo\TodoListTool($todoStore));
$runQueue->usePlan($conversationPlan);
$loop->usePlan($conversationPlan);
// spec: brief/orchestration.md#этапы-и-план — a part named after a plan item moves it
$subagents->usePlans($todoStore);
// spec: brief/agent-loop.md#напоминание-о-списке-дел
$loop->useTodoReminders(new \OpenCCK\App\Agent\TodoReminders($todoStore, $logger));
// spec: brief/memory.md#файл-памяти-места — MEMORY.md at the root of the folder of the context: the member's own in their
// private chat, the project's or the place's for everyone there; no sandbox — no file
$contextMemory = null;
if ($sandbox !== null) {
    $contextMemory = new \OpenCCK\App\Agent\ContextMemory(
        $sandbox,
        static function (int $memberId) use ($members, $policies): ?\OpenCCK\Domain\Agent\SandboxLimits {
            $member = $members->find($memberId);
            return $member === null ? null : $policies->forMember($member)->sandbox;
        },
        $projectRepository,
        static fn(): ?int => $agentOwnerDirectory->member()?->id,
    );
    $runQueue->useMemoryFile(static function (\OpenCCK\Domain\Entity\Member $member) use ($contextMemory): string {
        $place = $contextMemory->personal($member);
        return $place === null ? '' : $contextMemory->read($place);
    }, $memorySettings->fileLimit);
    $runQueue->usePlaceMemory(static function (\OpenCCK\Domain\Entity\Member $member, string $messenger, string $chatId, string $threadId, bool $private) use ($contextMemory): string {
        $place = $contextMemory->shared($member, $messenger, $chatId, $threadId, $private);
        return $place === null ? '' : $contextMemory->read($place);
    });
}
if (!$memorySettings->hasSecret()) {
    $logger->warning($telegram->enabled ? 'MEMORY_SECRET is not set: the key of forgotten texts comes from the bot token' : 'MEMORY_SECRET is not set: the key of forgotten texts comes from SECRETS_MASTER_KEY');
}
// spec: brief/memory.md#постоянное-разрешение — edits sleep made by itself: recorded, undoable, not a loss for the guard
$sleepEdits = new \Mercurius\Memory\Infrastructure\PostgresSleepEdits($db);
$memoryProposals = new MemoryProposals(
    $memoryStore,
    $textAnalyzer,
    new ContentScreen(static fn(string $text): bool => SecretMasker::mask($text) !== $text),
    // without Telegram the seed is the vault key; neither — the key of forgotten texts is weak, and the warning says so
    $memorySettings->key($telegram->enabled ? $telegram->token() : (\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'SECRETS_MASTER_KEY') ?? '')),
    // spec: brief/memory.md#запись-сведения-о-людях-и-забывание — «завтра» of a fact gets its date, by the owner's day
    static fn(): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone(\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'AGENT_OWNER_TIMEZONE') ?? '+03:00')),
    $sleepEdits,
);
$memoryCards = new MemoryCards($memoryProposals, $memoryStore, $messenger, $agentOwnerDirectory, $members, $logger);
$memoryProposals->onForget($memoryCards->forgotten(...));
// spec: brief/memory.md#чувствительные-сведения — the cheap model is asked when neither the words nor the caller tell
$memoryProposals->useSensitiveScreen(new \OpenCCK\App\Memory\LlmSensitiveScreen(
    new \OpenCCK\App\Agent\Model\RecordedLlm($llm, $llmCalls, $callCost, 'sensitive', $logger),
    static fn(): string => (string) $modelRoles->model(ModelRole::CHEAP),
    $logger,
));
// spec: brief/memory.md#участник-и-факты-о-себе — what a run that read outside data asks of memory goes to a card
$runIsClean = static fn(int $runId): bool => ($found = $runs->find($runId)) !== null && $found->outside === null;
$memoryCards->useClean($runIsClean);
// what waits for a person's own decision is not kept for long; every hour, since a day's timer may never come between restarts
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(3600, static function () use ($memoryProposals, $memoryCards, $logger): void {
    try {
        $memoryCards->expired($memoryProposals->expire(7));
    } catch (Throwable $e) {
        $logger->warning('Overdue cards of memory were not dropped', ['error' => $e::class]);
    }
}));
// spec: brief/memory.md#консолидация-dreaming — the card says on how many days the person said it, by their own messages
$corroboration = new \Mercurius\Memory\App\Corroboration($textAnalyzer, \OpenCCK\App\Agent\MemberWords::of(...));
$memoryCards->useCorroboration(static function (int $memberId, string $text) use ($corroboration, $transcript): int {
    $zone = new DateTimeZone(\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'AGENT_OWNER_TIMEZONE') ?? '+03:00');
    $since = time() - \Mercurius\Memory\App\Corroboration::WINDOW_DAYS * 86400;
    return $corroboration->days($text, $transcript->spokenBy($memberId, $since, \Mercurius\Memory\App\Corroboration::LINES), $zone);
});
// spec: brief/memory.md#факты — every N turns a cheap model proposes facts through the owner's card
$factNudgeTurns = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'MEMORY_NUDGE_TURNS');
$factNudge = new \OpenCCK\App\Agent\FactNudge(
    new \OpenCCK\App\Agent\Model\RecordedLlm($llm, $llmCalls, $callCost, 'facts', $logger),
    // the model of the role first, then the owner's list: the next one is asked when an answer is cut or is not the JSON asked
    static fn(): array => array_values(array_unique(array_map(strval(...), [$modelRoles->model(ModelRole::CHEAP), ...$modelRoles->listOf(ModelRole::CHEAP)]))),
    $transcript,
    $conversations,
    $memoryProposals,
    $memoryCards,
    $audience,
    $logger,
    is_numeric($factNudgeTurns) ? max(0, min(1000, (int) $factNudgeTurns)) : \OpenCCK\App\Agent\FactNudge::EVERY,
);
// spec: brief/memory.md#одно-знание--в-одно-место — a standing instruction goes to the rules of the file of its place, not into a fact
if ($contextMemory !== null) {
    $factNudge->useMemoryFiles($contextMemory);
}
$runQueue->useAfterRun($factNudge->afterRun(...));
// spec: brief/memory.md#сообщение-об-изменении-правил — a change of the rules of a MEMORY.md is told when the owner keeps it on
$rulesNotice = null;
if ($contextMemory !== null) {
    $rulesNotice = new \OpenCCK\App\Agent\MemoryRulesNotice(
        $contextMemory,
        new \OpenCCK\Infrastructure\Repository\PostgresMemoryRuleRepository($db),
        $conversations,
        $audience,
        $messenger,
        $members,
        $agentOwnerDirectory,
        static fn(): bool => $settingsService->current('MEMORY_RULES_NOTICE') === '1',
        $logger,
        $homeMessenger,
    );
    $runQueue->useAfterRun($rulesNotice->afterRun(...));
}
// spec: brief/memory.md#запись-сведения-о-людях-и-забывание — a forgotten fact also leaves the transcripts it was recalled into
$experience = new PostgresExperienceRepository($db);
$subagents->useExperience($experience);
// spec: brief/operations.md#шаги-и-хранение — a subagent is a step of its orchestrator's trace
$subagents->useEvents($tracer);
// spec: brief/orchestration.md#права-субагента-задаёт-оркестратор — the conversation's context only when the orchestrator asks
$subagents->useContext($runQueue->subagentContext(...));
// spec: brief/agent-loop.md#лимиты — what a resumed run still holds for its background delegations
$loop->useHeldReserve(static fn(\OpenCCK\Domain\Agent\Run $run): int => array_sum(array_map(
    static fn(\OpenCCK\Domain\Agent\BackgroundDelegation $d): int => $d->runId === $run->id ? $d->reserved : 0,
    $delegationRepository->running($run->conversationId),
)));
// spec: brief/orchestration.md#часть-1--синхронное-делегирование — reports share what is left of the orchestrator's window
$subagents->useWindow(static function (string $model) use ($modelCatalog, $llmSettings): int {
    try {
        return $modelCatalog->find(ModelRef::parse($model))->contextLength ?? $llmSettings->contextWindow;
    } catch (\InvalidArgumentException) {
        return $llmSettings->contextWindow;
    }
});
$consolidationJournal = new PostgresConsolidationJournal($db);
// spec: brief/memory.md#забывание — every wording goes from every place that keeps it, step by step
$forgottenTexts = new \OpenCCK\App\Memory\ForgottenTexts();
$loop->useForgotten($forgottenTexts);
$forgetMarks = new \OpenCCK\Infrastructure\Repository\PostgresForgetMarkRepository($db);
$factNudge->useForgetMarks($forgetMarks);
$factForgetting = new \OpenCCK\App\Memory\FactForgetting(
    $transcript,
    $conversations,
    $forgottenTexts,
    $traces,
    $experience,
    $consolidationJournal,
    $memoryStore,
    $forgetMarks,
    new \OpenCCK\Infrastructure\Repository\PostgresMemoryRuleRepository($db),
    $contextMemory,
);
foreach ($factForgetting->steps() as $step => $clean) {
    $memoryProposals->onClean($step, $clean);
}
// the message of an exception may carry the text: only its class is logged
$memoryProposals->onFailure(static fn(string $step, Throwable $e) => $logger->warning('A step of forgetting failed', ['step' => $step, 'error' => $e::class]));
// what a failure or a stop left is gone on with at the start and every ten minutes; after a week it is given up and told
$forgettingSweep = static function () use ($memoryProposals, $memoryStore, $messenger, $agentOwnerDirectory, $logger): void {
    try {
        $left = $memoryProposals->resume();
        $stuck = $memoryStore->forgettingDrop(7);
        if ($stuck !== []) {
            $steps = implode(', ', array_values(array_unique(array_merge(...$stuck))));
            $logger->error('Forgetting given up', ['facts' => count($stuck), 'steps' => $steps]);
            $chat = \OpenCCK\App\Service\AgentOwnerDirectory::chat($agentOwnerDirectory);
            if ($chat !== '') {
                $messenger->send(new \Mercurius\Messenger\OutgoingMessage($chat, sprintf(\Mercurius\I18n\t('memory.forgetting_stuck'), count($stuck), $steps)));
            }
        } elseif ($left > 0) {
            $logger->notice('Forgetting is not finished', ['facts' => $left]);
        }
    } catch (Throwable $e) {
        $logger->warning('Forgetting was not gone on with', ['error' => $e::class]);
    }
};
\Revolt\EventLoop::unreference(\Revolt\EventLoop::delay(30, $forgettingSweep));
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(600, $forgettingSweep));
// spec: brief/memory.md#страж-потерь — the guard every night and on command, with or without sleep
// spec: brief/memory.md#пробы-владельца-агента — and the owner's probes: questions memory must always answer
$memoryProbes = new \Mercurius\Memory\Infrastructure\PostgresProbes($db);
$lossGuard = new \Mercurius\Memory\App\LossGuard(
    $memoryStore,
    new \Mercurius\Memory\Infrastructure\PostgresGuardJournal($db),
    static fn(string $text): bool => $messenger->send(new OutgoingMessage(\OpenCCK\App\Service\AgentOwnersBroadcast::AGENT_OWNERS, $text))->success,
    $sleepEdits,
    $memoryProbes,
    $recall,
);
// spec: brief/memory.md#постоянное-разрешение — the kinds of edits sleep makes by itself, read at each pass
$sleepAuto = static function () use ($settingsService): array {
    $list = array_map('trim', explode(',', strtolower($settingsService->current('MEMORY_SLEEP_AUTO') ?? '')));
    return array_values(array_intersect(\Mercurius\Memory\Domain\SleepEdit::KINDS, $list));
};
$memoryCards->useAlways(static function (\OpenCCK\Domain\Entity\Member $agentOwner, string $kind) use ($settingsService, $sleepAuto): void {
    $settingsService->set($agentOwner, 'MEMORY_SLEEP_AUTO', implode(',', array_values(array_unique([...$sleepAuto(), $kind]))));
});
// spec: brief/models.md#пустая-категория-и-модели-по-умолчанию — sleep runs while the owner lists a model for it, read at each pass
$sleepModels = static function () use ($settingsService): array {
    $list = $settingsService->current('MEMORY_SLEEP_MODELS') ?? '';
    return array_values(array_filter(array_map('trim', explode(',', $list)), static fn(string $m): bool => $m !== ''));
};
$sleeps = static fn(): bool => $sleepModels() !== [];
// spec: brief/memory.md#консолидация-dreaming — the nightly check: code only, the owner decides
$consolidation = new Consolidation(
    $memoryStore,
    $memoryProposals,
    $consolidationJournal,
    $memoryCards->show(...),
    static function (string $text) use ($messenger): bool {
        return $messenger->send(new OutgoingMessage(\OpenCCK\App\Service\AgentOwnersBroadcast::AGENT_OWNERS, $text))->success;
    },
);
// spec: brief/memory.md#судья-пары — the model of sleep judges the gray zone; its verdicts are kept while the texts stay
$verdictCache = new \Mercurius\Memory\Infrastructure\PostgresVerdictCache($db);
// spec: brief/memory.md#слияние — the same model writes the text of a merge; the code checks it before the card
$sleepJudge = new \OpenCCK\App\Agent\LlmSleepJudge(new \OpenCCK\App\Agent\Model\RecordedLlm($llm, $llmCalls, $callCost, 'sleep', $logger), static function () use ($sleepModels): array {
    $refs = [];
    foreach ($sleepModels() as $model) {
        try {
            $refs[] = (string) ModelRef::parse($model);
        } catch (\InvalidArgumentException) {
            continue;
        }
    }
    return $refs;
}, $logger, static fn(): float => (float) ($settingsService->current('MEMORY_SLEEP_USD') ?? '0'));
$consolidation->useJudge(new \Mercurius\Memory\App\CachedJudge($sleepJudge, $verdictCache, \OpenCCK\App\Agent\LlmSleepJudge::PROMPT_VERSION));
$consolidation->useMerger($sleepJudge);
// spec: brief/memory.md#слияние — another model of the list checks every merged text; with one model nobody does
$consolidation->useVerifier($sleepJudge);
// spec: brief/memory.md#сон-проекта — the model works on the facts of a project only while its sleep is on, and writes
//       facts of the project from the talk of the day there; its card and files are not touched
$projectSleep = new \OpenCCK\Infrastructure\Repository\PostgresProjectSleepRepository($db);
$projectTalk = new \OpenCCK\Infrastructure\Repository\PostgresProjectTalk($db);
/** @var array{float, array<int, true>} $sleepingRead when the list was read and the projects that sleep */
$sleepingRead = [0.0, []];
$sleepingProjects = static function () use ($projectSleep, &$sleepingRead): array {
    // read once a pass, not once a fact
    if (microtime(true) - $sleepingRead[0] > 60.0) {
        $sleepingRead = [microtime(true), array_fill_keys($projectSleep->sleeping(), true)];
    }
    return $sleepingRead[1];
};
// spec: brief/memory.md#самопроверка-поиска — questions in other words show whether search finds the facts, before
//       the words of the night and after
$consolidation->useFindability(new \Mercurius\Memory\App\Findability($memoryStore, $recall, new \Mercurius\Memory\Infrastructure\PostgresQuestionStore($db), $sleepJudge));
$consolidation->usePlaces(
    $sleepJudge,
    static fn(string $scope): bool => !str_starts_with($scope, 'project:') || isset($sleepingProjects()[(int) substr($scope, 8)]),
    static function () use ($projectSleep, $projectTalk): array {
        $talk = [];
        foreach ($projectSleep->sleeping() as $id) {
            $talk[\Mercurius\Memory\App\Audience::project($id)] = $projectTalk->ofDay($id, 12_000);
        }
        return $talk;
    },
);
$consolidation->useStandingPermission($sleepAuto, $sleepEdits);
// spec: brief/memory.md#ночное-обогащение — the same model gives search words; translations only while the owner turned them on
$consolidation->useEnrichment(new \Mercurius\Memory\App\Enrichment(
    $memoryStore,
    $textAnalyzer,
    new ContentScreen(static fn(string $text): bool => SecretMasker::mask($text) !== $text),
    $sleepJudge,
    static fn(): bool => $settingsService->current('MEMORY_SLEEP_TRANSLATE') === '1',
    $memoryAliases,
));
$memoryProposals->onClean('verdicts', static fn(\Mercurius\Memory\Domain\ForgettingJob $job) => $verdictCache->forgetFact($job->factId));
