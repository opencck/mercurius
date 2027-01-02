<?php

declare(strict_types=1);

/**
 * Visitors and groups, the chat commands, the evaluation gate, export and import, Telegram updates.
 *
 * A part of the start of the agent: bootstrap/index.php includes the parts in order, in one scope. A part reads what the parts
 * before it made and leaves what it makes to the parts after it.
 */

use Mercurius\Messenger\ChatDispatcher;
use Mercurius\Messenger\Deduplicator;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\Telegram\TelegramMessenger;
use Mercurius\Messenger\Telegram\UpdateParser;
use OpenCCK\App\Agent\CallbackRouter;
use OpenCCK\App\Agent\HostKeyCards;
use OpenCCK\App\Agent\MemoryCards;
use OpenCCK\App\Agent\Tool\Memory\ExperienceSearchTool;
use OpenCCK\App\Agent\Tool\Memory\HistorySearchTool;
use OpenCCK\App\Agent\Tool\Memory\MemoryProposeTool;
use OpenCCK\App\Agent\Tool\Memory\MemorySearchTool;
use OpenCCK\App\Service\SenderResolver;
use OpenCCK\App\Service\ChatService;
use OpenCCK\App\Service\JobCommands;
use OpenCCK\App\Service\McpCommands;
use OpenCCK\App\Service\MemoryCommands;
use OpenCCK\App\Service\ProjectCommands;
use OpenCCK\App\Service\ServerCommands;
use OpenCCK\App\Service\SkillCommands;
use OpenCCK\App\Service\RunReports;
use OpenCCK\App\Service\VisitorService;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Http\HttpClients;
use OpenCCK\Infrastructure\Repository\PostgresEpisodeRepository;
use OpenCCK\Infrastructure\Repository\PostgresTraceReportRepository;
use Mercurius\Memory\App\MemoryProposals;

