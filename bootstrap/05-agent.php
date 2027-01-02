<?php

declare(strict_types=1);

/**
 * The agent: runs, tools, the sandbox, tracing, approvals, media models, the browser and the agent loop.
 *
 * A part of the start of the agent: bootstrap/index.php includes the parts in order, in one scope. A part reads what the parts
 * before it made and leaves what it makes to the parts after it.
 */

use Mercurius\Messenger\Telegram\TelegramMessenger;
use OpenCCK\App\Agent\AgentLoop;
use OpenCCK\App\Agent\ApprovalService;
use OpenCCK\App\Agent\Context\ContextCompactor;
use OpenCCK\App\Agent\Model\FallbackModels;
use OpenCCK\App\Agent\SpendGuard;
use OpenCCK\App\Agent\Tool\Agents\SetMemberPolicyTool;
use OpenCCK\App\Agent\Tool\Files\ListFilesTool;
use OpenCCK\App\Agent\Tool\Files\ReadFileTool;
use OpenCCK\App\Agent\Tool\Files\WriteFileTool;
use OpenCCK\App\Agent\Tool\Guard\AddressGuard;
use OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool;
use OpenCCK\App\Agent\Tool\Self\SetModelRoleTool;
use OpenCCK\App\Agent\Tool\ToolExecutor;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use OpenCCK\App\Agent\Tool\Web\BrowserTool;
use OpenCCK\App\Agent\Tool\Web\HttpRequestTool;
use OpenCCK\App\Agent\Tool\Web\WebReadTool;
use OpenCCK\App\Agent\Tool\Web\WebSearchTool;
use OpenCCK\App\Agent\Trace\Tracer;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\App\Web\TextExtractor;
use OpenCCK\Infrastructure\Browser\BrowserClient;
use OpenCCK\Infrastructure\Http\HttpClients;
use OpenCCK\Infrastructure\Repository\PostgresApprovalRepository;
use OpenCCK\Infrastructure\Repository\PostgresConversationRepository;
use OpenCCK\Infrastructure\Repository\PostgresPolicyRepository;
use OpenCCK\Infrastructure\Repository\PostgresProjectRepository;
use OpenCCK\Infrastructure\Repository\PostgresRunRepository;
use OpenCCK\Infrastructure\Repository\PostgresTraceRepository;
use OpenCCK\Infrastructure\Repository\PostgresTranscriptRepository;
use OpenCCK\Infrastructure\Sandbox\HttpSandboxClient;

/**
 * Made by the parts before this one:
 *
 * @var OpenCCK\App\Service\DailyCleanup $dailyCleanup
 * @var OpenCCK\App\Settings\SettingsService $settingsService
 * @var OpenCCK\App\Agent\Model\ChatModels $chatModels
 * @var OpenCCK\App\Service\ChatChoices $chatChoices
 * @var OpenCCK\App\Agent\Model\ProviderPauses $providerPauses
 * @var string $claudeUrl
 * @var string|null $claudeToken
 * @var string $antigravityUrl
 * @var string|null $antigravityToken
 * @var OpenCCK\Infrastructure\Config\AgentSettings $agentSettings
 * @var Mercurius\Messenger\RoutingMessenger $messenger
 * @var array<string, Mercurius\Llm\LlmClient> $clients
 * @var Amp\Postgres\PostgresConnectionPool $db
 * @var OpenCCK\Infrastructure\Config\VaultSettings $vaultSettings
 * @var OpenCCK\Infrastructure\Llm\ProviderRouter $llm
 * @var OpenCCK\App\Agent\Model\CallCost $callCost
 * @var OpenCCK\Infrastructure\Repository\PostgresLlmCallRepository $llmCalls
 * @var OpenCCK\Infrastructure\Config\LlmSettings $llmSettings
 * @var OpenCCK\App\Agent\Model\ModelLists $modelLists
 * @var Monolog\Logger $logger
 * @var OpenCCK\Infrastructure\Repository\PostgresModelCatalogRepository $modelCatalog
 * @var Amp\Http\Client\HttpClient $modelHttp
 * @var OpenCCK\App\Agent\Model\ModelRoles $modelRoles
 * @var OpenCCK\App\Agent\Model\ProviderRegistry $providerRegistry
 * @var OpenCCK\App\Agent\Model\ModelListEditor $modelListEditor
 * @var OpenCCK\App\Agent\Model\ModelRouter $modelRouter
 * @var string|null $openAiKey
 * @var string|null $openRouterKey
 * @var OpenCCK\Domain\Entity\Member $configAgentOwner
 * @var string $homeMessenger
 * @var OpenCCK\App\Service\AgentOwnerDirectory $agentOwnerDirectory
 * @var OpenCCK\Infrastructure\Repository\PostgresMemberRepository $members
 * @var OpenCCK\Infrastructure\Repository\PostgresRoutingDecisionRepository $routingDecisions
 * @var OpenCCK\Infrastructure\Config\SandboxSettings $sandboxSettings
 * @var OpenCCK\Infrastructure\Config\TelegramSettings $telegram
 * @var Amp\Http\Client\HttpClient $telegramHttp
 * @var OpenCCK\App\Vault\Vault $vault
 * @var list<string> $connectedMessengers
 * @var non-empty-string $version
 */