/**
 * Made by the parts before this one:
 *
 * @var OpenCCK\App\Api\FileShelf $fileShelf
 * @var OpenCCK\App\Machine\MachineCards $machineCards
 * @var OpenCCK\App\Machine\MachineSkillCards $machineSkillCards
 * @var OpenCCK\App\Machine\MachineMcpCards $machineMcpCards
 * @var OpenCCK\App\Machine\MachineWatchCards $machineWatchCards
 * @var OpenCCK\App\Machine\MachineCommands $machineCommands
 * @var OpenCCK\App\Machine\MachineHub $machineHub
 * @var OpenCCK\Infrastructure\API\Handler\DeviceSocketHandler|null $deviceHandler
 * @var Mercurius\Device\DeviceKey|null $machineServerKey
 * @var OpenCCK\App\Machine\EnrollCode $enrollCode
 * @var OpenCCK\Infrastructure\Repository\PostgresMachineRepository $machineRepository
 * @var string|null $machinesOff
 * @var OpenCCK\Infrastructure\Llm\ChatGpt\CodexSubscription|null $codexSubscription
 * @var string $homeMessenger
 * @var OpenCCK\Domain\Repository\RunFeedbackRepository $runFeedbackStore
 * @var OpenCCK\Infrastructure\Llm\Grok\GrokSubscription|null $grokSubscription
 * @var OpenCCK\Infrastructure\Llm\MiniMax\MiniMaxSubscription|null $minimaxAccount
 * @var OpenCCK\Infrastructure\Llm\Copilot\CopilotSubscription|null $copilotSubscription
 * @var OpenCCK\Infrastructure\Llm\Kilo\KiloSubscription|null $kiloSubscription
 * @var OpenCCK\Infrastructure\Module\ModelCatalogModule $modelCatalogModule
 * @var OpenCCK\App\Export\AgentImport $agentImport
 * @var OpenCCK\App\Peer\AgentKnocks $agentKnocks
 * @var OpenCCK\Infrastructure\Repository\PostgresApprovalRepository $approvalStore
 * @var OpenCCK\App\Agent\ApprovalService $approvals
 * @var OpenCCK\App\Agent\ConversationAudience $audience
 * @var OpenCCK\App\Agent\Delegation\BackgroundDelegations $background
 * @var Mercurius\Messenger\RoutingMessenger $messenger
 * @var OpenCCK\App\Service\PublicChannelRegistry $publicChannelRegistry
 * @var OpenCCK\Domain\Repository\PublicChannelRepository $publicChannelRepository
 * @var OpenCCK\App\Peer\PlaceFeed $placeFeed
 * @var OpenCCK\App\Agent\Sandbox\Checkpoints|null $checkpoints
 * @var OpenCCK\Infrastructure\Repository\PostgresCommandAuditRepository $commandAudit
 * @var OpenCCK\Infrastructure\Config\Config $config
 * @var Mercurius\Memory\App\Consolidation $consolidation
 * @var Mercurius\Memory\App\WordAliases $memoryAliases
 * @var Mercurius\Memory\App\LossGuard $lossGuard
 * @var Mercurius\Memory\Infrastructure\PostgresProbes $memoryProbes
 * @var Closure(): bool $sleeps
 * @var OpenCCK\App\Agent\ContextMemory|null $contextMemory
 * @var OpenCCK\App\Agent\MemoryRulesNotice|null $rulesNotice
 * @var OpenCCK\Infrastructure\Repository\PostgresConversationRepository $conversations
 * @var OpenCCK\App\Service\EffortCommands $effortCommands
 * @var OpenCCK\App\Service\ChatChoices $chatChoices
 * @var OpenCCK\App\Service\ConversationContexts $conversationPlaces
 * @var OpenCCK\App\Service\SandboxHolders $sandboxHolders
 * @var Amp\Postgres\PostgresConnectionPool $db
 * @var OpenCCK\Infrastructure\Media\DocsService $docsService
 * @var OpenCCK\Infrastructure\Repository\PostgresEvalScoreRepository $evalScores
 * @var OpenCCK\Infrastructure\Repository\PostgresExperienceRepository $experience
 * @var OpenCCK\App\Service\ForumTopics $forumTopics
 * @var OpenCCK\Infrastructure\Repository\PostgresGroupRepository $groupRepository
 * @var OpenCCK\App\Agent\HostKeyCards $hostKeyCards
 * @var OpenCCK\App\Mcp\McpEntryCards|null $mcpCards
 * @var OpenCCK\App\Mcp\McpElicitations $mcpElicitations
 * @var OpenCCK\App\Agent\ChoiceQuestions $choiceQuestions
 * @var bool $importFailed
 * @var array{dir: string, commit: string}|null $imported
 * @var OpenCCK\Infrastructure\Repository\PostgresImprovementRepository $improvementRepository
 * @var OpenCCK\App\Job\WatchedJobs $jobRepository
 * @var OpenCCK\App\Daemon\DaemonSupervisor|null $daemonSupervisor
 * @var OpenCCK\App\Daemon\DaemonEndpoint|null $daemonEndpoint
 * @var OpenCCK\App\Daemon\WatchedDaemons|null $daemonRepository
 * @var OpenCCK\App\Job\Scheduler $scheduler
 * @var OpenCCK\Infrastructure\Repository\PostgresPlaceStreamRepository $placeStreams
 * @var OpenCCK\Infrastructure\Repository\PostgresProjectPolicyRepository $projectPolicyStore
 * @var OpenCCK\Infrastructure\Repository\PostgresProjectPrefRepository $projectPrefs
 * @var OpenCCK\App\Service\ProjectPolicy $projectPolicy
 * @var OpenCCK\Infrastructure\Repository\PostgresProjectLinkRepository $projectLinks
 * @var OpenCCK\Infrastructure\Llm\ProviderRouter $llm
 * @var OpenCCK\Infrastructure\Repository\PostgresLlmCallRepository $llmCalls
 * @var OpenCCK\Infrastructure\Config\LlmSettings $llmSettings
 * @var Monolog\Logger $logger
 * @var OpenCCK\App\Mcp\McpFiles|null $mcpFiles
 * @var OpenCCK\App\Mcp\McpConnect|null $mcpConnect
 * @var OpenCCK\App\Mcp\McpManager $mcpManager
 * @var OpenCCK\App\Mcp\WatchedMcpServers $mcpServers
 * @var OpenCCK\Infrastructure\Media\MediaModels $mediaModels
 * @var OpenCCK\App\Agent\Media\MediaPrefs $mediaPrefs
 * @var OpenCCK\Infrastructure\Config\MediaSettings $mediaSettings
 * @var OpenCCK\App\Agent\MemoryCards $memoryCards
 * @var Closure(int): bool $runIsClean
 * @var ?OpenCCK\App\Agent\Media\SentFiles $sentFiles
 * @var Mercurius\Memory\App\MemoryContext $memoryContext
 * @var Mercurius\Memory\Infrastructure\PostgresMemoryStore $memoryStore
 * @var Amp\Http\Client\HttpClient $modelHttp
 * @var OpenCCK\App\Agent\Model\ModelRoles $modelRoles
 * @var OpenCCK\App\Agent\Model\ModelListEditor $modelListEditor
 * @var OpenCCK\Domain\Entity\Member $configAgentOwner
 * @var OpenCCK\App\Service\AgentOwnerAccounts $agentOwnerAccounts
 * @var OpenCCK\App\Service\AgentOwnerDirectory $agentOwnerDirectory
 * @var DateTimeZone $agentOwnerZone
 * @var OpenCCK\App\Peer\PeerNetwork $peerNetwork
 * @var OpenCCK\Infrastructure\Repository\PostgresPeerRepository $peerRepository
 * @var OpenCCK\App\Service\PolicyService $policies
 * @var array{host: string, port: int<1, 65535>, user: string, password: string, name: string} $postgresAccess
 * @var OpenCCK\Infrastructure\Repository\PostgresMemberRepository $members
 * @var OpenCCK\App\Agent\Tool\Messaging\Recipients $recipients
 * @var OpenCCK\Infrastructure\Repository\PostgresProjectRepository $projectRepository
 * @var OpenCCK\App\Service\ProjectTransfers $projectTransfers
 * @var OpenCCK\App\Agent\Tool\Projects\ProjectEditTool $projectEditTool
 * @var OpenCCK\App\Improve\PromptNotes $promptNotes
 * @var Mercurius\Memory\App\MemoryProposals $memoryProposals
 * @var Mercurius\Memory\App\Recall $recall
 * @var OpenCCK\App\Settings\Restarter $restarter
 * @var OpenCCK\App\Service\RoleCatalog $roleCatalog
 * @var OpenCCK\Infrastructure\Repository\PostgresRunMessageRepository $runMessages
 * @var OpenCCK\Infrastructure\Repository\PostgresSentTextRepository $sentTextRepository
 * @var OpenCCK\Infrastructure\Repository\PostgresRunRepository $runs
 * @var OpenCCK\Infrastructure\Sandbox\HttpSandboxClient|null $sandbox
 * @var OpenCCK\Infrastructure\Repository\PostgresSshKeyRepository|null $sshKeys
 * @var OpenCCK\App\Agent\RunQueue $runQueue
 * @var OpenCCK\App\Server\SshEntries $sshEntries
 * @var Closure(string): list<string> $mailboxNames
 * @var OpenCCK\Infrastructure\Repository\PostgresSshHostKeyRepository $sshHostKeys
 * @var OpenCCK\App\Settings\SettingsService $settingsService
 * @var OpenCCK\App\Agent\Model\GeminiBilling $geminiBilling
 * @var OpenCCK\App\Skill\SkillImporter $skillImporter
 * @var OpenCCK\App\Skill\SkillLibrary $skillLibrary
 * @var OpenCCK\Infrastructure\Repository\PostgresProjectRepository $skillProjects
 * @var OpenCCK\Infrastructure\Config\TelegramSettings $telegram
 * @var Mercurius\Messenger\Telegram\TelegramApi|null $telegramApi
 * @var Mercurius\Memory\Domain\TextAnalyzer $textAnalyzer
 * @var OpenCCK\App\Agent\Tool\ToolRegistry $tools
 * @var OpenCCK\Infrastructure\Repository\PostgresTraceRepository $traces
 * @var OpenCCK\Infrastructure\Repository\PostgresTranscriptRepository $transcript
 * @var OpenCCK\App\Agent\Trace\Tracer $tracer
 * @var Mercurius\Messenger\Slack\SlackGateway|null $slackGateway
 * @var OpenCCK\App\Vault\Vault $vault
 * @var OpenCCK\Infrastructure\Llm\Claude\ClaudeSubscription|null $claudeSubscription
 * @var OpenCCK\Infrastructure\Llm\Antigravity\AntigravitySubscription|null $antigravitySubscription
 * @var OpenCCK\App\Agent\Model\ProviderPauses $providerPauses
 * @var OpenCCK\App\Agent\AgentLoop $loop
 * @var non-empty-string $version
 */

$tools->register(new MemorySearchTool($recall, $audience, $memoryStore));
$tools->register(new \OpenCCK\App\Agent\Tool\Memory\MemoryFeedbackTool($memoryStore, $audience));
// spec: brief/memory.md#словари — the agent fills the owner's table of words that mean one thing
$tools->register(new \OpenCCK\App\Agent\Tool\Memory\WordAliasTool($memoryAliases));
// spec: brief/memory.md#файл-памяти-места — the MEMORY.md of this place or the person's own
if ($contextMemory !== null) {
    $tools->register(new \OpenCCK\App\Agent\Tool\Memory\MemoryFileTool($contextMemory, $conversations, $audience, $memoryProposals));
}
$tools->register(new MemoryProposeTool($memoryProposals, $memoryCards, $audience, $runIsClean));
$tools->register(new HistorySearchTool(new PostgresEpisodeRepository($db), $audience, $loop->visibleFrom(...)));
$tools->register(new ExperienceSearchTool($experience, $audience));
$background->useScheduler($runQueue);
$approvals->onDecision($runQueue->resumeRun(...));
$visitors = new VisitorService($members, $messenger, $agentOwnerDirectory, $logger);
// spec: brief/channels.md#одобрение-группы-и-права-бота — groups approved by the owner; the bot's name finds mentions
try {
    // Telegram off: no bot, no name to look up
    $me = $telegramApi?->getMe() ?? [];
    $botUsername = isset($me['username']) && is_string($me['username']) ? $me['username'] : null;
    // a link with a start parameter opens the Mini App only when the bot has a main one
    $botMiniApp = ($me['has_main_web_app'] ?? false) === true ? $botUsername : null;
} catch (Throwable $e) {
    $logger->warning('Bot name is not known: mentions in groups are not seen', ['error' => $e::class]);
    $botUsername = null;
    $botMiniApp = null;
}
$groupGate = new \OpenCCK\App\Service\GroupGate(
    $groupRepository,
    $members,
    $messenger,
    $agentOwnerDirectory,
    explode(':', $telegram->token(), 2)[0],
    $botUsername,
    $logger,
    $forumTopics,
    $runMessages,
    $visitors,
    new \OpenCCK\Infrastructure\Repository\PostgresGroupTalkRepository($db),
    // spec: brief/channels.md#расход-свободного-режима — tokens the runs of a group spent since midnight UTC
    static function (string $messenger, string $chatId) use ($db): int {
        $row = $db->execute(
            "SELECT coalesce(sum(r.tokens_used), 0)::bigint AS spent FROM runs r JOIN conversations c ON c.id = r.conversation_id
             WHERE c.messenger = ? AND c.chat_id = ? AND r.created_at >= date_trunc('day', now())",
            [$messenger, $chatId],
        )->fetchRow();
        $spent = $row['spent'] ?? 0;
        return is_int($spent) ? $spent : 0;
    },
    is_numeric($groupFreeTokens = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'GROUP_FREE_DAILY_TOKENS')) ? (int) $groupFreeTokens : 200000,
);
// spec: brief/channels.md#права-запуска-в-группе — a run in a group gets no more rights than the weakest one who spoke there
$runQueue->useGroupSenders($groupGate->senders(...));
$runQueue->useGroupTalk($groupGate->unseen(...));
$runQueue->useGroupOutsiders($groupGate->outsiders(...));
// spec: brief/channels.md#сообщение-во-время-своего-запуска — who began the turn that goes in the place of a message
$groupGate->useTurns(static function (\Mercurius\Messenger\IncomingMessage $message) use ($conversations, $runQueue): ?int {
    $open = $conversations->openId($message->messenger, $message->chatId, \OpenCCK\App\Service\MessageMeta::topicKey($message));
    return $open === null ? null : $runQueue->beginnerOf($open);
});
// spec: brief/channels.md#боты-в-группе-и-кого-не-слушать — other bots are heard in groups (as visitors, by mention), the guard ends their loops;
// members name the bots and visitors not to hear
$groupGate->useBots(new \OpenCCK\App\Service\BotLoopGuard());
$groupIgnores = new \OpenCCK\Infrastructure\Repository\PostgresGroupIgnoreRepository($db);
$groupGate->useIgnores($groupIgnores);
$groupGate->useFeed($placeFeed);
$tools->register(new \OpenCCK\App\Agent\Tool\Messaging\GroupIgnoreTool($groupIgnores, $conversations, $groupRepository));
// spec: brief/channels.md#одобрение-группы-и-права-бота — the owner sees the groups with the bot's rights there, asks a group again and deletes
//       a topic on request
$tools->register(new \OpenCCK\App\Agent\Tool\Messaging\GroupsTool($groupRepository, $groupGate, $messenger, $projectRepository));
// spec: brief/channels.md#личные-сообщения-участникам — personal messages to members, their answers come back to who asked
$messageRelays = new \OpenCCK\Infrastructure\Repository\PostgresMessageRelayRepository($db);
// spec: brief/channels.md#сообщение-в-группу-или-тему-по-просьбе — the places a message may go to: the groups the owner
//      approved and the chats and topics of projects there
$recipients->usePlaces(static function () use ($groupRepository, $projectRepository): array {
    $places = [];
    $titles = [];
    // spec: brief/channels.md#slack-каналы-и-треды — the approved groups of every messenger: a channel of Slack is one
    $groups = array_values(array_filter($groupRepository->all(), static fn(\OpenCCK\Domain\Group\Group $g): bool => $g->status === \OpenCCK\Domain\Group\Group::APPROVED));
    $supers = array_map(static fn(\OpenCCK\Domain\Group\Group $g): string => $g->title, array_filter($groups, static fn(\OpenCCK\Domain\Group\Group $g): bool => $g->messenger === TelegramMessenger::NAME && str_starts_with($g->chatId, '-100')));
    $count = array_count_values(array_map(static fn(\OpenCCK\Domain\Group\Group $g): string => mb_strtolower($g->title), $groups));
    foreach ($groups as $group) {
        // a group Telegram turned into a supergroup stays in the list under its old number: it cannot be written
        // to any more, the supergroup of the same title is the place
        if ($group->messenger === TelegramMessenger::NAME && !str_starts_with($group->chatId, '-100') && in_array($group->title, $supers, true)) {
            continue;
        }
        $titles[$group->chatId] = $group->title;
        // two groups of one title are told apart by the end of their number
        $label = ($count[mb_strtolower($group->title)] ?? 1) > 1 && !in_array($group->title, $supers, true) ? $group->title . ' (' . substr($group->chatId, -4) . ')' : $group->title;
        $places[] = ['chat' => $group->chatId, 'thread' => null, 'label' => $label, 'names' => []];
    }
    foreach ($projectRepository->all(200) as $project) {
        foreach ($projectRepository->topicsOf($project->id) as $topic) {
            if (!isset($titles[$topic['chatId']]) || $topic['threadId'] === '') {
                continue;
            }
            $places[] = ['chat' => $topic['chatId'], 'thread' => $topic['threadId'], 'label' => $titles[$topic['chatId']] . ' / ' . $project->name, 'names' => [$project->name]];
        }
    }
    return $places;
});
$recipients->useChannels(static fn(): array => array_values(array_map(static fn(\OpenCCK\Domain\Group\PublicChannel $c): string => $c->title, array_filter($publicChannelRepository->all(), static fn(\OpenCCK\Domain\Group\PublicChannel $c): bool => $c->available))));
// what the agent sent to a place on a request from another chat is a note in the conversation of that place
$recipients->useRecorder(static function (string $chat, ?string $thread, string $what, \OpenCCK\Domain\Entity\Member $by) use ($conversations, $transcript): void {
    $transcript->appendUser(
        // the messenger of the place is told by its chat: slack:… is Slack's
        $conversations->openConversation($by->id, str_starts_with($chat, \Mercurius\Messenger\Slack\SlackMessenger::PREFIX) ? \Mercurius\Messenger\Slack\SlackMessenger::NAME : TelegramMessenger::NAME, $chat, $thread ?? ''),
        null,
        sprintf(\Mercurius\I18n\t('tool.send_message.place_note'), $by->displayName ?? '#' . $by->id, mb_substr(\OpenCCK\App\Agent\Tool\Guard\SecretMasker::mask($what), 0, 2000)),
        null,
        \OpenCCK\Domain\Agent\MessageView::system(),
    );
});
$tools->register(new \OpenCCK\App\Agent\Tool\Messaging\SendMessageTool($members, $messenger, $messageRelays, $homeMessenger, $sandbox, $peerNetwork, $recipients, static function (int $runId) use ($runs): bool {
    $run = $runs->find($runId);
    return $run !== null && $run->outside === null && $run->narrowedBy === [];
}));
// spec: brief/operations.md#второй-мессенджер-websocket-api — keys of members for the WebSocket API
$wsApiKeys = new \OpenCCK\App\Api\WsApiKeys(new \OpenCCK\Infrastructure\Repository\PostgresApiKeyRepository($db), $members);
/**
 * @var (\Closure(\DateTimeImmutable): list<array{peer: string, model: string, calls: int, tokens: int, usd: float}>)|null $givenUsage
 * @var \OpenCCK\App\Peer\Models\PeerModelProviders|null $peerModelProviders
 * @var \OpenCCK\App\Peer\Models\PeerModelAdmin|null $peerModelAdmin
 */