// Agent: runs, tools, scheduler.
// spec: brief/agent-loop.md#начало-истории — before any message is taken: conversations opened under the window keep the
//       beginning they have now
$conversations = new PostgresConversationRepository($db, $llmSettings->historyPinned);
// spec: brief/connections.md#текущий-каталог-оболочки — the folder a command starts in when its call names none
$shellFolderRepository = new \OpenCCK\Infrastructure\Repository\PostgresShellFolderRepository($db);
$shellFolders = new \OpenCCK\App\Agent\Shell\ShellFolders($shellFolderRepository, $logger);
$dailyCleanup->add('shell_folders', static fn() => $shellFolderRepository->prune(\OpenCCK\App\Agent\Shell\ShellFolders::DAYS));
if ($llmSettings->historyPinned) {
    $logger->info('History starts pinned', ['conversations' => $conversations->pinHistoryStarts($llmSettings->historyLimit)]);
}
// spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия — the limits of a conversation: its project's, its member's
//       in a private chat, the agent's; read at each check, a change works at once
$contextLimitRepository = new \OpenCCK\Infrastructure\Repository\PostgresContextLimitRepository($db);
$contextProjects = new \OpenCCK\Infrastructure\Repository\PostgresProjectRepository($db);
$contextLimits = new \OpenCCK\App\Agent\Context\ContextLimits(
    $contextLimitRepository,
    $conversations,
    static fn(\OpenCCK\Domain\Agent\ConversationMeta $meta): ?int => $contextProjects->active($meta->messenger, $meta->chatId, $meta->threadId)?->id,
    static function () use ($settingsService): array {
        $tokens = (int) ($settingsService->current('CONTEXT_MAX_TOKENS') ?? '0');
        $percent = (int) ($settingsService->current('CONTEXT_COMPACT_PERCENT') ?? '0');
        return [$tokens >= \OpenCCK\App\Agent\Context\ContextLimits::MIN_TOKENS ? $tokens : null, $percent >= \OpenCCK\App\Agent\Context\ContextLimits::MIN_PERCENT && $percent <= \OpenCCK\App\Agent\Context\ContextLimits::MAX_PERCENT ? $percent : null];
    },
);
// spec: brief/agent-loop.md#уровни-точки-сжатия — the point of a conversation by its levels: the chat, the project, the member, the agent
$chatCompactionStore = new \OpenCCK\Infrastructure\Repository\PostgresChatCompactionPointRepository($db);
$contextPoints = new \OpenCCK\App\Agent\Context\ContextPoints(
    $contextLimits,
    $contextLimitRepository,
    $conversations,
    static fn(\OpenCCK\Domain\Agent\ConversationMeta $meta): ?int => $contextProjects->active($meta->messenger, $meta->chatId, $meta->threadId)?->id,
    static function () use ($settingsService): array {
        $ceiling = (int) ($settingsService->current('CONTEXT_POINT_CEILING') ?? '0');
        return [\OpenCCK\App\Agent\Context\CompactionPoint::parse($settingsService->current('CONTEXT_POINT') ?? ''), $ceiling > 0 ? $ceiling : null];
    },
    $chatCompactionStore,
);
$pointReport = new \OpenCCK\App\Agent\Context\PointReport(
    $contextPoints,
    static function (int $conversation) use ($conversations, $chatChoices, $llmCalls, $modelRoles): string {
        $meta = $conversations->meta($conversation);
        return ($meta === null ? null : $chatChoices->model($meta->messenger, $meta->chatId, $meta->threadId) ?? $meta->model)
            ?? $llmCalls->lastPrompt($conversation)['model'] ?? (string) $modelRoles->model(\OpenCCK\Domain\Agent\ModelRole::MAIN);
    },
    $modelRouter->window(...),
    $modelRouter->fullWindow(...),
    $modelRouter->knowsWindow(...),
    static fn(int $conversation): ?array => $llmCalls->lastPrompt($conversation),
);
$chatCompaction = new \OpenCCK\App\Agent\Context\ChatCompactionPoints($chatCompactionStore, $pointReport, $chatModels->told(...), $logger);
$levelPoints = new \OpenCCK\App\Agent\Context\LevelPoints($contextLimitRepository, $pointReport, $llmSettings->contextWindow);
$runs = new PostgresRunRepository($db);
$runMessages = new \OpenCCK\Infrastructure\Repository\PostgresRunMessageRepository($db);
$deliveryRepository = new \OpenCCK\Infrastructure\Repository\PostgresAnswerDeliveryRepository($db);
$transcript = new PostgresTranscriptRepository($db);
// spec: brief/members.md#свои-роли — the owner's list of roles: titles, order, permissions, templates
$roleCatalog = new \OpenCCK\App\Service\RoleCatalog(new \OpenCCK\Infrastructure\Repository\PostgresRoleRepository($db));
// spec: brief/members.md#свои-роли — a change of the roles never leaves the agent without an owner
$roleCatalog->useAgentOwners(static fn(array $roles): int => $members->countActivePeople($roles));
$roleCatalog->useAgents(static fn(string $role): bool => array_filter($members->all(), static fn(\OpenCCK\Domain\Entity\Member $m): bool => $m->isAgent() && $m->role->value === $role) !== []);
$roleCatalog->load();
$policies = new PolicyService(new PostgresPolicyRepository($db), $agentSettings->agentOwnerLimits(), $sandboxSettings->agentOwnerLimits(), $roleCatalog->template(...));
$addressGuard = new AddressGuard();
$tools = new ToolRegistry();
// spec: brief/skills-mcp.md#как-приложение-видит-сервисы — module services from .env; a tool of a module only while its service is up,
// checked at start and once a minute
// spec: brief/channels.md#здоровье-локального-сервера-bot-api — the local Bot API is a module checked by its bot; after a fall
//       of two minutes or more the owner hears that buttons and messages of that time may not have arrived
$serviceModules = new \OpenCCK\Infrastructure\Services\ServiceModules(HttpClients::create(), $logger, static function (string $module, float $seconds) use ($messenger, $logger): void {
    if ($module !== 'telegram-api' || $seconds < 120) {
        return;
    }
    $logger->notice('The local Bot API is back', ['seconds' => (int) $seconds]);
    try {
        $messenger->send(new \Mercurius\Messenger\OutgoingMessage(\OpenCCK\App\Service\AgentOwnersBroadcast::AGENT_OWNERS, sprintf(\Mercurius\I18n\t('app.bot_api_back'), max(1, (int) round($seconds / 60.0)))));
    } catch (\Throwable $e) {
        $logger->warning('The notice of the Bot API return was not sent', ['error' => $e::class]);
    }
});
if ($telegram->apiUrl !== null) {
    $serviceModules->probe('telegram-api', (new \OpenCCK\Infrastructure\Services\BotApiProbe($telegramHttp, $telegram->apiUrl, $telegram->token()))(...));
}
$serviceModules->add(\OpenCCK\Infrastructure\Media\VideoService::MODULE, \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'MEDIA_VIDEO_URL') ?? 'http://media-video:8091', \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'MEDIA_VIDEO_TOKEN'));
$serviceModules->add(\OpenCCK\Infrastructure\Media\DocsService::MODULE, \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'MEDIA_DOCS_URL') ?? 'http://media-docs:8092', \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'MEDIA_DOCS_TOKEN'));
// spec: brief/internet.md#сервис-whisper-без-настройки — speech recognition on this host: used while it answers
// spec: brief/internet.md#сервис-nemotron-без-настройки — and speech recognised while it is spoken
$speechModuleTokens = [];
foreach (array_keys(\OpenCCK\Infrastructure\Config\MediaSettings::MODULES) as $speechModule) {
    $speechModuleTokens[$speechModule] = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, strtoupper($speechModule) . '_TOKEN');
    $serviceModules->add($speechModule, \OpenCCK\Infrastructure\Config\MediaSettings::moduleUrl($_ENV, $speechModule), $speechModuleTokens[$speechModule]);
}
// spec: brief/models.md#локальные-модели — local models of the owner: /health of llama-server is 200 once the model is loaded
$serviceModules->add('llama', rtrim((string) preg_replace('~/v1/?$~', '', \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'LLAMA_URL') ?? 'http://llama:8080'), '/'), \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'LLAMA_TOKEN'));
// spec: brief/models.md#сервис-claude-code-и-шлюз-допуска — the module of the Claude subscription: its health is the health of the CLI
$serviceModules->add(\OpenCCK\Infrastructure\Llm\Claude\ClaudeSubscription::MODULE, $claudeUrl, $claudeToken);
// spec: brief/models.md#google-по-подписке — the module of the Google Antigravity plan: its health is the health of the CLI
$serviceModules->add(\OpenCCK\Infrastructure\Llm\Antigravity\AntigravitySubscription::MODULE, $antigravityUrl, $antigravityToken);
$docsService = new \OpenCCK\Infrastructure\Media\DocsService(HttpClients::create(), $serviceModules);
// spec: brief/internet.md#сервис-voiceprint-без-настройки — who speaks and whose voice: used while it answers
$serviceModules->add(\OpenCCK\Infrastructure\Media\VoiceprintService::MODULE, \OpenCCK\Infrastructure\Config\MediaSettings::moduleUrl($_ENV, \OpenCCK\Infrastructure\Media\VoiceprintService::MODULE), \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'VOICEPRINT_TOKEN'));
$voiceprintService = new \OpenCCK\Infrastructure\Media\VoiceprintService(
    HttpClients::create(),
    $serviceModules,
    // the owner turns the voices off by /set MEDIA_SPEAKERS off, without stopping the module
    static fn(): bool => \OpenCCK\Infrastructure\Media\VoiceprintService::enabledBy($settingsService->current('MEDIA_SPEAKERS')),
);
$tools->withServices($serviceModules->up(...));
\Revolt\EventLoop::unreference(\Revolt\EventLoop::defer(static function () use ($serviceModules): void {
    $serviceModules->check();
}));
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(60, static function () use ($serviceModules): void {
    $serviceModules->check();
}));
// spec: brief/agent-loop.md#dns-при-vless — the web tools (http_request, web_read, skill downloads, watched pages) go
//      directly unless the owner sends them through the tunnel: then they resolve by DNS over HTTPS through it and dial
//      the checked address; without VLESS_URI the word vless is told in the journal and the tools stay direct
$webToolsTunnel = strtolower(trim(\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'WEB_TOOLS_ROUTE') ?? 'direct')) === 'vless';
if ($webToolsTunnel && $llmSettings->routeUri() === null) {
    $logger->warning('WEB_TOOLS_ROUTE=vless without VLESS_URI: the web tools stay direct');
    $webToolsTunnel = false;
}
$webGuard = $webToolsTunnel
    ? new AddressGuard((new \OpenCCK\Infrastructure\Http\DohResolver(HttpClients::dohFetch($modelHttp)))(...), null, AddressGuard::localResolver())
    : $addressGuard;