$agentOwnerReports = new RunReports(new PostgresTraceReportRepository($db), $traces, $peerRepository, static fn(int $runId): bool => $agentOwnerDirectory->isFormerAgentOwner($runs->find($runId)?->memberId));
if ($givenUsage !== null) {
    $agentOwnerReports->useGiven($givenUsage);
}
$chat = new ChatService(
    new SenderResolver($members, $agentOwnerAccounts, visitors: $visitors),
    $conversations,
    $runQueue,
    $messenger,
    $approvals,
    $agentOwnerReports,
    $logger,
    new MemoryCommands($memoryStore, $memoryProposals, $memoryContext, $consolidation, $memoryAliases, $lossGuard, $sleeps, $memoryProbes, $memoryCards->show(...)),
    $projectCommands = new ProjectCommands($projectRepository),
    $serverCommands = new ServerCommands($vault, $sshEntries, $commandAudit, $sshHostKeys),
    new SkillCommands($skillLibrary, static fn(string $messenger, string $chatId, string $thread): ?\OpenCCK\Domain\Project\Project => $skillProjects->active($messenger, $chatId, $thread), $skillImporter, $skillProjects->find(...)),
    $mcpCommands = new McpCommands($mcpManager, $mcpServers, $mcpFiles, static fn(int $project): ?int => $skillProjects->find($project)?->ownerId),
    new JobCommands($jobRepository, $scheduler, $vault, $config->appUrl),
    // spec: brief/operations.md#как-сделано-поставка — /doctor checks the installation
    new \OpenCCK\App\Service\Doctor($_ENV, $db, PATH_ROOT . '/migrations', PATH_ROOT . '/storage', HttpClients::create(), $commandAudit, $settingsService->unknown(...), $mcpServers->all(...), $slackGateway === null ? null : $slackGateway->identify(...), static fn(): array => ['off' => $machinesOff, 'online' => count($machineHub->onlineMachineIds()), 'live' => count(array_filter($machineRepository->live(), static fn(\OpenCCK\Domain\Machine\Machine $m): bool => $m->type === \OpenCCK\Domain\Machine\Machine::TYPE_MACHINE))], $daemonRepository === null ? null : static fn(): array => $daemonRepository->list(null)),
    new \OpenCCK\App\Service\SettingsCommands($settingsService, $restarter),
    new \OpenCCK\App\Service\PeerCommands($peerNetwork, $peerRepository, $peerModelAdmin),
    $groupGate,
    explode(':', $telegram->token(), 2)[0],
    $runMessages,
    // spec: brief/internet.md#приём — files of messages go into the sandbox and are described to the agent; the files of
    // an answer to the agent's question go to the one who asked
    new \OpenCCK\App\Service\RelayService($messageRelays, $members, $conversations, $runQueue, $messenger, $logger, $attachmentIntake = new \OpenCCK\App\Agent\Media\AttachmentIntake($messenger, $sandbox, $mediaSettings, $agentOwnerZone, logger: $logger, maxFile: $telegram->fileLimit, models: $mediaModels, prefs: $mediaPrefs, docs: $docsService, shelved: static fn(string $chat, string $file): ?string => $fileShelf->find($chat, $file)['path'] ?? $fileShelf->find(\OpenCCK\App\Api\FileShelf::UPLOAD, $file)['path'] ?? null, sent: $sentFiles), $policies),
    $attachmentIntake,
    $policies,
    new \OpenCCK\App\Service\ApiKeyCommands($wsApiKeys, $members),
    new \OpenCCK\App\Service\PromptCommands($promptNotes, $evalScores),
);
$chat->useFeed($placeFeed);
// spec: brief/channels.md#ответ-на-сообщение-агента — a reply to what the bot sent is shown to the agent with its text
$repliedLookup = new \OpenCCK\App\Service\RepliedLookup($sentTextRepository, new \OpenCCK\Infrastructure\Repository\PostgresAppMessageRepository($db), explode(':', $telegram->token(), 2)[0], $logger);
$chat->useReplied($repliedLookup);
// spec: brief/channels.md#напоминание-о-переданном — as long as the texts of the messages are kept
$chat->useReminders(new \OpenCCK\App\Service\RelayReminder($messageRelays, $repliedLookup, $members));
$pruneRelays = static function () use ($messageRelays, $logger): void {
    try {
        $messageRelays->prune(\OpenCCK\App\Service\SentTexts::DAYS);
    } catch (Throwable $e) {
        $logger->warning('Passed messages were not pruned', ['error' => $e::class]);
    }
};
\Revolt\EventLoop::unreference(\Revolt\EventLoop::delay(360, $pruneRelays));
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(86400, $pruneRelays));
// spec: brief/members.md#связь-аккаунтов — /link and /unlink; a merged member's own memory file is carried over
$accountLinks = new \OpenCCK\App\Service\AccountLinks(
    $members,
    new \OpenCCK\Infrastructure\Repository\PostgresAccountLinkRepository($db),
    new \OpenCCK\Infrastructure\Repository\PostgresMemberMerge($db),
    $messenger,
    $agentOwnerDirectory,
    $contextMemory === null ? null : static fn(int $id): string => $contextMemory->read(new \OpenCCK\App\Agent\MemoryFileHolder($id, \OpenCCK\App\Agent\ContextMemory::FILE, \OpenCCK\App\Agent\MemoryFileHolder::PERSON)),
    $contextMemory === null ? null : static function (int $id, string $text) use ($contextMemory): void {
        $place = new \OpenCCK\App\Agent\MemoryFileHolder($id, \OpenCCK\App\Agent\ContextMemory::FILE, \OpenCCK\App\Agent\MemoryFileHolder::PERSON);
        $contextMemory->write($place, mb_strcut($contextMemory->read($place) . $text, 0, \OpenCCK\App\Agent\ContextMemory::MAX_BYTES), new \Amp\TimeoutCancellation(10));
    },
    $logger,
    $agentOwnerAccounts,
);
$chat->useLinks($accountLinks);
// spec: brief/client-app.md#вход-в-клиентское-приложение — the client app signs in through a link to the bot: only with
//       Telegram on and the device entrance working
$botLogin = null;
if ($telegram->enabled && $deviceHandler !== null && $machineServerKey !== null) {
    $botLogin = new \OpenCCK\App\Api\BotLogin($botUsername, $members, $enrollCode, $messenger, $machineServerKey->fingerprint(), static fn(): int => time(), $logger);
    $chat->useBotLogin($botLogin);
}
// spec: brief/channels.md#домашний-мессенджер — the messenger a person wrote from last is where they are reached
$chat->useSeen($members->seen(...));
// spec: brief/channels.md#поток-проекта-в-нескольких-местах — a project with several places gets everything in each
$projectMirror = new \OpenCCK\App\Service\ProjectMirror(
    $projectRepository,
    $members,
    $messenger,
    new \OpenCCK\Infrastructure\Repository\PostgresGroupTalkRepository($db),
    $runs,
    $conversations,
    $transcript,
    $logger,
);
$chat->useMirror($projectMirror);
// spec: brief/scheduler.md#задание-по-сообщению — a message in a place starts the jobs set to run on it
$messageSenders = new SenderResolver($members, $agentOwnerAccounts);
$chat->useMessageJobs(new \OpenCCK\App\Job\MessageJobs($jobRepository, $scheduler, static fn(\Mercurius\Messenger\IncomingMessage $m): ?Member => $messageSenders->resolve($m->messenger, $m->userId, $m->displayName ?? $m->userName), $logger));
$tracer->onRunFinished(static function (int $run) use ($projectMirror): void {
    $projectMirror->finished($run);
});
$scheduler->useMirror($projectMirror->posted(...));
// spec: brief/operations.md#расход-что-знает-агент — spend by topics, projects, members and periods of the owner's days
$spendingReports = new RunReports(new PostgresTraceReportRepository($db), $traces);
if ($givenUsage !== null) {
    $spendingReports->useGiven($givenUsage);
}
$spendingTool = new \OpenCCK\App\Agent\Tool\Self\SpendingTool($spendingReports, $runs, $runMessages, $conversations, $members, $agentOwnerZone->getName());
// spec: brief/models.md#остатки-подписок-и-ключей — what is left on the connected subscriptions and keys: /usage and spending quota
[$quotaSources, $quietProviders] = \OpenCCK\Infrastructure\Llm\Quota\QuotaSources::build($modelHttp, $llmSettings, $modelRoles->providers(), $version, $claudeSubscription, $antigravitySubscription, $codexSubscription);
$providerQuotas = new \OpenCCK\App\Agent\Model\ProviderQuotas($quotaSources, $quietProviders, $providerPauses);
// spec: brief/network.md#расход-и-стоимость-моделей-соседа — what is left of the limit at each peer that gives models
if ($peerModelProviders !== null) {
    $providerQuotas->useMore($peerModelProviders->quotaSources(...));
}
$spendingTool->useQuotas($providerQuotas);
$chat->useQuotas($providerQuotas);
$tools->register($spendingTool);
$tools->register(new \OpenCCK\App\Agent\Tool\Self\SettingsTool($settingsService, $restarter));
$apiAgentOwner = $configAgentOwner;
$evalJudge = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'EVAL_JUDGE_MODEL') ?? '';
$evalRuns = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'EVAL_RUNS');
// spec: brief/self-improvement.md#границы — the judge may be of any provider: jev:<model> is the judging service Jev
$jevKey = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'JEV_API_KEY');
$jevJudge = str_starts_with($evalJudge, 'jev:') && $jevKey !== null
    ? new \OpenCCK\Infrastructure\Eval\JevJudge($modelHttp, $jevKey, substr($evalJudge, 4) === '' ? 'jev-latest' : substr($evalJudge, 4))
    : null;