$webHttp = static fn(): \Amp\Http\Client\HttpClient => $webToolsTunnel
    ? HttpClients::tunnelled((string) $llmSettings->routeUri(), $webGuard, $logger)
    : HttpClients::guarded($addressGuard);
// spec: brief/agent-loop.md#владелец-агента-решает-обо-всём — a host the owner allowed is dialled through a guard that lets it alone in;
//      it is of this network, so it is reached directly, by the local DNS, even with the web tools in the tunnel
$guardedClient = static fn(AddressGuard $guard): \Amp\Http\Client\HttpClient => HttpClients::guarded($guard->local());
// spec: brief/servers.md#вход-по-логину-и-паролю — cookies of http_request live with the project of the conversation,
//       else with the member, like browser profiles
$httpCookieProjects = new PostgresProjectRepository($db);
$httpCookieScope = static function (\OpenCCK\App\Agent\Tool\ToolContext $context) use ($conversations, $httpCookieProjects): string {
    $meta = $conversations->meta($context->conversationId);
    $project = $meta === null ? null : $httpCookieProjects->active($meta->messenger, $meta->chatId, $meta->threadId);
    return $project === null ? 'p' . $context->member->id : 'project:' . $project->id;
};
// spec: brief/members.md#ресурсы-проекта — the project of a chat, for those who may change things in it: its secrets serve them
$runCommandTool = null;
$gitTool = null;
$browserTool = null;
$browserClient = null;
$secretProjectOf = static function (int $conversationId, \OpenCCK\Domain\Entity\Member $sender) use ($conversations, $httpCookieProjects): ?int {
    $meta = $conversations->meta($conversationId);
    $project = $meta === null ? null : $httpCookieProjects->active($meta->messenger, $meta->chatId, $meta->threadId);
    if ($project === null) {
        return null;
    }
    return $project->levelOf($sender, $httpCookieProjects->memberLevel($project->id, $sender->id))?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true ? $project->id : null;
};
$tools->register($httpRequestTool = new HttpRequestTool($webHttp(), $webGuard, $vault, $guardedClient, new \OpenCCK\Infrastructure\Repository\PostgresHttpCookieRepository($db), $httpCookieScope,
    $secretProjectOf,
    $members,
));
// spec: brief/internet.md#как-сделано-поиск-чтение-и-браузер — pages as text; search by the model's web search on OpenRouter
$tools->register(new WebReadTool($webHttp(), $webGuard, new TextExtractor(), $guardedClient));
// spec: brief/members.md#решения-владельца-о-правах — search providers in the order of SEARCH_PROVIDERS
// spec: brief/models.md#модели-поиска — the models of the search are of the providers with a key and a web search
$searchKeys = [\OpenCCK\Domain\Agent\ModelRef::OPENROUTER => $llmSettings->openRouterKey(), \OpenCCK\Domain\Agent\ModelRef::GEMINI => $llmSettings->geminiKey(), \OpenCCK\Domain\Agent\ModelRef::OPENAI => $llmSettings->openAiKey()];
[$webSearch, $searchSkipped, $searchEach] = \OpenCCK\Infrastructure\Config\SearchSettings::build($_ENV, $modelHttp, $searchKeys);
if ($searchSkipped !== []) {
    $logger->warning('Search providers without settings are skipped', ['providers' => $searchSkipped]);
}
$webSearchTool = new WebSearchTool($webSearch, $searchEach, array_map('\Mercurius\I18n\t', \OpenCCK\Infrastructure\Config\SearchSettings::ABOUT));
$webSearchTool->useAccounting($llmCalls, $runs, $callCost);
// spec: brief/models.md#когда-список-начинает-действовать — the list of the search works at once: the search is built again when
//      the list changes, and the tool is offered while there is a search
$webSearchTool->follow(static function () use ($modelLists, $modelHttp, $searchKeys, &$webSearch, &$searchEach): array {
    /** @var ?string $built the list the search was built for */
    static $built = null;
    $list = implode(',', $modelLists->other('search'));
    if ($built !== null && $built !== $list) {
        try {
            [$webSearch, , $searchEach] = \OpenCCK\Infrastructure\Config\SearchSettings::build(['WEB_SEARCH_MODELS' => $list] + $_ENV, $modelHttp, $searchKeys);
        } catch (\OpenCCK\Infrastructure\Config\ConfigException) {
            // settings that do not build: the search of before stays
        }
    }
    $built = $list;
    return [$webSearch, $searchEach];
});
$tools->register($webSearchTool);
// spec: brief/members.md#выдача-прав-и-владение — rights are given only in the owner's private chat: the owner's own
//      chat in a messenger or over the WebSocket API, not a group, a channel, a job or a peer's task
$agentOwnerPrivateChat = static function (int $conversationId) use ($conversations, $connectedMessengers): bool {
    $meta = $conversations->meta($conversationId);
    return $meta !== null && in_array($meta->messenger, $connectedMessengers, true) && !\OpenCCK\App\Service\PlaceKind::shared($meta->chatId);
};
$tools->register(new SetMemberPolicyTool($members, $policies, $agentOwnerPrivateChat));
// spec: brief/network.md#участник-просит-инструмент — a member without a tool asks the owner for it
$requestTool = new \OpenCCK\App\Agent\Tool\Agents\RequestToolTool($tools, $policies);
$tools->register($requestTool);
// spec: brief/internet.md#как-влияют-пользователи — the owner's media models and principles, each member's own way with files
$mediaSettings = \OpenCCK\Infrastructure\Config\MediaSettings::fromEnv($_ENV);
$mediaSettings->useLocal(static fn(string $module): bool => $serviceModules->up($module));
$modelListEditor->useLocalSpeech($mediaSettings->localSpeech(...));
// spec: brief/internet.md#сервис-whisper-без-настройки — the module is a provider of its model while it answers: seen in
//       the list of providers and given to peers like any model
$syncModuleProviders = static function () use ($providerRegistry, $mediaSettings, $serviceModules): void {
    foreach ($mediaSettings->localModels() as $module => $model) {
        \OpenCCK\App\Agent\Model\ModuleProviders::sync($providerRegistry, $module, $model, $serviceModules->up($module), \Mercurius\I18n\t('model.registry.' . $module . '_about'));
    }
};
\Revolt\EventLoop::unreference(\Revolt\EventLoop::delay(5, $syncModuleProviders));
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(15, $syncModuleProviders));
// spec: brief/models.md#когда-список-начинает-действовать — the lists of media work at once
$mediaSettings->follow(static fn(string $kind): array => $modelLists->other($kind));
// spec: brief/models.md#модель-чата-по-категориям — a chat may be given a model of each category; its calls try it first
$chatModels->useCategories($mediaSettings->models(...));
$mediaSettings->useChatChoice($chatModels->chosenFor(...));
$mediaPrefs = new \OpenCCK\App\Agent\Media\MediaPrefs(new \OpenCCK\Infrastructure\Repository\PostgresMediaPrefRepository($db), $mediaSettings);
$tools->register(new \OpenCCK\App\Agent\Tool\Files\MediaPrefsTool($mediaPrefs));
/** @var \OpenCCK\Infrastructure\Repository\PostgresPeerRepository|null $peerRepository set below */
$peerRepository = null;
/** @var (\Closure(int): void)|null $memberLeft ends the connections of a member who is no longer active; set in 11-http */
$memberLeft = null;
$tools->register(new \OpenCCK\App\Agent\Tool\Agents\MembersTool($members, $policies, static function () use (&$peerRepository): array {
    return $peerRepository?->keys() ?? [];
}, $agentOwnerPrivateChat, static function (int $member) use (&$memberLeft): void {
    if ($memberLeft !== null) {
        ($memberLeft)($member);
    }
}));
$tools->register(new SetModelRoleTool($modelRoles, $providerPauses));
// spec: brief/models.md#кто-меняет-списки — the agent changes the lists of models at the owner's word
// spec: brief/models.md#каталог-провайдеров-для-агента — and reads what they are chosen from
$tools->register(new \OpenCCK\App\Agent\Tool\Self\ModelListTool($modelListEditor, new \OpenCCK\App\Agent\Model\ModelCatalogView($modelCatalog, $modelRoles->builtin(...), $providerPauses, $providerRegistry, static function () use ($modelLists): array {
    $placed = [];
    foreach (array_keys(\OpenCCK\App\Agent\Model\ModelLists::TEXT) as $role) {
        $placed[$role] = array_map('strval', $modelLists->of($role));
    }
    $placed['fallback'] = array_map('strval', $modelLists->fallback());
    foreach (array_keys(\OpenCCK\App\Agent\Model\ModelLists::OTHER) as $category) {
        $placed[$category] = $modelLists->other($category);
    }
    return $placed;
}), new \OpenCCK\App\Agent\Model\ModelChainCheck($modelLists, $modelRoles->providers(...), $modelCatalog, $clients, $providerPauses)));
// Sandbox: commands and files of the agent; off without SANDBOX_TOKEN.
$sandboxToken = $sandboxSettings->token();
$sandbox = $sandboxToken === null ? null : new HttpSandboxClient(HttpClients::create(), $sandboxSettings->url, $sandboxToken, new \OpenCCK\Infrastructure\Sandbox\CommandSlots());
/** @var \OpenCCK\App\Peer\A2aServer|null $a2aServer set below: the client asks it who answers a peer, send_file answers a task */
$a2aServer = null;
$checkpoints = $sandbox === null ? null : new \OpenCCK\App\Agent\Sandbox\Checkpoints($sandbox, $logger);
$recipients = new \OpenCCK\App\Agent\Tool\Messaging\Recipients($members, $homeMessenger);
$sshKeys = null;
// spec: brief/client-app.md#автор-коммитов-участника
$gitPeople = new \OpenCCK\Infrastructure\Repository\PostgresGitPersonRepository($db);
$repoFolders = null;
$resultStore = null;
// spec: brief/internet.md#приём — a reply to a file the agent sent names its path, not one more copy
$sentFileRepository = new \OpenCCK\Infrastructure\Repository\PostgresSentFileRepository($db);
$sentFiles = $sandbox === null ? null : new \OpenCCK\App\Agent\Media\SentFiles($sentFileRepository, $sandbox, $logger);
if ($sandbox !== null && $checkpoints !== null) {
    $tools->register(new \OpenCCK\App\Agent\Tool\Files\CheckpointTool($sandbox, $checkpoints));
    // spec: brief/agent-loop.md#файлы-результатов — long results lie in the folder of the member, with a register of where they came from
    $resultFiles = new \OpenCCK\Infrastructure\Repository\PostgresResultFileRepository($db);
    $resultStore = new \OpenCCK\App\Agent\Tool\ResultStore($sandbox, $resultFiles, $logger, static fn(int $run): ?string => $runs->find($run)?->outside);
    $resultCleaner = new \OpenCCK\App\Agent\Tool\ResultCleaner($members, $policies, $sandbox, $resultFiles, $logger, $sentFileRepository);
    // by what is old, not by a day since the start: a timer of a day never comes between restarts
    $cleanResults = static function () use ($resultCleaner, $logger): void {
        try {
            $resultCleaner->run();
        } catch (Throwable $e) {
            $logger->warning('Results were not cleaned', ['error' => $e::class]);
        }
    };
    \Revolt\EventLoop::unreference(\Revolt\EventLoop::delay(600, $cleanResults));
    \Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(21600, $cleanResults));
    $tools->register(new ReadFileTool($sandbox, $resultStore));
    $tools->register(new ListFilesTool($sandbox));
    $tools->register(new \OpenCCK\App\Agent\Tool\Files\SearchFilesTool($sandbox));
    $writeFile = new WriteFileTool($sandbox);
    $tools->register($writeFile);
    $tools->register($runCommandTool = new RunCommandTool($sandbox, $agentSettings->toolTimeout));
    $runCommandTool->useShellFolders($shellFolders);
    // spec: brief/scheduler.md#git-с-доступом-из-хранилища — git with a token of the vault in the environment of one command
    // spec: brief/servers.md#ключи-ssh-в-песочнице — keys of the member's ~/.ssh, the private part stays in the sandbox
    $sshKeys = new \OpenCCK\Infrastructure\Repository\PostgresSshKeyRepository($db);
    $tools->register($gitTool = new \OpenCCK\App\Agent\Tool\Sandbox\GitTool($sandbox, $sandbox, $vault, $agentSettings->toolTimeout, $sshKeys));
    // spec: brief/client-app.md#автор-коммитов-участника — a commit the agent makes has the name of the member who asked
    $commitIdentity = new \OpenCCK\App\Agent\Sandbox\CommitIdentity($gitPeople);
    $gitTool->useIdentity($commitIdentity);
    $runCommandTool->useIdentity($sandbox, $commitIdentity);
    $tools->register(new \OpenCCK\App\Agent\Tool\Sandbox\SshKeyTool($sandbox, $sandbox, $sshKeys, $vault));
    // spec: brief/agent-loop.md#разрешение-на-папку-скриптов — a grant of the scripts of a folder of a repository, checked
    //       against the remote branch by the application
    $remoteRepo = new \OpenCCK\App\Agent\Grants\RemoteRepo(logger: $logger);
    $repoFolders = new \OpenCCK\App\Agent\Grants\RepoFolders($sandbox, $sandbox, $remoteRepo->blob(...), $sshKeys);
    $runCommandTool->useFolders($repoFolders);
    // spec: brief/agent-loop.md#файлы-между-ядром-песочницей-и-чатом — a file the agent made goes to the chat it was asked in
    // spec: brief/internet.md#между-агентами — in a task of another agent a file goes with the answer
    $tools->register(new \OpenCCK\App\Agent\Tool\Messaging\SendFileTool($sandbox, $messenger, $conversations, $recipients, static function (int $runId, string $name, string $bytes) use (&$a2aServer): bool {
        return $a2aServer instanceof \OpenCCK\App\Peer\A2aServer && $a2aServer->answerFile($runId, $name, $bytes);
    }, $sentFiles));
}
// spec: brief/channels.md#личные-сообщения-участникам — a location, a contact, a poll, an article: what the messenger carries
$tools->register(new \OpenCCK\App\Agent\Tool\Messaging\SendContentTool($messenger, $conversations, $recipients));
$logger->info('Sandbox', ['enabled' => $sandbox !== null]);
// Tracing: steps of every run, masked payloads.
$traces = new PostgresTraceRepository($db);
$tracer = new Tracer($traces, $modelCatalog, $logger);
// Approvals: cards in the owner's private chat (in Telegram its id is the owner's user id).
$approvalStore = new PostgresApprovalRepository($db);
$approvals = new ApprovalService($approvalStore, $members, $messenger, $agentOwnerDirectory, $agentSettings->approvalTimeout, $logger, $tracer);
$approvals->useRuns($runs);
// spec: brief/skills-mcp.md#ящики-участников-и-проектов — a card about a member's own mailbox goes to their private chat
$approvals->useMemberCards($homeMessenger);
// spec: brief/internet.md#модели-вложений — vision, speech and video models through the models' HTTP client (VLESS when set);
// an own endpoint's key is the vault secret media-endpoint-<name>
$mediaModels = new \OpenCCK\Infrastructure\Media\MediaModels(
    $modelHttp,
    $openRouterKey,
    $openAiKey,
    $mediaSettings,
    static function (string $name) use ($vault, $agentOwnerDirectory, $speechModuleTokens): ?string {
        $agentOwner = $agentOwnerDirectory->member();
        $secret = $agentOwner === null ? null : $vault->reveal('media-endpoint-' . $name, $agentOwner);
        // the module of this installation is asked with its own token from .env; a secret the owner stored comes first
        return $secret ?? ($speechModuleTokens[$name] ?? null);
    },
    $llmCalls,
    $logger,
    // the other providers (anthropic, bedrock, codex) look through the text models' clients
    $clients,
    // an own endpoint inside the host's network (the whisper module) is reached directly, not by the models' route
    HttpClients::create(null, $logger),
    // spec: brief/models.md#генерация-видео — the Wan models of Alibaba Model Studio by the key and the address of the
    // provider alibaba
    static function () use ($llmSettings): ?array {
        $key = $llmSettings->key('alibaba');
        $url = $llmSettings->baseUrls['alibaba'] ?? \Mercurius\Llm\Compatible\Presets::of('alibaba')?->urls[0];
        return $key === null || $url === null ? null : ['key' => $key, 'url' => $url];
    },
    // spec: brief/models.md#медиа-у-провайдеров-по-ключу — speech, transcription and pictures of a provider by its key
    //       and the address of its text models (the owner's regional one first); only the providers of MediaApis
    providerAccess: static function (string $provider) use ($llmSettings): ?array {
        $key = $llmSettings->key($provider);
        $base = \Mercurius\Llm\Provider\MediaApis::address($provider, $provider === \OpenCCK\Domain\Agent\ModelRef::GEMINI ? null : ($llmSettings->baseUrls[$provider] ?? null));
        return $key === null || $base === null ? null : ['base' => $base, 'key' => $key];
    },
    version: $version,
    // spec: brief/agent-loop.md#прокси-по-умолчанию — a link in the answer of a provider goes by the route of the models
    linkHttp: HttpClients::guardedRoute($llmSettings->routeUri(), new \OpenCCK\App\Agent\Tool\Guard\AddressGuard(), $logger),
);
// spec: brief/operations.md#расход-что-знает-агент — a picture a run looked at counts in the tokens of that run
$mediaModels->useRuns($runs);
$mediaModels->useCost($callCost);
// spec: brief/models.md#генерация-речи — the cost of a speech by the price of its model in the catalog
$mediaModels->useCatalog(static function (string $ref) use ($modelCatalog): ?\Mercurius\Llm\ModelCatalog\ModelInfo {
    try {
        return $modelCatalog->find(\OpenCCK\Domain\Agent\ModelRef::parse($ref));
    } catch (\InvalidArgumentException) {
        return null;
    }
});
// spec: brief/internet.md#как-сделано-поиск-чтение-и-браузер — the browser module (profile browser), offered while its service answers
$browserToken = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'BROWSER_TOKEN');
$browserUrl = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'BROWSER_URL') ?? 'http://browser:3000';
if ($serviceModules->add(BrowserTool::MODULE, $browserUrl, $browserToken) && $browserToken !== null) {
    $browserClient = new BrowserClient(HttpClients::create(), $browserUrl, $browserToken);
    // spec: brief/agent-loop.md#раскладка-каталогов — profiles of the old flat layout go into the owner's set, logins stay
    $browserAgentOwner = $configAgentOwner;
    \Amp\async(static function () use ($browserClient, $browserAgentOwner, $logger): void {
        try {
            $moved = $browserClient->call('adopt', ['owner' => 'p' . $browserAgentOwner->id], new \Amp\TimeoutCancellation(60));
            $logger->info('Browser profiles adopted', ['moved' => $moved['moved'] ?? []]);
        } catch (\Throwable $e) {
            $logger->warning('Browser profiles were not adopted', ['error' => $e::class]);
        }
    })->ignore();
    $tools->register($browserTool = new BrowserTool(
        $browserClient,
        $messenger,
        $agentOwnerDirectory,
        $addressGuard,
        // a screenshot goes to the chat it was asked in and is kept in the sandbox, to be sent on
        $conversations,
        $sandbox,
        // and the agent looks at it with a vision model of the owner's settings or the member's choice
        $mediaModels,
        $mediaPrefs,
        // spec: brief/agent-loop.md#раскладка-каталогов — each member has profiles of their own and of their project
        static function (int $conversationId) use ($conversations, $httpCookieProjects): ?int {
            $meta = $conversations->meta($conversationId);
            return $meta === null ? null : $httpCookieProjects->active($meta->messenger, $meta->chatId, $meta->threadId)?->id;
        },
        // spec: brief/decisions.md#принятые-владельцем-риски — browser confirmations are off unless the owner turns them on
        \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'BROWSER_CONFIRM') === '1',
        // spec: brief/internet.md#входы-в-браузере-и-профиль-проекта — the profiles of a project are those of its owner for everyone
        //       who works in it: the owner logs in once, the jobs and the members of the project use that login
        static function (int $projectId, \OpenCCK\Domain\Entity\Member $sender) use ($httpCookieProjects, $members): ?int {
            $project = $httpCookieProjects->find($projectId);
            $level = $project?->levelOf($sender, $httpCookieProjects->memberLevel($projectId, $sender->id));
            if ($project === null || $level?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) !== true) {
                return null;
            }
            return $project->ownerId ?? $members->agentOwner()?->id;
        },
        $members,
        // spec: brief/internet.md#пароль-из-хранилища-в-браузере — a password is typed from the vault by its name
        $vault,
    ));
    // spec: brief/internet.md#вкладки-браузера — the bounds of tabs are settings of the agent
    $browserTool->useTabs(
        (int) (\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'BROWSER_TABS_MAX') ?? '8'),
        (int) (\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'BROWSER_TAB_IDLE_HOURS') ?? '24'),
        $runs,
    );
}
if ($sandbox !== null) {
    $videoTimeout = max(10, min(1800, (int) (\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'MEDIA_VIDEO_TIMEOUT') ?? 120)));
    $videoService = new \OpenCCK\Infrastructure\Media\VideoService(HttpClients::create(), $serviceModules, $videoTimeout);
    // spec: brief/internet.md#известные-голоса — the member's known voices, sealed with the vault's master key
    $knownVoices = new \OpenCCK\App\Voice\KnownVoices(new \OpenCCK\Infrastructure\Repository\PostgresKnownVoiceRepository($db), $vaultSettings->key(), \OpenCCK\Infrastructure\Media\VoiceprintService::EMBEDDING);
    $tools->register(new \OpenCCK\App\Agent\Tool\Files\MediaTool($sandbox, $mediaModels, $mediaPrefs, $videoService, $docsService, $voiceprintService, $knownVoices->forMatching(...)));
    $tools->register(new \OpenCCK\App\Agent\Tool\Files\VoicesTool($sandbox, $knownVoices, $voiceprintService, $members));
    // spec: brief/models.md#генерация-речи — a speech in WAV becomes a voice message (Ogg/Opus) while media-video works
    $mediaModels->useOpus(static fn(string $wav, \Amp\Cancellation $c): ?string => $videoService->up() ? $videoService->audio($wav, 'ogg', $c) : null);
    // spec: brief/models.md#генерация-картинок — the image category: offered only while it has a model (asked at each request)
    $tools->register(new \OpenCCK\App\Agent\Tool\Files\ImageGenerateTool($sandbox, $mediaModels, $mediaSettings));
    // spec: brief/skills-mcp.md#провайдеры-моделей-от-mcp — speech and video by the models of providers of MCP, while their
    //      category has one
    // spec: brief/models.md#модель-вне-списка — the press on the card is the word of the owner of the agent
    $listModel = static function (string $category, string $model) use ($modelListEditor, $members): void {
        $agentOwner = $members->agentOwner();
        if ($agentOwner !== null) {
            $modelListEditor->change($agentOwner, $category, 'add', [$model]);
        }
    };
    $tools->register(new \OpenCCK\App\Agent\Tool\Files\MediaMakeTool($sandbox, $mediaModels, $mediaSettings, 'voice', $listModel));
    $tools->register(new \OpenCCK\App\Agent\Tool\Files\MediaMakeTool($sandbox, $mediaModels, $mediaSettings, 'film', $listModel));
    // spec: brief/internet.md#монтаж-видео — video editing by the media-video module, while it runs; the limits are the module's
    $tools->register(new \OpenCCK\App\Agent\Tool\Files\VideoEditTool($sandbox, $videoService,
        max(1, min(2000, (int) (\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'MEDIA_VIDEO_MAX_MB') ?? 25))) * 1_000_000, $videoTimeout));
    // spec: brief/skills-mcp.md#как-сделано-вынесенные-модули — new docx, xlsx, pptx by the media-docs module, while it runs
    $tools->register(new \OpenCCK\App\Agent\Tool\Files\DocumentsTool($sandbox, $docsService));
    // files that came in are kept MEDIA_INBOX_DAYS: once a day the older days' folders of inbox/ go
    $inboxCleaner = new \OpenCCK\App\Agent\Media\InboxCleaner($members, $policies, $sandbox, $mediaSettings, $logger);
    $dailyCleanup->add('inbox', static function () use ($inboxCleaner): void {
        $inboxCleaner->run();
    });
}
// spec: brief/models.md#усилие-мышления — the effort of a request by its run: the settings are read live, kept five seconds
$reasoningEffortStore = new \OpenCCK\Infrastructure\Repository\PostgresReasoningEffortRepository($db);
/** @var array<string, array{float, ?string}> $effortSettingsRead */
$effortSettingsRead = [];
$reasoningEfforts = new \OpenCCK\App\Agent\Model\ReasoningEfforts(static function (string $key) use ($settingsService, &$effortSettingsRead): ?string {
    $now = microtime(true);
    $read = $effortSettingsRead[$key] ?? null;
    if ($read === null || $now - $read[0] > 5.0) {
        $read = $effortSettingsRead[$key] = [$now, $settingsService->current($key)];
    }
    return $read[1];
}, $reasoningEffortStore);
$loop = new AgentLoop(
    $llm,
    $runs,
    $transcript,
    $conversations,
    $llmCalls,
    $tools,
    // spec: brief/scheduler.md#снимки-в-настоящем-репозитории — a snapshot of the working folder before the first change of each run
    $toolExecutor = new ToolExecutor(logger: $logger, results: $resultStore, checkpoints: $checkpoints),
    $llmSettings->maxTokens,
    $llmSettings->reasoningEffort === 'none' ? null : $llmSettings->reasoningEffort,
    $llmSettings->historyLimit,
    $logger,
    approvals: $approvalStore,
    gate: $approvals,
    // spec: brief/agent-loop.md#контекст-модели — tool results are bounded by the window of the model
    budget: \OpenCCK\App\Agent\Tool\ResultBudget::forWindow($llmSettings->contextWindow),
    // Context compaction: the window and the cheap model come from the settings until the model catalog.
    compactor: new ContextCompactor(
        $llm,
        $transcript,
        $conversations,
        $runs,
        $llmCalls,
        $llmSettings->contextWindow,
        $llmSettings->cheapModel,
        $logger,
        windowOf: $modelRouter->window(...),
        cheapModelOf: $modelRouter->cheapModel(...),
        events: $tracer,
        pointOf: $contextPoints->of(...),
        instructions: \OpenCCK\App\Agent\Context\CompactionSummary::fromSkills(PATH_ROOT . '/skills'),
        effortOf: static fn(): ?string => $reasoningEfforts->explain(\OpenCCK\Domain\Agent\ModelRole::CHEAP, null)['effort'],
        fullWindowOf: $modelRouter->fullWindow(...),
    ),
    events: $tracer,
    fallback: new FallbackModels($modelRoles, $modelCatalog, $routingDecisions, $logger, $providerPauses),
    spend: new SpendGuard($llmCalls, $agentSettings->dailySpendCap, $agentSettings->monthlySpendCap, $logger),
);
// spec: brief/client-app.md#токены-хода — the status line counts a turn while it goes on
$turnTokens = new \OpenCCK\App\Agent\TurnTokens($llmCalls->tokensUnder(...), $llmCalls->writtenUnder(...));
$loop->useTurnTokens($turnTokens);
// spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша — the key is derived from the master key of the vault, so a fingerprint
//       means the same after a restart; without one the fingerprints stay in memory
$fingerprintSeed = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'SECRETS_MASTER_KEY') ?? '';
$loop->useRequestObserver(new \OpenCCK\App\Agent\Trace\RequestObserver($llmCalls, $fingerprintSeed === '' ? null : hash('sha256', 'request-fingerprint:' . $fingerprintSeed, true), $logger));
if ($llmSettings->fixedSegment) {
    $loop->useFixedSegment();
}
$loop->useCost($callCost);
// spec: brief/client-app.md#подсказка-следующего-сообщения
$nextMessage = new \OpenCCK\App\Agent\NextMessage($llm, $llmCalls, new SpendGuard($llmCalls, $agentSettings->dailySpendCap, $agentSettings->monthlySpendCap, $logger), $logger, static fn(): float => microtime(true));
$loop->useNextMessage($nextMessage);
// spec: brief/agent-loop.md#инструменты — models that answer in prose are told to act through tools
if ($repoFolders !== null) {
    $loop->useFolders($repoFolders);
    $browserTool?->useFolders($repoFolders);
}
$loop->useToolUseGuidance(new \OpenCCK\App\Agent\ToolUseGuidance(\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'AGENT_TOOL_USE_GUIDANCE') ?? 'auto'));
$loop->useEfforts($reasoningEfforts);
// spec: brief/agent-loop.md#обрыв-ответа-по-пределу — the response limit fits the model and its window
$loop->useResponseLimits($modelRouter->outputLimit(...), $modelRouter->fullWindow(...));
// spec: brief/skills-mcp.md#mcp-ресурсы-и-поиск-инструментов — over 5% of the window the tools of MCP servers go behind tool_search
// spec: brief/agent-loop.md#редкие-инструменты--за-мостом — the rare tools of the core always do
$deferredTools = \OpenCCK\App\Agent\Tool\ToolSearch::deferredBy(\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'AGENT_DEFERRED_TOOLS') ?? '');
$tools->register(new \OpenCCK\App\Agent\Tool\ToolSearchTool(\OpenCCK\App\Agent\Tool\ToolSearchTool::SEARCH, $tools, $deferredTools));
$tools->register(new \OpenCCK\App\Agent\Tool\ToolSearchTool(\OpenCCK\App\Agent\Tool\ToolSearchTool::DESCRIBE, $tools, $deferredTools));
$toolSearch = new \OpenCCK\App\Agent\Tool\ToolSearch($modelRouter->window(...), deferred: $deferredTools);