$promptGate = new \OpenCCK\App\Improve\PromptGate(
    new \OpenCCK\App\Eval\EvalRunner($llm, $evalJudge === '' || $jevJudge !== null ? null : $llm, $evalJudge === '' || $jevJudge !== null ? null : $evalJudge, $runs, $transcript, $conversations, $llmCalls, $apiAgentOwner, $jevJudge),
    \OpenCCK\App\Eval\EvalTask::load(PATH_ROOT . '/src/App/Eval/tasks.json'),
    $llmSettings->model,
    $evalRuns !== null && ctype_digit($evalRuns) ? (int) $evalRuns : 3,
    $evalJudge !== '',
);
// spec: brief/self-improvement.md#самоулучшение — scores of the set by category for each version of the notes
$promptGate->useScores($evalScores);
$improvements = new \OpenCCK\App\Improve\Improvements(
    $improvementRepository,
    $promptNotes,
    $messenger,
    $agentOwnerDirectory,
    // spec: brief/self-improvement.md#ворота-промпта —the owner may switch off the check of a prompt change by the set
    \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'IMPROVE_GATE') === '0'
        ? static fn(string $current, string $candidate): \OpenCCK\App\Improve\GateVerdict => new \OpenCCK\App\Improve\GateVerdict(true, \Mercurius\I18n\t('improve.gate_off'))
        : $promptGate(...),
    static fn(string $key, string $value): string => $settingsService->set($apiAgentOwner, $key, $value),
    $logger,
    background: true,
    // spec: brief/self-improvement.md#самоизменение-с-разрешением-навсегда — self-modification may be allowed for good, kept as a grant
    granted: static fn(string $key): bool => $approvalStore->hasGrant($apiAgentOwner->id, $key),
    grant: static function (string $key) use ($approvalStore, $apiAgentOwner): void {
        $approvalStore->addGrant($apiAgentOwner->id, $key);
    },
);
// spec: brief/self-improvement.md#самоулучшение — a proposal a restart left in checking goes back to the owner
\Revolt\EventLoop::defer(static function () use ($improvements, $logger): void {
    try {
        $improvements->recover();
    } catch (\Throwable $e) {
        $logger->warning('MemoryProposals left in checking were not recovered', ['error' => $e::class]);
    }
});
$tools->register(new \OpenCCK\App\Agent\Tool\Self\ImprovementProposeTool($improvements));
$chat->useImprovements($improvements);
// spec: brief/self-improvement.md#самоулучшение — /models: the roles, their history and a rollback
$chat->useModelRoles($modelRoles, $providerPauses);
// spec: brief/models.md#списки-категорий-в-клиентском-приложении — /models add|remove|set|up <category> <models>
$chat->useModelLists($modelListEditor);
// spec: brief/channels.md#зеркало-места — /mirror
$chat->useMirrorCommand(new \OpenCCK\App\Service\MirrorCommand($projectRepository));
// spec: brief/operations.md#экспорт-и-импорт-агента — /export: the archive of the agent sealed by the owner's password
$exportAgent = static function (string $password, \Amp\Cancellation $cancellation) use ($postgresAccess, $sandbox, $version): string {
        $example = @file_get_contents(PATH_ROOT . '/.env.example');
        $export = new \OpenCCK\App\Export\AgentExport(
            \OpenCCK\App\Export\ProcessRunner::closure($cancellation),
            $postgresAccess,
            PATH_ROOT . '/storage',
            \OpenCCK\App\Export\AgentExport::env($_ENV, is_string($example) ? $example : ''),
            \OpenCCK\App\Export\AgentExport::commitOf(array_merge($_ENV, getenv()), $version),
            $sandbox === null ? null : static function (string $to, \Amp\Cancellation $c) use ($sandbox): void {
                $sandbox->archive($to, $c);
            },
        );
        return $export->export($password, $cancellation);
};
// spec: brief/models.md#провайдеры-моделей-openrouter-и-openai — /codex: sign in to the owner's ChatGPT subscription
if ($codexSubscription !== null) {
    $chat->useCodex(new \OpenCCK\App\Service\CodexCommands($codexSubscription, $messenger, $logger, static fn() => $modelCatalogModule->reload(\OpenCCK\Domain\Agent\ModelRef::CODEX)));
}
// spec: brief/models.md#подписка-supergrok — /grok: sign in to the owner's SuperGrok subscription
if ($grokSubscription !== null) {
    $chat->useGrok(new \OpenCCK\App\Service\GrokCommands($grokSubscription, $messenger, $logger, static fn() => $modelCatalogModule->reload(\OpenCCK\Domain\Agent\ModelRef::GROK)));
}
// spec: brief/models.md#github-copilot — /copilot: sign in to the owner's GitHub Copilot
if ($copilotSubscription !== null && $vault->enabled()) {
    $chat->useCopilot(new \OpenCCK\App\Service\CopilotCommands($copilotSubscription, $messenger, $logger, static fn() => $modelCatalogModule->reload(\OpenCCK\Domain\Agent\ModelRef::COPILOT)));
}
// spec: brief/models.md#вход-в-kilo-code — /kilo: sign in to the owner's Kilo Code without a key
if ($kiloSubscription !== null) {
    $chat->useKilo(new \OpenCCK\App\Service\KiloCommands($kiloSubscription, $messenger, $logger, static fn(): bool => $llmSettings->key(\OpenCCK\Domain\Agent\ModelRef::KILOCODE) !== null, static fn() => $modelCatalogModule->reload(\OpenCCK\Domain\Agent\ModelRef::KILOCODE)));
}
// spec: brief/models.md#minimax-coding-plan — /minimax: sign in to the owner's MiniMax Coding Plan
if ($minimaxAccount !== null) {
    $chat->useMiniMax(new \OpenCCK\App\Service\MiniMaxCommands($minimaxAccount, $messenger, $logger, static fn() => $modelCatalogModule->reload(\OpenCCK\Domain\Agent\ModelRef::MINIMAX_PLAN)));
}
// spec: brief/models.md#вход-в-подписку-claude — /claude: sign in to the owner's Claude subscription
if ($claudeSubscription !== null) {
    $chat->useClaude(new \OpenCCK\App\Service\ClaudeCommands(
        $claudeSubscription,
        static fn(): bool => \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'CLAUDE_CODE_OAUTH_TOKEN') !== null,
        static fn(): string => $settingsService->current('CLAUDE_CODE_EXTRA_USAGE') ?? 'stop',
        $providerPauses,
        $logger,
        static fn() => $modelCatalogModule->reload(\OpenCCK\Domain\Agent\ModelRef::CLAUDE),
    ));
}
// spec: brief/models.md#google-по-подписке — /antigravity: sign in to the owner's Google Antigravity plan
if ($antigravitySubscription !== null) {
    $chat->useAntigravity(new \OpenCCK\App\Service\AntigravityCommands(
        $antigravitySubscription,
        $providerPauses,
        $logger,
        static fn() => $modelCatalogModule->reload(\OpenCCK\Domain\Agent\ModelRef::ANTIGRAVITY),
    ));
}
// spec: brief/models.md#команда-gemini — /gemini: a key of Google AI Studio checked with Google, kept as the setting of
//       the provider and as the secret of the agent, the MCP of media connected in the shared context
$geminiCommands = new \OpenCCK\App\Service\GeminiCommands(
    static fn(string $key): int => count((new \Mercurius\Llm\ModelCatalog\GeminiCatalog($modelHttp, $key, new \Mercurius\Llm\ModelCatalog\OpenRouterCatalog($modelHttp)))->fetch(new \Amp\TimeoutCancellation(30))),
    static fn(Member $by, string $key): string => $settingsService->set($by, 'GEMINI_API_KEY', $key),
    static function (Member $by, string $key) use ($vault, $mcpManager, $logger): void {
        $vault->putAgent('GEMINI_API_KEY', $key, $by);
        \Amp\async(static function () use ($mcpManager, $logger): void {
            try {
                $mcpManager->secretSaved('GEMINI_API_KEY');
            } catch (\Throwable $e) {
                $logger->warning('MCP connections were not woken after the Gemini key was saved', ['error' => $e::class]);
            }
        });
    },
    $mcpConnect === null ? null : static fn(Member $by): string => $mcpConnect->connect(\OpenCCK\Domain\Agent\WorkContext::GLOBAL, 'gemini-api', $by, true)[1],
    static function () use ($llmSettings, $settingsService, $mcpServers): array {
        $mcp = $mcpServers->find(\OpenCCK\Domain\Agent\WorkContext::GLOBAL, 'gemini-api');
        /** @var mixed $kept .env with the stored settings over it: a key kept in the chat is there before the restart that reads it */
        $kept = $settingsService->overlay()['GEMINI_API_KEY'] ?? null;
        return [
            'connected' => $llmSettings->geminiKey() !== null,
            'stored' => is_string($kept) && $kept !== '',
            'mcp' => $mcp === null ? null : $mcp->status . (trim($mcp->note) === '' ? '' : ' — ' . mb_substr(trim($mcp->note), 0, 300)),
        ];
    },
);
// spec: brief/models.md#тариф-ключа-gemini — /gemini shows the billing of the key, /gemini billing <word> sets it
$geminiCommands->useBilling($geminiBilling, static fn(Member $by, string $value): string => $settingsService->set($by, \OpenCCK\App\Agent\Model\GeminiBilling::SETTING, $value));
$chat->useGemini($geminiCommands);
// spec: brief/models.md#подписка-kimi-code-условия-и-лимиты — /kimi: the state and the quota of the Kimi Code subscription
$kimiKey = $llmSettings->key(\OpenCCK\Domain\Agent\ModelRef::KIMI);
$chat->useKimi(new \OpenCCK\App\Service\KimiCommands(
    $kimiKey === null ? null : new \Mercurius\Llm\Moonshot\KimiCodeUsage($modelHttp, $kimiKey, $version, $llmSettings->kimiCodeBaseUrl),
    $llmSettings->kimiCodeBaseUrl,
    $providerPauses,
));
unset($kimiKey);
// spec: brief/models.md#лимиты-подписки-и-переход-на-модель-категории — one message to the owner per window of a plan,
// and one when a subscription lost its sign-in
$providerPauses->tellWith(static function (string $provider, string $why, int $until, ?string $said = null) use ($messenger, $logger): void {
    $text = \OpenCCK\App\Agent\Model\ProviderPauses::notice($provider, $why, $until, $said);
    \Amp\async(static function () use ($messenger, $logger, $text): void {
        try {
            $messenger->send(new \Mercurius\Messenger\OutgoingMessage(\OpenCCK\App\Service\AgentOwnersBroadcast::AGENT_OWNERS, $text));
        } catch (\Throwable $e) {
            $logger->warning('The notice of a provider off the choice was not sent', ['error' => $e::class]);
        }
    })->ignore();
});
$chat->useExport(new \OpenCCK\App\Export\ExportCommands($exportAgent, $messenger, $logger));
// spec: brief/operations.md#экспорт-и-импорт-агента — /import: the archive checked, the current state sealed, then a restart
$chat->useImport(new \OpenCCK\App\Export\ImportCommands(
    $agentImport,
    $exportAgent,
    static fn() => $restarter->request(),
    $messenger,
    $logger,
    PATH_ROOT . '/storage/import',
    // spec: brief/operations.md#экспорт-и-импорт-агента — /import memory, /import skills: a part of the archive, nothing replaced
    new \OpenCCK\App\Export\PartialImport(
        \OpenCCK\App\Export\ProcessRunner::closure(),
        $memoryStore,
        $memoryProposals,
        $sandbox,
        static function (int $id) use ($members, $policies): ?\OpenCCK\Domain\Agent\SandboxLimits {
            $member = $members->find($id);
            return $member === null ? null : $policies->forMember($member)->sandbox;
        },
    ),
));
// after an import: the working folders back through the executor, and the owner told how it went
if ($imported !== null || $importFailed) {
    \Amp\async(static function () use ($imported, $sandbox, $messenger, $logger): void {
        \Amp\delay(5);
        if ($imported === null) {
            $messenger->send(new OutgoingMessage(\OpenCCK\App\Service\AgentOwnersBroadcast::AGENT_OWNERS, \Mercurius\I18n\t('import.start_failed')));
            return;
        }
        $workspace = $imported['dir'] . '/workspace.tar.gz';
        $state = \Mercurius\I18n\t('import.workspace_none');
        if (is_file($workspace) && filesize($workspace) > 0) {
            $state = \Mercurius\I18n\t('import.workspace_failed');
            for ($try = 0; $sandbox !== null && $try < 12; $try++) {
                try {
                    $sandbox->unarchive($workspace, new \Amp\TimeoutCancellation(3600));
                    $state = \Mercurius\I18n\t('import.workspace_back');
                    break;
                } catch (\Throwable $e) {
                    $logger->warning('Working folders not restored yet', ['error' => $e::class, 'try' => $try]);
                    \Amp\delay(10);
                }
            }
        }
        if ($state !== \Mercurius\I18n\t('import.workspace_failed')) {
            \OpenCCK\App\Export\AgentImport::remove($imported['dir']);
        }
        $messenger->send(new OutgoingMessage(\OpenCCK\App\Service\AgentOwnersBroadcast::AGENT_OWNERS, sprintf(\Mercurius\I18n\t('import.done'), $imported['commit'] === '' ? '?' : substr($imported['commit'], 0, 12), $state)));
    })->ignore();
}
// spec: brief/members.md#несколько-пользователей — the owner passes ownership on by /owner and a card
$agentOwnership = new \OpenCCK\App\Service\AgentOwnershipTransfer($members, $messenger, $agentOwnerDirectory, $logger);
$chat->useAgentOwnership($agentOwnership);
$chat->useRoles($roleCatalog);
// spec: brief/members.md#секреты-проекта — "/secret <project>: …" keeps a secret of a project
$serverCommands->useProjects($projectRepository);
// spec: brief/skills-mcp.md#подключение-установленного-mcp — /mcp connect <name>: the entry is the install's own
if ($mcpConnect !== null) {
    $mcpCommands->useConnect($mcpConnect->connect(...));
}
// spec: brief/skills-mcp.md#одобрение-командой — /mcp on shows an entry the sender has not seen
if ($mcpCards !== null) {
    $mcpCommands->useCard($mcpCards->text(...));
}
// spec: brief/skills-mcp.md#подстановка-секретов — a saved secret wakes the MCP connections that waited for it, in the
//       background: the answer to /secret does not wait for a server to start
$serverCommands->useSecretSaved(static function (string $name) use ($mcpManager, $logger): void {
    \Amp\async(static function () use ($mcpManager, $logger, $name): void {
        try {
            $mcpManager->secretSaved($name);
        } catch (\Throwable $e) {
            $logger->warning('MCP connections were not woken after a secret was saved', ['error' => $e::class]);
        }
    });
});
/** @var OpenCCK\Infrastructure\Repository\PostgresSecretInheritanceRepository $secretInheritance */
// spec: brief/skills-mcp.md#подстановка-секретов — a project of the owner of the agent has no owner id: its owner is the owner of the agent
$serverCommands->useInheritance($secretInheritance, static fn(): ?int => $agentOwnerDirectory->member()?->id);
// spec: brief/agent-loop.md#запреты — bans by command and from a card; a project's owner bans in their project
$banList = new \OpenCCK\App\Agent\BanList($approvalStore, $members, $messenger, $logger, $projectRepository);
$chat->useBans($banList);
// spec: brief/members.md#контекст-беседы-в-личном-чате — /context and its buttons, /ls of the folder of the context
$contextCommands = new \OpenCCK\App\Service\ContextCommands($conversationPlaces, $messenger, $members);
if ($sandbox !== null) {
    $chat->useContexts(
        $contextCommands,
        $conversationPlaces,
        new \OpenCCK\App\Service\FolderTree($sandbox, $projectRepository, static fn(): ?int => $agentOwnerDirectory->member()?->id),
        static fn(\OpenCCK\Domain\Entity\Member $sender): ?\OpenCCK\Domain\Agent\SandboxLimits => $policies->forMember($sender)->sandbox,
        $sandboxHolders,
    );
}
// spec: brief/models.md#усилие-мышления — /effort
$chat->useEffort($effortCommands, $conversations);
// spec: brief/models.md#команды-model-и-effort — /model and the effort of the chat
$chat->useChatChoices($chatChoices);
// spec: brief/members.md#обзор-владельца-агента
$chat->useOverview(new \OpenCCK\App\Service\AgentOwnerOverview($members, $projectRepository, $jobRepository, $policies, $approvalStore, $scheduler, $vault, $mailboxNames, $placeStreams, $projectPolicy));
$chat->useStreams(new \OpenCCK\App\Peer\StreamCommands($placeStreams, $members, $logger, $projectRepository));
// spec: brief/members.md#экспорт-и-импорт-проекта — a project moves to another instance as a sealed file
// spec: brief/connections.md#регистрация-машины — /machine
$chat->useMachines($machineCommands);
// spec: brief/servers.md#ключи-ssh-в-песочнице — one's own key file goes into ~/.ssh past the model
// spec: brief/agent-loop.md#службы-песочницы — /daemons: the daemons of the member's contexts
if ($daemonSupervisor !== null && $daemonRepository !== null) {
    if ($daemonEndpoint !== null) {
        $chat->useDaemonEndpoint($daemonEndpoint);
    }
    $daemonCommands = new \OpenCCK\App\Service\DaemonCommands($daemonRepository, $daemonSupervisor, $projectRepository);
    $chat->useDaemons($daemonCommands);
}
if ($sandbox !== null && $sshKeys !== null) {
    $chat->useSshKeys(new \OpenCCK\App\Service\SshKeyCommands($messenger, $sandbox, $sshKeys, static fn(\OpenCCK\Domain\Entity\Member $sender): ?\OpenCCK\Domain\Agent\SandboxLimits => $policies->forMember($sender)->sandbox));
}
$chat->useProjectArchives(new \OpenCCK\App\Export\ProjectArchiveCommands(
    (new \OpenCCK\App\Export\ProjectArchive(
        $projectRepository,
        $projectPolicyStore,
        $projectPrefs,
        $approvalStore,
        $jobRepository,
        $members,
        PATH_ROOT . '/storage/app/exports',
        $sandbox,
        static function (int $id) use ($members, $policies): ?\OpenCCK\Domain\Agent\SandboxLimits {
            $member = $members->find($id);
            return $member === null ? null : $policies->forMember($member)->sandbox;
        },
        $mailboxNames,
        $vault,
        $projectLinks,
        $projectPolicy,
        $scheduler,
    ))->useHomeMessenger($homeMessenger),
    $projectRepository,
    $messenger,
    $logger,
    PATH_ROOT . '/storage/app/import',
));
// spec: brief/members.md#свои-роли — a holder of reports does not see the private chats of others
$chat->useRunVisibility(static function (int $runId, Member $viewer) use ($runs, $conversations): bool {
    $run = $runs->find($runId);
    $meta = $run === null ? null : $conversations->meta($run->conversationId);
    return $run !== null && $meta !== null && ($run->memberId === $viewer->id || \OpenCCK\App\Service\PlaceKind::shared($meta->chatId));
});
if (!(new \OpenCCK\App\Job\Initiative($jobRepository, $agentOwnerZone, title: 'self-review', promptKey: 'job.self_review.prompt'))->sync($apiAgentOwner, $homeMessenger, $agentOwnerDirectory->chatId(), \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'TRACE_REVIEW_SCHEDULE') ?? '')) {
    $logger->warning('TRACE_REVIEW_SCHEDULE is not a schedule (daily:HH:MM, every:<minutes>, weekly:...)');
}
// spec: brief/members.md#удаление-проекта — `/project delete`: the question and its buttons
$projectRemovalCards = new \OpenCCK\App\Service\ProjectRemovalCards($projectRepository, $messenger, static fn(\OpenCCK\Domain\Project\Project $project): string => $projectEditTool->delete($project, false)->content, $logger);
$projectCommands->useRemoval($projectRemovalCards);
// spec: brief/scheduler.md#репозиторий-папки-проекта — `/project git on|off`
if ($sandbox !== null) {
    $projectCommands->useGit(new \OpenCCK\App\Agent\Sandbox\FolderGit($sandbox), static function (\OpenCCK\Domain\Project\Project $project) use ($members, $policies, $agentOwnerDirectory, $sandboxHolders): ?array {
        $keeper = $project->ownerId === null ? $agentOwnerDirectory->member() : $members->find($project->ownerId);
        $limits = $keeper === null ? null : $policies->forMember($keeper)->sandbox;
        $holder = $sandboxHolders->forProject($project);
        return $holder === null || $limits === null ? null : [$holder, $limits];
    });
}
$presses = new CallbackRouter($messenger, $agentOwnerDirectory, [\OpenCCK\App\Improve\Improvements::PREFIX => $improvements, 'ap' => $approvals, 'pg' => $approvals, 'gn' => $approvals, \OpenCCK\App\Agent\BanList::PREFIX => $banList, 'pv' => $visitors, \OpenCCK\App\Peer\AgentKnocks::PREFIX => $agentKnocks, \OpenCCK\App\Machine\MachineCards::PREFIX => $machineCards, \OpenCCK\App\Machine\MachineSkillCards::PREFIX => $machineSkillCards, \OpenCCK\App\Machine\MachineMcpCards::PREFIX => $machineMcpCards, \OpenCCK\App\Machine\MachineWatchCards::PREFIX => $machineWatchCards, 'gr' => $groupGate, MemoryCards::PREFIX => $memoryCards, MemoryCards::FORGET => $memoryCards, ...($rulesNotice === null ? [] : [\OpenCCK\App\Agent\MemoryRulesNotice::PREFIX => $rulesNotice]), HostKeyCards::PREFIX => $hostKeyCards, ...($mcpCards === null ? [] : [\OpenCCK\App\Mcp\McpEntryCards::PREFIX => $mcpCards]), \OpenCCK\App\Mcp\McpElicitations::PREFIX => $mcpElicitations, \OpenCCK\App\Agent\ChoiceQuestions::PREFIX => $choiceQuestions, \OpenCCK\App\Service\AgentOwnershipTransfer::PREFIX => $agentOwnership, \OpenCCK\App\Service\ProjectTransfers::PREFIX => $projectTransfers, \OpenCCK\App\Service\ContextCommands::PREFIX => $contextCommands, \OpenCCK\App\Service\ProjectRemovalCards::PREFIX => $projectRemovalCards, \OpenCCK\App\Service\AccountLinks::PREFIX => $accountLinks, \OpenCCK\App\Agent\RunFeedback::PREFIX => new \OpenCCK\App\Agent\RunFeedback($runs, $members, $runFeedbackStore, $messenger, $logger), ...($botLogin === null ? [] : [\OpenCCK\App\Api\BotLogin::PREFIX => $botLogin])], ['p' . $apiAgentOwner->id], [\OpenCCK\App\Api\BotLogin::PREFIX, \OpenCCK\App\Agent\RunFeedback::PREFIX, MemoryCards::PREFIX, \OpenCCK\App\Mcp\McpElicitations::PREFIX, \OpenCCK\App\Agent\ChoiceQuestions::PREFIX, 'pv', \OpenCCK\App\Agent\BanList::PREFIX, \OpenCCK\App\Service\ProjectTransfers::PREFIX, \OpenCCK\App\Agent\MemoryRulesNotice::PREFIX, \OpenCCK\App\Service\ContextCommands::PREFIX]);

$botId = (int) explode(':', $telegram->token(), 2)[0];
$parser = new UpdateParser($botId, allowBots: true);
// spec: brief/channels.md#мессенджер-необязательные-возможности-и-разрезанные-тексты — a text Telegram split at 4096 characters is glued back (2 s, as hermes)
// spec: brief/internet.md#несколько-файлов-сразу — files sent together are one message: each waits a second for the next
$dispatcher = new ChatDispatcher($chat, $logger, callbacks: $presses, memberships: new \OpenCCK\App\Service\MembershipRouter([$groupGate, $publicChannelRegistry]), posts: $publicChannelRegistry, splitDelay: 2.0, filesDelay: 1.0, filesLimit: \OpenCCK\App\Agent\Media\AttachmentIntake::MAX_FILES);
// spec: brief/agent-loop.md#серия-сообщений — a run waits for what the same person has already sent
$runQueue->useArrivals(static fn(\Mercurius\Messenger\IncomingMessage $m): bool => $dispatcher->awaited($m->chatId, $m->userId, $m->threadId));
// spec: brief/channels.md#мессенджер-необязательные-возможности-и-разрезанные-тексты — updates taken are kept a day in the database:
// a redelivery after a restart is not run twice
$seenUpdates = new \OpenCCK\Infrastructure\Repository\PostgresSeenUpdates($db);
$deduplicator = new Deduplicator(firstSeen: $seenUpdates->fresh(...));
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(3600, static function () use ($seenUpdates): void {
    try {
        $seenUpdates->prune();
    } catch (\Throwable) {
    }
}));
