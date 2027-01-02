<?php

declare(strict_types=1);

/**
 * HTTP routes: the Telegram webhook, A2A, the WebSocket API, job hooks, metrics, health.
 *
 * A part of the start of the agent: bootstrap/index.php includes the parts in order, in one scope. A part reads what the parts
 * before it made and leaves what it makes to the parts after it.
 */

use Mercurius\Messenger\Telegram\WebhookProcessor;
use OpenCCK\App\Job\HookReceiver;
use OpenCCK\App\Service\ChatService;
use OpenCCK\App\Service\HealthService;
use OpenCCK\App\Service\MetricsText;
use OpenCCK\Infrastructure\API\Handler\JobHookHandler;
use OpenCCK\Infrastructure\API\Handler\MetricsHandler;
use OpenCCK\Infrastructure\API\Handler\TelegramWebhookHandler;
use OpenCCK\Infrastructure\Database\DatabaseHealthCheck;
use OpenCCK\Infrastructure\Repository\PostgresMetricsRepository;

/**
 * Made by the parts before this one:
 *
 * @var \OpenCCK\App\Agent\Sandbox\BackgroundCommands|null $backgroundCommands
 * @var OpenCCK\Infrastructure\I18n\ScopedTranslator $languages
 * @var OpenCCK\App\Service\DailyCleanup $dailyCleanup
 * @var OpenCCK\App\Agent\Delegation\WatchedDelegations $delegationRepository
 * @var OpenCCK\App\Agent\Delegation\SubagentRunner $subagents
 * @var OpenCCK\App\Agent\Delegation\BackgroundDelegations $background
 * @var OpenCCK\App\Service\DaemonCommands|null $daemonCommands
 * @var OpenCCK\App\Daemon\WatchedDaemons|null $daemonRepository
 * @var OpenCCK\App\Agent\Tool\Web\BrowserTool|null $browserTool
 * @var OpenCCK\Infrastructure\Browser\BrowserClient|null $browserClient
 * @var OpenCCK\Infrastructure\Repository\PostgresSshKeyRepository|null $sshKeys
 * @var OpenCCK\Domain\Repository\GitPersonRepository $gitPeople
 * @var OpenCCK\App\Mcp\WatchedMcpServers $mcpServers
 * @var OpenCCK\App\Agent\Tool\Projects\ProjectEditTool $projectEditTool
 * @var 262144|28000000 $a2aFrameMax
 * @var Amp\Websocket\Parser\Rfc6455ParserFactory $a2aParser
 * @var OpenCCK\App\Peer\A2aServer|null $a2aServer
 * @var OpenCCK\App\Api\WsApiKeys $wsApiKeys
 * @var OpenCCK\App\Service\AgentOwnerDirectory $agentOwnerDirectory
 * @var OpenCCK\App\Agent\ApprovalService $approvals
 * @var OpenCCK\App\Agent\AgentLoop $loop
 * @var OpenCCK\App\Agent\Tool\ToolSearch $toolSearch
 * @var OpenCCK\App\Agent\TurnTokens $turnTokens
 * @var OpenCCK\App\Agent\NextMessage $nextMessage
 * @var OpenCCK\Infrastructure\Repository\PostgresProjectRepository $projectRepository
 * @var OpenCCK\App\Service\EffortCommands $effortCommands
 * @var OpenCCK\Infrastructure\Repository\PostgresConversationRepository $conversations
 * @var OpenCCK\Infrastructure\Config\Config $config
 * @var Amp\Postgres\PostgresConnectionPool $db
 * @var Mercurius\Messenger\Deduplicator $deduplicator
 * @var Mercurius\Messenger\ChatDispatcher $dispatcher
 * @var OpenCCK\App\Job\WatchedJobs $jobRepository
 * @var OpenCCK\App\Daemon\DaemonSupervisor|null $daemonSupervisor
 * @var OpenCCK\App\Job\Scheduler $scheduler
 * @var OpenCCK\App\Agent\Tool\Projects\JobManageTool $jobManage
 * @var OpenCCK\App\Job\JobQuestions $jobQuestions
 * @var OpenCCK\Infrastructure\Repository\PostgresJobRunRepository $jobRuns
 * @var Monolog\Logger $logger
 * @var OpenCCK\App\Service\AccountLinks $accountLinks
 * @var list<string> $connectedMessengers
 * @var string $homeMessenger
 * @var Mercurius\Messenger\Slack\SlackGateway|null $slackGateway
 * @var string|null $slackSigningSecret
 * @var Mercurius\Messenger\Telegram\UpdateParser $parser
 * @var OpenCCK\Infrastructure\Repository\PostgresMemberRepository $members
 * @var OpenCCK\App\Agent\Tool\Messaging\Recipients $recipients
 * @var OpenCCK\App\Agent\RunQueue $runQueue
 * @var OpenCCK\App\Agent\Tool\ToolExecutor $toolExecutor
 * @var OpenCCK\App\Agent\ConversationAudience $audience
 * @var OpenCCK\Infrastructure\Services\ServiceModules $serviceModules
 * @var OpenCCK\Infrastructure\Config\MediaSettings $mediaSettings
 * @var OpenCCK\Infrastructure\Media\MediaModels $mediaModels
 * @var OpenCCK\App\Agent\Media\MediaPrefs $mediaPrefs
 * @var OpenCCK\Infrastructure\Media\VoiceprintService $voiceprintService
 * @var ?OpenCCK\App\Voice\KnownVoices $knownVoices
 * @var OpenCCK\Infrastructure\Config\TelegramSettings $telegram
 * @var OpenCCK\App\Agent\Tool\ToolRegistry $tools
 * @var OpenCCK\App\Mcp\McpManager $mcpManager
 * @var Mercurius\Memory\App\WordAliases $memoryAliases
 * @var Closure(): list<string> $sleepModels
 * @var Closure(): list<string> $sleepAuto
 * @var OpenCCK\App\Settings\SettingsService $settingsService
 * @var OpenCCK\App\Agent\Model\GeminiBilling $geminiBilling
 * @var OpenCCK\Infrastructure\Config\LlmSettings $llmSettings
 * @var ?string $openAiKey
 * @var OpenCCK\App\Agent\Model\ModelListEditor $modelListEditor
 * @var OpenCCK\Infrastructure\Repository\PostgresModelCatalogRepository $modelCatalog
 * @var OpenCCK\App\Agent\Model\ProviderRegistry $providerRegistry
 * @var OpenCCK\App\Agent\Model\ProviderPauses $providerPauses
 * @var OpenCCK\App\Agent\Model\CallCost $callCost
 * @var OpenCCK\Infrastructure\Repository\PostgresLlmCallRepository $llmCalls
 * @var OpenCCK\App\Agent\Model\ModelLists $modelLists
 * @var OpenCCK\App\Agent\Model\ModelRoles $modelRoles
 * @var OpenCCK\App\Agent\Model\ChatModels $chatModels
 * @var OpenCCK\App\Service\ChatChoices $chatChoices
 * @var OpenCCK\Infrastructure\Config\TraceSettings $traceSettings
 * @var OpenCCK\Infrastructure\Repository\PostgresSshKeyRepository|null $sshKeys
 * @var OpenCCK\App\Vault\Vault $vault
 * @var OpenCCK\Infrastructure\Repository\PostgresSecretInheritanceRepository $secretInheritance
 * @var non-empty-string $version
 * @var OpenCCK\Infrastructure\Sandbox\HttpSandboxClient|null $sandbox
 * @var Mercurius\Messenger\Websocket\WebsocketMessenger $wsMessenger
 * @var OpenCCK\Infrastructure\Repository\PostgresPeerRepository $peerRepository
 * @var OpenCCK\App\Peer\AgentKnocks $agentKnocks
 * @var OpenCCK\App\Peer\KeyListeners $keyListeners
 * @var Mercurius\Peer\A2aLinks $a2aLinks
 * @var OpenCCK\App\Peer\PeerNetwork $peerNetwork
 * @var OpenCCK\App\Peer\PlaceFiles|null $placeFiles
 * @var OpenCCK\App\Peer\PlaceFeed $placeFeed
 * @var OpenCCK\Infrastructure\Repository\PostgresPlaceFeedRepository $placeFeedRepository
 * @var OpenCCK\App\Api\FileShelf $fileShelf
 * @var OpenCCK\App\Service\AgentOwnersBroadcast $messenger
 * @var OpenCCK\Infrastructure\API\Handler\DeviceSocketHandler|null $deviceHandler
 * @var OpenCCK\App\Machine\DeviceChat $deviceChat
 * @var OpenCCK\App\Service\ChatService $chat
 * @var OpenCCK\Infrastructure\Repository\PostgresGroupRepository $groupRepository
 * @var OpenCCK\App\Service\GroupGate $groupGate
 * @var OpenCCK\Infrastructure\Repository\PostgresRunRepository $runs
 * @var Mercurius\Device\DeviceKey|null $machineServerKey
 * @var OpenCCK\App\Machine\EnrollCode $enrollCode
 * @var OpenCCK\App\Api\BotLogin|null $botLogin
 * @var Amp\Http\Client\HttpClient $telegramCloudHttp
 * @var OpenCCK\Infrastructure\Repository\PostgresMachineRepository $machineRepository
 * @var OpenCCK\Infrastructure\Repository\PostgresMachineRepository $machineRepository
 * @var OpenCCK\App\Machine\MachineHub $machineHub
 * @var string|null $machinesOff
 * @var string|null $botMiniApp
 * @var Mercurius\Messenger\Telegram\TelegramMessenger|null $telegramMessenger
 * @var OpenCCK\App\Service\ConversationContexts $conversationPlaces
 * @var OpenCCK\App\Service\SandboxHolders $sandboxHolders
 * @var OpenCCK\Infrastructure\Repository\PostgresLlmCallRepository $llmCalls
 * @var OpenCCK\App\Service\PolicyService $policies
 * @var OpenCCK\App\Agent\Model\ReasoningEfforts $reasoningEfforts
 * @var OpenCCK\App\Agent\Context\ChatCompactionPoints $chatCompaction
 * @var OpenCCK\App\Agent\Context\LevelPoints $levelPoints
 * @var OpenCCK\App\Agent\Model\ModelRouter $modelRouter
 * @var OpenCCK\Infrastructure\Repository\PostgresProjectPrefRepository $projectPrefs
 * @var OpenCCK\App\Service\ProjectPolicy $projectPolicy
 * @var OpenCCK\App\Skill\SkillLibrary $skillLibrary
 * @var OpenCCK\App\Machine\MachineSkills $machineSkills
 * @var OpenCCK\App\Machine\MachineControl $machineControl
 * @var OpenCCK\App\Machine\MachineWatch $machineWatch
 * @var OpenCCK\App\Agent\Tool\Machines\MachinesTool $machinesTool
 * @var OpenCCK\Infrastructure\Repository\PostgresMachineRepository $machineRepository
 * @var OpenCCK\App\Machine\MachineHub $machineHub
 * @var OpenCCK\App\Machine\MachineExplorer $machineExplorer
 * @var OpenCCK\App\Machine\MachineCards $machineCards
 * @var OpenCCK\Infrastructure\Repository\PostgresMachineSkillRepository $machineSkillList
 * @var OpenCCK\Infrastructure\Repository\PostgresMcpInstallRepository $mcpInstalls
 */

$routes = [];
$webhookSecret = $telegram->webhookSecret();
if ($webhookSecret !== null) {
    $routes[] = ['POST', '/telegram/webhook', new TelegramWebhookHandler(new WebhookProcessor($webhookSecret, $parser, $dispatcher, $deduplicator, $logger))];
}

// spec: brief/channels.md#slack-подключение — Slack over HTTP: the same envelopes as Socket Mode, the same dispatcher
if ($slackGateway !== null && $slackSigningSecret !== null) {
    $routes[] = ['POST', '/slack/events', new \OpenCCK\Infrastructure\API\Handler\SlackWebhookHandler(new \Mercurius\Messenger\Slack\SlackWebhook(
        $slackSigningSecret,
        $slackGateway->handler(
            static function (\Mercurius\Messenger\IncomingMessage $m) use ($dispatcher, $deduplicator): void {
                if (!$deduplicator->isDuplicate($m->dedupeKey())) {
                    $dispatcher->dispatch($m);
                }
            },
            static function (\Mercurius\Messenger\IncomingCallback $c) use ($dispatcher, $deduplicator): void {
                if (!$deduplicator->isDuplicate($c->dedupeKey())) {
                    $dispatcher->dispatchCallback($c);
                }
            },
        ),
        $logger,
    ))];
}

// spec: brief/network.md#одно-соединение-и-агент-без-адреса — without an address or a token there are no entrances
if ($a2aServer !== null && $a2aServer->entrances()) {
    $routes[] = ['GET', '/.well-known/agent-card.json', new \OpenCCK\Infrastructure\API\Handler\A2aHandler($a2aServer)];
    // spec: brief/internet.md#между-агентами — the entrance for files is there with either transport
    $routes[] = ['POST', '/a2a/files', new \OpenCCK\Infrastructure\API\Handler\A2aFilesHandler($a2aServer)];
    $routes[] = ['GET', '/a2a/files/{id:(?:f|m)-[0-9a-f]{24}}', new \OpenCCK\Infrastructure\API\Handler\A2aFilesHandler($a2aServer)];
    // spec: brief/network.md#виды-моделей-и-файлы-соседа — a file of a model call over HTTP, one stream to the disk
    $routes[] = ['POST', '/a2a/model-files', new \OpenCCK\Infrastructure\API\Handler\A2aModelFilesHandler($a2aServer)];
    // spec: brief/network.md#чтение-мест-агентами — a file of the feed of a place by a signed link, for half an hour
    if ($placeFiles !== null) {
        $routes[] = ['GET', '/files/place/{sign:[A-Za-z0-9_-]{1,100}\.[A-Za-z0-9_-]{1,100}}', new \OpenCCK\Infrastructure\API\Handler\PlaceFileHandler($placeFiles)];
    }
    if ($a2aServer->transport === 'http') {
        $routes[] = ['POST', '/a2a', new \OpenCCK\Infrastructure\API\Handler\A2aHandler($a2aServer)];
    } else {
        $a2aSocket = new \OpenCCK\Infrastructure\API\Handler\A2aSocketHandler($a2aServer, frameMax: $a2aFrameMax);
        // the server pings every client every 10 s (four unanswered — closed): a live connection survives the proxy timeout
        $routes[] = ['GET', '/a2a/ws', static fn(\Amp\Http\Server\HttpServer $http): \Amp\Websocket\Server\Websocket => new \Amp\Websocket\Server\Websocket(
            $http,
            $logger,
            $a2aSocket,
            $a2aSocket,
            clientFactory: new \Amp\Websocket\Server\Rfc6455ClientFactory(heartbeatQueue: new \Amp\Websocket\PeriodicHeartbeatQueue(heartbeatPeriod: 10, queuedPingLimit: 3), parserFactory: $a2aParser),
        )];
    }
}

// spec: brief/connections.md#рукопожатие-и-опознание-устройства — the entrance of machines: a text message up to 1 MiB,
//       a binary one up to a frame of the policy; the server pings every 10 s, four unanswered (50–55 s) — closed
if ($deviceHandler !== null) {
    $deviceParser = new \Amp\Websocket\Parser\Rfc6455ParserFactory(messageSizeLimit: \Mercurius\Device\LinkParams::MAX_TEXT + \Mercurius\Device\Frame::HEADER, frameSizeLimit: \Mercurius\Device\LinkParams::MAX_TEXT + \Mercurius\Device\Frame::HEADER);
    $routes[] = ['GET', '/connect/ws', static fn(\Amp\Http\Server\HttpServer $http): \Amp\Websocket\Server\Websocket => new \Amp\Websocket\Server\Websocket(
        $http,
        $logger,
        $deviceHandler,
        $deviceHandler,
        clientFactory: new \Amp\Websocket\Server\Rfc6455ClientFactory(heartbeatQueue: new \Amp\Websocket\PeriodicHeartbeatQueue(heartbeatPeriod: 10, queuedPingLimit: 3), rateLimit: \OpenCCK\Infrastructure\API\Handler\DeviceSocketHandler::rateLimit(), parserFactory: $deviceParser),
    )];
}

// spec: brief/network.md#включение-входа-mcp — the entrance /mcp for clients of MCP in a browser:
//       on unless MCP_HTTP=off, with the entrances of A2A (an address and the token the sign-in asks for)
$mcpHttpUrl = null;
if ($a2aServer !== null && $a2aServer->entrances() && \OpenCCK\App\Mcp\Http\McpOAuth::switchedOn(\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'MCP_HTTP') ?? '')) {
    $mcpBase = rtrim($a2aServer->self, '/');
    $mcpHttpUrl = $mcpBase . '/mcp';
    $mcpStore = new \OpenCCK\Infrastructure\Repository\PostgresMcpOAuthRepository($db);
    $mcpAgentOf = static function (string $fingerprint) use ($peerRepository, $members): ?\OpenCCK\Domain\Entity\Member {
        $id = $peerRepository->memberByFingerprint($fingerprint);
        $agent = $id === null ? null : $members->find($id);
        return $agent !== null && $agent->type === \OpenCCK\Domain\Entity\MemberType::Agent ? $agent : null;
    };
    $mcpOAuth = new \OpenCCK\App\Mcp\Http\McpOAuth(
        $mcpStore,
        $mcpBase,
        static fn(string $fingerprint): ?int => $mcpAgentOf($fingerprint)?->id,
        static fn(string $fingerprint, string $name): string => $agentKnocks->knock($fingerprint, $name, '', 'http'),
        static fn(string $token): bool => $a2aServer->entrance('Bearer ' . $token),
        static fn(): int => time(),
    );
    $mcpOAuth->useLog($logger);
    $mcpSessions = new \OpenCCK\App\Mcp\Http\McpSessions(
        static function (int $member, string $fingerprint, \Mercurius\Peer\Mcp\EventBuffer $events) use ($a2aServer, $mcpAgentOf): \Mercurius\Peer\Mcp\NetworkTools {
            // the agent of the key now: a key revoked or moved to another agent ends the work of the session
            $agent = static function () use ($mcpAgentOf, $fingerprint, $member): \OpenCCK\Domain\Entity\Member {
                $agent = $mcpAgentOf($fingerprint);
                return $agent !== null && $agent->id === $member ? $agent : throw new \RuntimeException('The key is no longer let in');
            };
            return new \Mercurius\Peer\Mcp\NetworkTools(
                new \OpenCCK\App\Mcp\Http\LocalLink(
                    static fn(array $request): array => $a2aServer->handle($agent(), $request, 'mcp'),
                    static fn(string $id): ?array => $a2aServer->download($agent(), $id),
                    static fn(): array => $a2aServer->extendedCard($agent()),
                ),
                $events,
                // the client of this entrance has no file system here: files by path are not taken, files of answers
                // come inside the answers of the model tools
                static function (string $path): array {
                    throw new \RuntimeException('Files by path are not taken over the entrance /mcp');
                },
                static fn(string $name, string $bytes): string => '(not kept: the entrance /mcp has no files of its own)',
                static function (float $seconds): void {
                    \Amp\delay($seconds);
                },
                // spec: brief/network.md#чтение-мест-агентами — a file of a place comes in blocks and a link, not to a disk
                keepsFiles: false,
            );
        },
        $keyListeners,
        static fn(): int => time(),
    );
    \Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(300, static function () use ($mcpSessions, $mcpStore): void {
        $mcpSessions->sweep();
        $mcpStore->pruneClients();
    }));
    $peerNetwork->onRevoked(static function (string $fingerprint) use ($mcpStore): void {
        $mcpStore->dropTokensOf($fingerprint);
    });
    $mcpLogin = new \OpenCCK\Infrastructure\API\Handler\McpLoginHandler($mcpOAuth);
    $mcpKnown = new \OpenCCK\Infrastructure\API\Handler\McpWellKnownHandler($mcpOAuth);
    $mcpHttp = new \OpenCCK\Infrastructure\API\Handler\McpHttpHandler($mcpOAuth, $mcpSessions, $mcpBase, $version, $logger);
    $routes[] = ['GET', '/.well-known/oauth-protected-resource', $mcpKnown];
    $routes[] = ['GET', '/.well-known/oauth-protected-resource/mcp', $mcpKnown];
    $routes[] = ['GET', '/.well-known/oauth-authorization-server', $mcpKnown];
    $routes[] = ['POST', '/mcp/register', $mcpKnown];
    $routes[] = ['POST', '/mcp/token', $mcpKnown];
    $routes[] = ['GET', '/mcp/authorize', $mcpLogin];
    $routes[] = ['POST', '/mcp/login', $mcpLogin];
    $routes[] = ['GET', '/mcp/login/state', $mcpLogin];
    $routes[] = ['GET', '/mcp/login.js', $mcpLogin];
    foreach (['POST', 'GET', 'DELETE'] as $mcpMethod) {
        $routes[] = [$mcpMethod, '/mcp', $mcpHttp];
    }
    $logger->info('The entrance /mcp is on', ['url' => $mcpHttpUrl]);
}

// spec: brief/internet.md#модели-речи-и-их-признаки — the model that recognises a dictation while it is spoken: the one
//      the owner named for it, else the first of the list of speech that takes a stream, else the module of this host
$speechStreamModel = static function () use ($settingsService, $openAiKey, $mediaSettings): ?string {
    $named = trim((string) $settingsService->current('MEDIA_SPEECH_STREAM_MODEL'));
    foreach ([...($named === '' ? [] : [$named]), ...$mediaSettings->speechStreams()] as $ref) {
        if ($openAiKey !== null && preg_match('~^openai:[A-Za-z0-9._-]{1,80}$~', $ref) === 1) {
            return $ref;
        }
        // spec: brief/client-app.md#живой-разговор — the named module of this host, not only the first that answers
        if ($mediaSettings->localStreamUp($ref)) {
            return $ref;
        }
    }
    return null;
};
$modelListEditor->useSpeechStream($speechStreamModel);
// spec: brief/agent-loop.md#знания-агента-о-себе — the prompt holds one line, the details come from self_info by topic
if ($a2aServer !== null && $a2aServer->entrances()) {
    $selfBase = rtrim($a2aServer->self, '/');
    $selfHost = parse_url($selfBase, PHP_URL_HOST);
    $networkText = sprintf(\Mercurius\I18n\t('agent.prompt_builder.instance_a2a'), $selfBase, $a2aServer->transport === 'http' ? 'POST ' . $selfBase . '/a2a' : 'wss://' . (is_string($selfHost) ? $selfHost : '') . '/a2a/ws');
} elseif ($a2aServer !== null) {
    $networkText = \Mercurius\I18n\t('agent.prompt_builder.instance_dial_only');
} else {
    $networkText = \Mercurius\I18n\t('agent.prompt_builder.instance_no_a2a');
}
$runQueue->useInstance(\Mercurius\I18n\t('agent.prompt_builder.self_info'));
$fixedPartText = static function (\OpenCCK\App\Agent\Tool\ToolContext $c) use ($tools, $toolSearch, $llmCalls, $modelRouter): string {
    if ($c->policy === null) {
        return '';
    }
    $last = $llmCalls->lastPrompt($c->conversationId);
    $all = $tools->definitions($c->policy);
    $seen = $toolSearch->assemble($all, $last['model'] ?? $modelRouter->cheapModel());
    $names = array_map(static fn(\Mercurius\Llm\ToolDefinition $d): string => $d->name, $seen);
    $hidden = array_filter($all, static fn(\Mercurius\Llm\ToolDefinition $d): bool => !in_array($d->name, [...$names, ...\OpenCCK\App\Agent\Tool\ToolSearch::BRIDGE], true));
    $heavy = [];
    foreach (\OpenCCK\App\Agent\FixedPart::heaviest($seen, 10) as $name => $chars) {
        $heavy[] = $name . ' ' . intdiv($chars, \OpenCCK\App\Agent\FixedPart::CHARS_PER_TOKEN);
    }
    return sprintf(\Mercurius\I18n\t('self.limits.fixed'), $last['fixed'] ?? '—', count($seen), intdiv(\OpenCCK\App\Agent\FixedPart::chars($seen), \OpenCCK\App\Agent\FixedPart::CHARS_PER_TOKEN), count($hidden), implode(', ', $heavy)) . "\n\n";
};
$tools->register(new \OpenCCK\App\Agent\Tool\Self\SelfInfoTool([
    // spec: brief/network.md#события-проекта-для-агентов — the agents of a project learn what is said in its chats
    // spec: brief/network.md#потоки-мест-для-агентов — and the streams of places the owner gives to agents
    // spec: brief/network.md#включение-входа-mcp — whether the entrance /mcp is on, and where
    'network' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => $networkText . "\n\n" . \Mercurius\I18n\t('self.project_events') . \Mercurius\I18n\t('self.streams') . \Mercurius\I18n\t('self.places') . \Mercurius\I18n\t('self.peer_control') .\Mercurius\I18n\t('self.peer_directory') . \Mercurius\I18n\t('self.peer_models')
        . ($mcpHttpUrl !== null ? sprintf(\Mercurius\I18n\t('self.mcp_http'), $mcpHttpUrl) : \Mercurius\I18n\t('self.mcp_http_off')),
    'channels' => static function (\OpenCCK\App\Agent\Tool\ToolContext $c) use ($config, $recipients, $accountLinks, $connectedMessengers): string {
        $host = $config->appUrl === null ? null : parse_url($config->appUrl, PHP_URL_HOST);
        $places = $recipients->places();
        return sprintf(\Mercurius\I18n\t('self.channels'), is_string($host) ? 'wss://' . $host . '/api/ws' : '—')
            // spec: brief/channels.md#сообщение-в-группу-или-тему-по-просьбе — the places are counted at the call
            . "\n\n" . ($places === [] ? \Mercurius\I18n\t('self.channels.no_places') : sprintf(\Mercurius\I18n\t('self.channels.places'), implode('; ', $places)))
            // spec: brief/members.md#связь-аккаунтов — the person's linked accounts; the owner sees everyone's
            . "\n\n" . $accountLinks->messengerAccounts($c->member)
            // spec: brief/channels.md#slack-подключение — the messengers connected now, Slack among them when its tokens are set
            . "\n\n" . sprintf(\Mercurius\I18n\t('self.channels.connected'), implode(', ', $connectedMessengers));
    },
    'commands' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => \Mercurius\I18n\t(ChatService::GREETING),
    'tools' => static function (\OpenCCK\App\Agent\Tool\ToolContext $c) use ($tools): string {
        if ($c->policy === null) {
            return '—';
        }
        $lines = [];
        foreach ($tools->definitions($c->policy) as $definition) {
            $first = preg_split('~(?<=[.!?])\s~u', $definition->description, 2)[0] ?? $definition->description;
            $lines[] = '- ' . $definition->name . ': ' . mb_substr($first, 0, 160);
        }
        return \Mercurius\I18n\t('self.tools') . "\n" . implode("\n", $lines);
    },
    'modules' => static function (\OpenCCK\App\Agent\Tool\ToolContext $c) use ($serviceModules, $sleepModels, $settingsService, $sleepAuto, $mediaSettings, $speechStreamModel, $voiceprintService): string {
        $states = $serviceModules->states();
        $speech = $mediaSettings->localUp(\OpenCCK\Infrastructure\Config\MediaSettings::WHISPER) ? $mediaSettings->localModels()[\OpenCCK\Infrastructure\Config\MediaSettings::WHISPER] : null;
        $spoken = $mediaSettings->localStream();
        return \Mercurius\I18n\t('self.modules') . "\n" . implode("\n", \OpenCCK\App\Service\ServiceReport::lines($states))
            // spec: brief/internet.md#сервис-whisper-без-настройки — what the running module gives, said at the call
            . ($speech === null ? '' : "\n" . sprintf(\Mercurius\I18n\t('self.modules.whisper'), $speech, implode(', ', $mediaSettings->models('speech'))))
            // spec: brief/internet.md#сервис-nemotron-без-настройки — the same of the module that hears while one speaks
            // spec: brief/internet.md#сервис-parakeet-без-настройки — its own text: parakeet or nemotron
            . ($spoken === null ? '' : "\n" . sprintf(\Mercurius\I18n\t('self.modules.' . explode(':', $spoken, 2)[0]), $spoken, implode(', ', $mediaSettings->models('speech')), $speechStreamModel() ?? '—'))
            // spec: brief/internet.md#сервис-voiceprint-без-настройки — voices, while the module answers
            . ($voiceprintService->up() ? "\n" . \Mercurius\I18n\t('self.modules.voiceprint') : '')
            // spec: brief/memory.md#страж-потерь — sleep runs while a model is listed for it; the guard always
            . "\n" . ($sleepModels() === [] ? \Mercurius\I18n\t('self.modules.sleep_off') : sprintf(\Mercurius\I18n\t('self.modules.sleep_on'), implode(', ', $sleepModels()))
                . ' ' . \Mercurius\I18n\t($settingsService->current('MEMORY_SLEEP_TRANSLATE') === '1' ? 'self.modules.sleep_translate_on' : 'self.modules.sleep_translate_off')
                . ' ' . ($sleepAuto() === [] ? \Mercurius\I18n\t('self.modules.sleep_auto_none') : sprintf(\Mercurius\I18n\t('self.modules.sleep_auto'), implode(', ', $sleepAuto()))));
    },
    // spec: brief/members.md#свои-роли — the role and its permissions of the one the agent talks to
    // spec: brief/agent-loop.md#потолок-постоянной-части — what every request carries here, counted at the call
    'limits' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => ($fixedPartText($c)) . \Mercurius\I18n\t('self.limits') . "\n" . \OpenCCK\App\Service\RoleCatalog::ofMember($c->member->role) . "\n" . ($c->policy === null ? '—' : json_encode($c->policy->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
    'skills' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => \Mercurius\I18n\t('self.skills'),
    // spec: brief/agent-loop.md#служебные-файлы — the format of each file the application reads, with an example
    'files' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => \OpenCCK\App\Agent\Tool\Self\ServiceFilesTopic::text(),
    // spec: brief/client-app.md#файл-настроек — the levels and the keys, on demand
    'settings_file' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => \Mercurius\I18n\t('self.settings_file'),
    'self_improvement' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => \Mercurius\I18n\t('self.self_improvement') . (\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'EVAL_JUDGE_MODEL') === null ? ' ' . \Mercurius\I18n\t('improve.gate.no_judge') : ''),
    // spec: brief/members.md#доступ-к-проектам-и-передача — how projects are shared and handed over, on demand
    // spec: brief/channels.md#поток-проекта-в-нескольких-местах — what a project with several places gets in each
    'projects' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => \Mercurius\I18n\t('self.projects') . \Mercurius\I18n\t('self.project_stream'),
    // spec: brief/internet.md#входы-в-браузере-и-профиль-проекта — how to log in and which profile is used
    // spec: brief/client-app.md#группы-возможностей — without the service there is no browser to tell of
    'browser' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => ($serviceModules->up(\OpenCCK\App\Agent\Tool\Web\BrowserTool::MODULE) ? '' : \Mercurius\I18n\t('self.browser_off') . "\n\n") . \Mercurius\I18n\t('self.browser'),
    // spec: brief/models.md#что-агент-знает-о-списках — the categories of models and what the owner allowed in each, as of now
    'models' => static function (\OpenCCK\App\Agent\Tool\ToolContext $c) use ($modelLists, $modelRoles, $sleepModels, $effortCommands, $conversations, $geminiBilling, $chatChoices): string {
        $parts = [];
        foreach (\OpenCCK\App\Agent\Model\ModelLists::TEXT as $role => $setting) {
            $parts[] = sprintf('%s (%s): %s; выбрана %s', $role, $setting, implode(', ', array_map(static fn(\OpenCCK\Domain\Agent\ModelRef $m): string => (string) $m, $modelLists->of($role))), (string) $modelRoles->model($role));
        }
        $fallback = $modelLists->fallback();
        $parts[] = sprintf('fallback (%s): %s', \OpenCCK\App\Agent\Model\ModelLists::FALLBACK, implode(', ', array_map('strval', $fallback)) ?: '—');
        foreach (\OpenCCK\App\Agent\Model\ModelLists::OTHER as $category => $setting) {
            // the list of sleep is read at each pass, so it is shown as it is now
            $list = $category === 'sleep' ? $sleepModels() : $modelLists->other($category);
            $parts[] = sprintf('%s (%s): %s', $category, $setting, implode(', ', $list) ?: '—');
        }
        // which providers answer now, and what a subscription has: a model the owner names is looked for there first
        $providers = [];
        foreach ($modelRoles->providers() as $provider) {
            $providers[] = in_array($provider, \OpenCCK\Domain\Agent\ModelRef::SUBSCRIPTIONS, true)
                ? sprintf(\Mercurius\I18n\t('self.models.subscription'), $provider, implode(', ', $modelRoles->catalogOf($provider)) ?: '—')
                : $provider;
        }
        // spec: brief/models.md#усилие-мышления — the effort of the roles in the context of this conversation, and where it is from
        $meta = $conversations->meta($c->conversationId);
        $effort = $meta === null ? '' : "\n\n" . $effortCommands->summary($c->member, $meta);
        // spec: brief/models.md#провайдеры-по-списку-hermes — the names, the billing, what is not connectable yet
        // spec: brief/models.md#провайдер-nvidia — its names, its limit and the terms the agent owner has to know
        return \Mercurius\I18n\t('self.models') . "\n\n" . \Mercurius\I18n\t('self.models.hermes') . "\n\n" . \Mercurius\I18n\t('self.models.nvidia') . "\n\n" . \Mercurius\I18n\t('self.models.gemini_key')
            // spec: brief/models.md#тариф-ключа-gemini — the billing of the key as it is at the moment of the call
            . "\n\n" . sprintf(\Mercurius\I18n\t('self.models.gemini_billing'), \OpenCCK\App\Service\GeminiCommands::billingText($geminiBilling))
            // spec: brief/models.md#модель-чата
            // spec: brief/models.md#команды-model-и-effort — and what is chosen for this chat at the moment of the call
            . "\n\n" . \Mercurius\I18n\t('self.models.chat_choice')
            . ($meta === null ? '' : ' ' . sprintf(\Mercurius\I18n\t('self.models.chat_now'), $chatChoices->show($meta->messenger, $meta->chatId, $meta->threadId)))
            . "\n\n" . sprintf(\Mercurius\I18n\t('self.models.providers'), implode('; ', $providers))
            . "\n\n" . sprintf(\Mercurius\I18n\t('self.models.now'), "\n- " . implode("\n- ", $parts)) . $effort . \Mercurius\I18n\t('self.models.peers');
    },
    // spec: brief/skills-mcp.md#ящики-участников-и-проектов — how a mailbox is connected and who confirms sending; whether
    // the tools are there and whether the one who asks may use them is counted at the call
    'mail' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => \Mercurius\I18n\t('self.mail') . "\n\n" . sprintf(
        \Mercurius\I18n\t('self.mail.now'),
        $tools->get('mcp_mail_mail_list') !== null ? \Mercurius\I18n\t('self.mail.installed') : \Mercurius\I18n\t('self.mail.not_installed'),
        $c->member->role->may(\OpenCCK\Domain\Entity\Permission::Mail) ? \Mercurius\I18n\t('self.mail.power_yes') : \Mercurius\I18n\t('self.mail.power_no'),
    ),
    // spec: brief/memory.md#словари — where memory keeps what, and the owner's table of words as it is now
    'memory' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => \Mercurius\I18n\t('self.memory') . "\n\n"
        . \Mercurius\I18n\t('self.memory.aliases') . "\n" . $memoryAliases->list(),
    // spec: brief/connections.md#веб-приложение — the web app is built with the version of the instance (WEB_VERSION)
    'version' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => sprintf(\Mercurius\I18n\t('self.version'), $version, \OpenCCK\App\Service\CorePrompt::VERSION)
        . ($config->appUrl !== null && strtolower(\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'WEB_URL') ?? '') !== 'off'
            ? sprintf(\Mercurius\I18n\t('self.version.web'), rtrim($config->appUrl, '/') . '/', $version)
            : ''),
    // spec: brief/agent-loop.md#запреты — the terms of grants, the grants of areas and the bans, on demand
    'permissions' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => \Mercurius\I18n\t('self.permissions'),
    // spec: brief/scheduler.md#место-итога-задания — how jobs are set, moved and where their reports go
    'jobs' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => \Mercurius\I18n\t('self.jobs'),
    // spec: brief/agent-loop.md#службы-песочницы — what a daemon is, and those of the context of the run as they are now
    'daemons' => static function (\OpenCCK\App\Agent\Tool\ToolContext $c) use ($daemonRepository, $daemonSupervisor): string {
        if ($daemonSupervisor === null || $daemonRepository === null) {
            return \Mercurius\I18n\t('self.daemons_off');
        }
        $context = \OpenCCK\App\Agent\Tool\Sandbox\DaemonTool::contextOf($c);
        $list = array_map(\OpenCCK\App\Agent\Tool\Sandbox\DaemonTool::line(...), $daemonRepository->list($context));
        return \Mercurius\I18n\t('self.daemons') . "\n" . ($list === [] ? sprintf(\Mercurius\I18n\t('tool.daemon.none'), $context) : implode("\n", $list));
    },
    // spec: brief/orchestration.md#этапы-и-план — how long work is kept: the plan and the subagents
    'work' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => \Mercurius\I18n\t('self.work'),
    // spec: brief/servers.md#ключи-ssh-в-песочнице — how keys are made, brought and used; the caller's keys are read at the call
    'ssh_keys' => static function (\OpenCCK\App\Agent\Tool\ToolContext $c) use ($sshKeys): string {
        $names = $sshKeys === null ? [] : array_map(static fn(\OpenCCK\Domain\Ssh\SshKey $k): string => $k->name . ' ' . $k->fingerprint, $sshKeys->of($c->member->id));
        return \Mercurius\I18n\t('self.ssh_keys') . ($names === [] ? \Mercurius\I18n\t('tool.ssh_key.none') : implode("\n", $names));
    },
    // spec: brief/skills-mcp.md#подстановка-секретов — the layers of secrets and how a project gets them; in a project its
    //       secret names and what it inherits are read at the call, never values
    'secrets' => static function (\OpenCCK\App\Agent\Tool\ToolContext $c) use ($vault, $secretInheritance): string {
        $context = $c->policy->mcpContext ?? \OpenCCK\Domain\Agent\WorkContext::member($c->member->id);
        if (preg_match('~^project:(\d+)$~', $context, $m) !== 1) {
            return \Mercurius\I18n\t('self.secrets') . "\n\n" . \Mercurius\I18n\t('self.secrets.mcp') . "\n\n" . \Mercurius\I18n\t('self.secrets.http');
        }
        $names = array_map(static fn(array $s): string => $s['name'], $vault->projectNames((int) $m[1]));
        $now = $secretInheritance->of($context);
        $word = static fn(bool $on): string => \Mercurius\I18n\t($on ? 'service.server_commands.inherit_on_word' : 'service.server_commands.inherit_off_word');
        return \Mercurius\I18n\t('self.secrets') . "\n\n" . \Mercurius\I18n\t('self.secrets.mcp') . "\n\n" . \Mercurius\I18n\t('self.secrets.http') . "\n\n" . sprintf(\Mercurius\I18n\t('self.secrets_here'), $names === [] ? '—' : implode(', ', $names), $word($now['projectOwner']), $word($now['agent']));
    },
    // spec: brief/connections.md#наблюдаемость-машин — whether machines can connect and the machines of the caller's context
    'machines' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => (new \OpenCCK\App\Agent\Tool\Self\MachinesTopic($machineRepository, $machineHub, $machinesOff))->text($c),
    // spec: brief/agent-loop.md#прокси-для-команд-песочницы — whether the door is open and where it leads, as of now
    'proxy' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => \OpenCCK\Infrastructure\Proxy\DoorSettings::about($_ENV),
    // spec: brief/agent-loop.md#ресурсы-сервера-и-песочницы — the server and the sandbox of the one who asks, at the call
    'resources' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => (new \OpenCCK\App\Agent\Tool\Self\ResourcesTopic(new \OpenCCK\Infrastructure\Host\HostResources('/proc', '/sys/fs/cgroup', dirname(__DIR__) . '/storage'), $sandbox))->text($c),
    // spec: brief/agent-loop.md#версии-nodejs — how another Node is installed and chosen, and the versions of the one who asks
    'runtimes' => static fn(\OpenCCK\App\Agent\Tool\ToolContext $c): string => (new \OpenCCK\App\Agent\Tool\Self\RuntimesTopic($sandbox))->text($c),
    // spec: brief/skills-mcp.md#запись-агентом-и-состояние-подключений — how an entry is written and approved; the connections of
    //       the caller's context and their states are read at the call
    'mcp' => static function (\OpenCCK\App\Agent\Tool\ToolContext $c) use ($mcpServers, $mcpManager): string {
        $context = $c->policy->mcpContext ?? \OpenCCK\Domain\Agent\WorkContext::member($c->member->id);
        $lines = [];
        foreach ($mcpServers->inContext($context) as $server) {
            $tools = count($mcpManager->tools($server->key()));
            $lines[] = '- ' . $server->name . ': ' . \Mercurius\I18n\t('service.mcp_commands.state.' . $server->status) . ($tools > 0 ? ', ' . $tools : '') . ($server->note === '' ? '' : ' (' . mb_substr($server->note, 0, 160) . ')');
        }
        return \Mercurius\I18n\t('self.mcp.connect') . "\n\n" . sprintf(\Mercurius\I18n\t('self.mcp'), $context) . "\n" . ($lines === [] ? \Mercurius\I18n\t('self.mcp.none') : implode("\n", $lines));
    },
]));
// spec: brief/agent-loop.md#чего-у-собеседника-нет-и-как-это-получить — what the one the agent talks to lacks and how it could come
$tools->register(new \OpenCCK\App\Agent\Tool\Self\UnavailableToolsTool($tools, static fn(string $context): array => array_map(
    static fn(\OpenCCK\Domain\Mcp\McpConnection $s): array => ['name' => $s->name, 'status' => $s->status, 'note' => $s->note],
    $mcpServers->inContext($context),
)));

// spec: brief/operations.md#второй-мессенджер-websocket-api — members with a key talk to the agent over WebSocket
$wsApiGateway = new \OpenCCK\App\Api\WsApiGateway($wsMessenger, $wsApiKeys, static fn(\Mercurius\Messenger\IncomingMessage $m): bool => $dispatcher->dispatch($m), static function (\Mercurius\Messenger\IncomingCallback $c) use ($dispatcher): void {
    $dispatcher->dispatchCallback($c);
}, (new \OpenCCK\App\Api\WsApiLists($projectRepository))(...));
$wsApiSocket = new \OpenCCK\Infrastructure\API\Handler\WsApiSocketHandler($wsApiGateway);
// spec: brief/connections.md#клиент-как-мессенджер-и-устройство — desktop clients of /connect/ws ride the same gateway
$deviceChat->useGateway($wsApiGateway);
// a member who is no longer active: their WebSocket API connections and app devices end at once (MembersTool)
$memberLeft = static function (int $member) use ($wsApiGateway, $machineRepository, $machineHub): void {
    $wsApiGateway->closeMember($member);
    foreach ($machineRepository->live() as $device) {
        if ($device->memberId === $member && $device->type === \OpenCCK\Domain\Machine\Machine::TYPE_CHAT) {
            $machineHub->close($device->id);
        }
    }
};
// spec: brief/client-app.md#устройство-протокола — chats, history and events of the client app over /connect/ws
$appChatRepository = new \OpenCCK\Infrastructure\Repository\PostgresAppChatRepository($db);
$appChats = new \OpenCCK\App\Api\AppChats($appChatRepository, $projectRepository, $groupRepository, $members, $logger);
// spec: brief/client-app.md#личный-чат-становится-общим — not while the agent works there; the open conversation goes on
//      as one of a group: in the project of the chat, without the memory of a private one
$appChats->useConversations(
    static function (string $chat) use ($conversations, $runQueue): bool {
        $id = $conversations->openId(\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, $chat);
        return $id !== null && $runQueue->busy($id);
    },
    static function (string $chat) use ($conversations, $audience): void {
        $id = $conversations->openId(\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, $chat);
        if ($id !== null) {
            $conversations->setContext($id, null);
            $audience->remember($id, false);
        }
    },
);
$appHistory = new \OpenCCK\App\Api\AppHistory(
    new \OpenCCK\Infrastructure\Repository\PostgresAppMessageRepository($db),
    \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'A2A_NAME') ?? 'Mercurius',
    $appChatRepository,
);
// spec: brief/client-app.md#подробности-шага — the steps of runs in the chats of the client app and what is behind them
$runSteps = new \OpenCCK\Infrastructure\Repository\PostgresRunStepRepository($db);
$runQueue->useSteps($runSteps);
$appSteps = new \OpenCCK\App\Api\AppSteps($runSteps, $appChatRepository, $projectRepository);
$appHistory->useSteps($appSteps);
$appSteps->useSpans(static fn(array $ids): array => $runs->spans($ids));
// spec: brief/channels.md#сводка-хода — what a run did, under its answer in other messengers, with the way to the app
$runLinks = new \OpenCCK\App\Service\RunLinks(
    $botMiniApp,
    $config->appUrl !== null && $config->appUrl !== '' && strtolower(\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'WEB_URL') ?? '') !== 'off' ? $config->appUrl : null,
);
$telegramMessenger?->quietLinks([...$runLinks->beginnings(), ...$runLinks->tabBeginnings()]);
// spec: brief/internet.md#ссылка-на-вкладку — a person opens a tab of the browser by an address the tool gives
$browserTool?->useLinks($runLinks->tab(...));
$jobQuestions->useTabLinks($runLinks->tab(...));
$runQueue->useSummary($runLinks, static fn(): string => $settingsService->current('STEPS_SUMMARY') ?? 'auto');
$chat->useDiff(new \OpenCCK\App\Service\DiffCommands($runSteps, $appSteps, $messenger, $runLinks));
$appSteps->useRuns(static fn(int $run): ?int => $runs->find($run)?->memberId, $appChats->canRead(...));
$runningSteps = new \OpenCCK\App\Agent\Step\RunningSteps();
$runQueue->useRunning($runningSteps);
// spec: brief/client-app.md#ход-субагента — what subagents do is kept under the chat of their orchestrator; a run of
//      a job has no chat, so nothing is kept of its subagents
$subagentSteps = new \OpenCCK\App\Agent\Delegation\SubagentSteps(
    $runSteps,
    $runningSteps,
    static function (int $conversation) use ($conversations): ?string {
        $meta = $conversations->meta($conversation);
        return $meta === null || $meta->messenger === \OpenCCK\App\Job\Scheduler::MESSENGER ? null : \OpenCCK\App\Service\RunLinks::chatOfSteps($meta->chatId, $meta->threadId === '' ? null : $meta->threadId);
    },
    static function (string $chat, array $event) use ($wsMessenger): void {
        if (str_starts_with($chat, \Mercurius\Messenger\Websocket\WebsocketMessenger::PREFIX)) {
            $wsMessenger->publish($chat, $event);
        }
    },
    $logger,
);
$subagents->useSteps($subagentSteps);
// spec: brief/network.md#управление-по-a2a — a turn a peer started is kept and read as a turn of a member
$a2aServer?->useSteps(static fn(\OpenCCK\Domain\Agent\Run $run): ?\OpenCCK\App\Agent\RunObserver => $subagentSteps->observer($run->id, $run->conversationId));
$appSteps->useRunning($runningSteps, static fn(int $run): bool => $runs->find($run)?->status->isActive() === true);
$dailyCleanup->add('run_steps', static function () use ($runSteps): void {
    $runSteps->prune(30);
});
$wsMessenger->useAudience($appChats->audience(...));
$wsMessenger->useKinds($appChats->kind(...));
// spec: brief/client-app.md#файлы-клиентского-приложения — the files of the chats, for download with a one-time ticket
$appFiles = new \OpenCCK\App\Api\AppFiles(shelf: $fileShelf);
if ($fileShelf->max() > 0) {
    $wsMessenger->useShelf($fileShelf->keep(...), $fileShelf->max());
}
$appFileTickets = new \OpenCCK\App\Api\AppFileTickets(null, static function (int $device) use ($machineRepository, $members, $peerRepository): bool {
    $peer = \OpenCCK\App\Peer\PeerControl::memberOf($device);
    if ($peer === null) {
        return $machineRepository->byId($device)?->status === \OpenCCK\Domain\Machine\Machine::ACTIVE;
    }
    // a peer whose keys were taken back spends no ticket it took before
    return $members->find($peer)?->status === \OpenCCK\Domain\Entity\MemberStatus::Active
        && array_filter($peerRepository->keys(), static fn(array $k): bool => $k['member'] === $peer && !$k['revoked']) !== [];
});
$wsMessenger->useRecorder(static function (string $chat, array $frame) use ($appHistory, $appFiles): void {
    // spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — the history of a place of another messenger is its feed
    if (!str_starts_with($chat, \Mercurius\Messenger\Websocket\WebsocketMessenger::PREFIX)) {
        return;
    }
    $appHistory->sent($chat, $frame);
    $appFiles->recorded($chat, $frame);
});
// spec: brief/client-app.md#чаты-клиентского-приложения — a shared chat answers every message unless it asks for a mention
$groupGate->knowMention(\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, '@agent');
$groupGate->addressedAlways(static fn(\Mercurius\Messenger\IncomingMessage $m): bool => $m->messenger === \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME
    && $appChats->answersEvery($m->chatId));
// spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — the places of Telegram and Slack: their feed, its live events
//      and messages of members sent there from the bot under the author line
$appPlaces = new \OpenCCK\App\Api\AppPlaces(
    $placeFeedRepository,
    $messenger,
    $wsMessenger,
    $members,
    $groupRepository,
    static fn(string $fileId, int $max): ?string => $messenger->download($fileId, $max),
    $logger,
    \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'A2A_NAME') ?? 'Mercurius',
    shelf: $fileShelf,
);
$placeFeed->useListener($appPlaces->fed(...));
$placeFeed->useRelay($appPlaces->relayed(...));
// spec: brief/client-app.md#состояние-хода-в-месте — the readers of a place see that the agent works there
$messenger->useStatusListener($appPlaces->status(...));
// spec: brief/client-app.md#состояние-хода-в-месте — the time of a turn is counted from its run, not from the last news of it
$turnBegan = static function (string $chat) use ($conversations, $runs, $logger): ?string {
    try {
        $place = \OpenCCK\App\Api\AppPlaces::parse($chat);
        $id = $place === null
            ? $conversations->openId(\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, $chat)
            : $conversations->openId($place->messenger, $place->chatId, $place->threadId);
        return $id === null ? null : $runs->startedAt($id)?->setTimezone(new \DateTimeZone('UTC'))->format('c');
    } catch (\Throwable $e) {
        $logger->warning('The beginning of a turn is not known', ['error' => $e::class]);
        return null;
    }
};
$appPlaces->useBeginning($turnBegan);
$wsMessenger->useBeginning($turnBegan);
$appProtocol = new \OpenCCK\App\Api\AppProtocol(
    $appChats,
    $appHistory,
    $wsMessenger,
    static fn(\Mercurius\Messenger\IncomingMessage $m): bool => $dispatcher->dispatch($m),
    $logger,
    array_values(array_filter([
        \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME,
        $telegram->enabled ? \Mercurius\Messenger\Telegram\TelegramMessenger::NAME : null,
        $slackGateway !== null ? \Mercurius\Messenger\Slack\SlackMessenger::NAME : null,
    ])),
    // the same stop as /stop: the open conversation of the chat
    static fn(\OpenCCK\Domain\Entity\Member $m, string $chat): bool => $runQueue->stop(
        $conversations->openConversation($m->id, \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, $chat),
    ),
    // who asked for the running request of an app chat; the conversation is the chat's, whoever opened it
    static function (string $chat) use ($appChatRepository, $conversations, $runs): ?int {
        $id = \OpenCCK\Domain\Messenger\AppChat::idOf($chat);
        $found = $id === null ? null : $appChatRepository->find($id);
        return $found === null ? null
            : $runs->active($conversations->openConversation($found->creatorId, \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, $chat))?->memberId;
    },
    null,
    // spec: brief/client-app.md#раскладка-панелей — the layout of panes of a member, the same on every device
    $appLayouts = new \OpenCCK\App\Api\AppLayouts(new \OpenCCK\Infrastructure\Repository\PostgresAppLayoutRepository($db), $appChats, $logger),
    $appFiles,
    $appFileTickets,
    $appPlaces,
);
$appProtocol->useSettings($settingsService->list(...));
// spec: brief/client-app.md#ход-ждёт-решения
$appProtocol->useWaitingChats($runQueue->waitingChats(...));
// spec: brief/client-app.md#отзыв-сообщения — a message sent during a run is taken back until the model gets it
$appProtocol->useWithdrawal(
    static function (string $chat, string $message) use ($conversations, $runQueue): bool {
        $id = $conversations->openId(\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, $chat);
        return $id !== null && $runQueue->withdraw($id, $message);
    },
    $waitingNotes = static function (string $chat) use ($conversations, $runQueue): array {
        $id = $conversations->openId(\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, $chat);
        return $id === null ? [] : $runQueue->waitingNotes($id);
    },
);
$appHistory->useWaiting($waitingNotes);
$noteTold = static function (int $conversationId, array $messageIds, bool $waiting, bool $got = false) use ($conversations, $wsMessenger, $appHistory, $logger): void {
    $meta = $conversations->meta($conversationId);
    if ($meta === null || $meta->messenger !== \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME) {
        return;
    }
    $told = [];
    /** @var mixed $id */
    foreach ($messageIds as $id) {
        if (is_string($id)) {
            $told[] = $id;
        }
    }
    // what the chat shows must not stop the run
    try {
        if ($got) {
            // spec: brief/client-app.md#порядок-ленты — kept before it is told: a page read after the event has the new order
            $appHistory->taken($meta->chatId, $told);
        }
        foreach ($told as $id) {
            $wsMessenger->publish($meta->chatId, ['type' => 'note', 'message' => $id, 'state' => $waiting ? 'waiting' : 'taken'] + ($waiting ? [] : ['moved' => $got]));
        }
    } catch (\Throwable $e) {
        $logger->error('App note not told', ['conversation' => $conversationId, 'error' => $e->getMessage()]);
    }
};
$runQueue->onNotes($noteTold);
$loop->onNotesTaken(static fn(int $conversationId, array $messageIds) => $noteTold($conversationId, $messageIds, false, true));
// spec: brief/channels.md#режим-агента-в-месте — the agent owner switches a group from the app
$appProtocol->useGroupMode(static fn(\OpenCCK\Domain\Messenger\Place $place, bool $free): bool => $groupGate->setMode($place->messenger, $place->chatId, $place->threadId, $free) !== null);
// spec: brief/client-app.md#окна-приложения — the windows of the client app of a member, the same on every device
$appWindows = new \OpenCCK\App\Api\AppWindows(new \OpenCCK\Infrastructure\Repository\PostgresAppWindowRepository($db), $appChats);
$appProtocol->useWindows($appWindows);
// spec: brief/client-app.md#задания-и-службы-в-приложении — the jobs of a context in the app, live
$appJobs = new \OpenCCK\App\Api\AppJobs($jobRepository, $scheduler, $jobManage, $projectRepository, $jobQuestions);
$appJobs->useRunLog($jobRuns);
$appProtocol->useJobs($appJobs, static fn(int $id): ?\OpenCCK\Domain\Entity\Member => $members->find($id));
$appLayouts->useJobs($appJobs->sees(...));
$appWindows->useJobs($appJobs->sees(...));
// spec: brief/client-app.md#задания-и-службы-в-приложении — the browser tabs of a context, in a panel
$appBrowserControl = null;
if ($browserClient !== null) {
    $appBrowserTabs = new \OpenCCK\App\Api\AppBrowserTabs(
        $browserClient,
        $appJobs->sees(...),
        static function (\OpenCCK\Domain\Entity\Member $m, string $context) use ($projectRepository): bool {
            if ($m->isAgentOwner() || $context === 'member:' . $m->id) {
                return true;
            }
            $project = preg_match('/^project:(\d+)$/D', $context, $p) === 1 ? $projectRepository->find((int) $p[1]) : null;
            return $project !== null && $project->levelOf($m, $projectRepository->memberLevel($project->id, $m->id))?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true;
        },
        static function (int $projectId) use ($projectRepository, $members): ?int {
            $project = $projectRepository->find($projectId);
            return $project === null ? null : ($project->ownerId ?? $members->agentOwner()?->id);
        },
        static fn(string $context) => $appProtocol->contextChanged('browser', $context),
        // a chat, a job or a daemon by its name, for who may see it
        static function (\OpenCCK\Domain\Entity\Member $m, string $holder) use ($conversations, $appChats, $appJobs, $jobRepository, $daemonRepository): string {
            if (preg_match('/^(chat|job|daemon):(\d{1,18})$/D', $holder, $p) !== 1) {
                return '';
            }
            $id = (int) $p[2];
            if ($p[1] === 'job') {
                $job = $jobRepository->find($id);
                return $job !== null && $appJobs->seesJob($m, $job) ? $job->title : '';
            }
            if ($p[1] === 'daemon') {
                return $daemonRepository?->find($id)->name ?? '';
            }
            $meta = $conversations->meta($id);
            $address = $meta === null ? '' : \OpenCCK\App\Service\RunLinks::chatOfSteps($meta->chatId, $meta->threadId === '' ? null : $meta->threadId);
            if ($meta === null || !$appChats->canRead($m, $address)) {
                return '';
            }
            $place = \OpenCCK\App\Api\AppPlaces::parse($address) ?? new \OpenCCK\Domain\Messenger\Place(\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, $meta->chatId);
            $title = $appChats->titleOf($place);
            return $title === $meta->chatId ? '' : $title;
        },
    );
    $appProtocol->useBrowserTabs($appBrowserTabs);
    // spec: brief/internet.md#управление-вкладкой — who may watch a tab acts in it too
    $appBrowserControl = new \OpenCCK\App\Api\AppBrowserControl($browserClient, $appBrowserTabs, $logger, static fn(string $context) => $appProtocol->contextChanged('browser', $context));
    $appProtocol->useBrowserControl($appBrowserControl, $runLinks->tabBeginnings());
    $browserTool?->onTabs(static fn(string $context) => $appProtocol->contextChanged('browser', $context));
}
// spec: brief/client-app.md#задания-и-службы-в-приложении — the subagents of a context, in a panel
$appProtocol->useSubagents($appSubagents = new \OpenCCK\App\Api\AppSubagents($delegationRepository, $background, $appJobs->sees(...)));
$contextOfRun = static function (int $run) use ($runs, $conversations): ?string {
    $of = $runs->find($run);
    return $of === null ? null : $conversations->meta($of->conversationId)->context ?? 'member:' . $of->memberId;
};
$appSubagents->useGiven(static function (\OpenCCK\Domain\Entity\Member $m, string $context) use ($runningSteps, $runSteps, $appSteps, $contextOfRun): array {
    $out = [];
    // the running ones first: a call that ends in between is told once, by its key, and never lost
    foreach ($runningSteps->given() as $g) {
        $parts = $contextOfRun($g['run']) === $context ? $appSteps->given($m, $g['run'], $g['chat'], $g['parts']) : null;
        if ($parts !== null) {
            $out[] = ['run' => $g['run'], 'call' => $g['call'], 'parts' => $parts, 'going' => true];
        }
    }
    foreach ($runSteps->givenInContext($context, 30) as $step) {
        /** @var list<array{run: ?int, goal: string, state: string}> $given */
        $given = is_array($step->info['parts'] ?? null) ? $step->info['parts'] : [];
        $parts = $appSteps->given($m, $step->runId, $step->chatId, $given);
        if ($parts !== null) {
            $out[] = ['run' => $step->runId, 'call' => $step->callId, 'parts' => $parts, 'going' => false];
        }
    }
    return $out;
});
if ($daemonCommands !== null) {
    $appProtocol->useDaemons($daemonCommands);
}
if ($backgroundCommands !== null) {
    $appProtocol->useBackground(new \OpenCCK\App\Api\AppBackground($backgroundCommands, $appJobs->sees(...), (new \OpenCCK\App\Agent\Tool\Sandbox\BackgroundCommandTool($backgroundCommands, $projectRepository))->stops(...)));
    $backgroundCommands->onChange(static fn(string $context) => $appProtocol->contextChanged('background', $context));
}
// spec: brief/client-app.md#группы-возможностей — what this agent has to work with, asked at each call; the clients hear
//      when a service comes up or falls
$appProtocol->useGroups($capabilityGroups = new \OpenCCK\App\Api\CapabilityGroups([
    \OpenCCK\App\Api\CapabilityGroups::BROWSER => static fn(): bool => $browserClient !== null && $serviceModules->up(\OpenCCK\App\Agent\Tool\Web\BrowserTool::MODULE),
    \OpenCCK\App\Api\CapabilityGroups::DAEMONS => static fn(): bool => $daemonCommands !== null,
    \OpenCCK\App\Api\CapabilityGroups::FILES => static fn(): bool => $sandbox !== null,
    \OpenCCK\App\Api\CapabilityGroups::MACHINES => static fn(): bool => $machinesOff === null,
]));
$serviceModules->onChange($appProtocol->groupsChanged(...));
// spec: brief/client-app.md#события-панелей — the panels of a context are told when what they show changes
$appProtocol->usePanels($appJobs->sees(...), static fn(int $id): ?\OpenCCK\Domain\Entity\Member => $members->find($id));
$daemonRepository?->watch(static fn(string $context) => $appProtocol->contextChanged('daemons', $context));
$mcpServers->watch(static fn(string $context) => $appProtocol->contextChanged('mcp', $context));
$skillLibrary->onChange(static fn(?int $project) => $appProtocol->contextChanged('skills', $project === null ? 'global' : 'project:' . $project));
// spec: brief/skills-mcp.md#раскрытие-по-проводу — the panels of skills hear when the list or the consent of a machine changed
$machineChanged = static function (\OpenCCK\Domain\Machine\Machine $m) use ($appProtocol): void {
    $appProtocol->contextChanged('skills', 'global');
    foreach (array_keys($m->projectFolders) as $project) {
        $appProtocol->contextChanged('skills', 'project:' . $project);
    }
    // spec: brief/client-app.md#события-панелей — the panels of machines: the context of the machine and the projects of its folders
    foreach ([...\OpenCCK\App\Api\AppMachines::contextsOf($m), ...($m->projectId === null ? ['global'] : []), ...array_map(static fn(int $id): string => 'project:' . $id, $m->blockedProjects)] as $context) {
        $appProtocol->contextChanged('machines', $context);
    }
};
$machineSkills->onChange($machineChanged);
$machineControl->onChange($machineChanged);
// spec: brief/client-app.md#задания-и-службы-в-приложении — the machines of a context in a panel and on the page of a project
$appProtocol->useMachinesPanel($appMachines = new \OpenCCK\App\Api\AppMachines($machineRepository, $machineSkillList, $machineHub->online(...), $appJobs->sees(...), $machineCards->holder(...), static function (\OpenCCK\Domain\Entity\Member $m, int $id) use ($projectRepository): bool {
    $project = $projectRepository->find($id);
    return $project !== null && $project->levelOf($m, $projectRepository->memberLevel($id, $m->id))?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true;
}, $machineControl, static fn(int $id): ?\OpenCCK\Domain\Entity\Member => $members->find($id), $machineWatch));
// spec: brief/skills-mcp.md#раскрытие-по-проводу — the tool machines names what of the skills of each machine a run gets
$machinesTool->useSkills(static fn(\OpenCCK\Domain\Entity\Member $m, \OpenCCK\Domain\Machine\Machine $machine, ?int $project): array => $appMachines->skillCounts($machine, $project));
$delegationRepository->watch(static function (int $conversation, int $member) use ($appProtocol, $conversations): void {
    $appProtocol->contextChanged('subagents', $conversations->meta($conversation)->context ?? 'member:' . $member);
});
$subagentSteps->watch(static function (int $run) use ($appProtocol, $contextOfRun): void {
    $context = $contextOfRun($run);
    if ($context !== null) {
        $appProtocol->contextChanged('subagents', $context);
    }
});
$jobRepository->watch(static fn(\OpenCCK\Domain\Job\Job $job) => $appProtocol->jobChanged($job));
$jobQuestions->useChanged(static fn(\OpenCCK\Domain\Job\Job $job) => $appProtocol->jobChanged($job));
// spec: brief/client-app.md#отметки-проектов — a run ended: the project is marked in the list of projects
$scheduler->onEnded($appProtocol->jobEnded(...));
// spec: brief/client-app.md#вид-чат — the open projects of the list of chats, the same on every device of the member
$appProtocol->useSidebarNodes(new \OpenCCK\App\Api\AppSidebarNodes(new \OpenCCK\Infrastructure\Repository\PostgresAppSidebarNodeRepository($db), $appChats));
// spec: brief/client-app.md#голос-в-клиентском-приложении — the record button while speech is recognised: the whisper
//      service answers or a speech model is set, as for a voice of Telegram
$appProtocol->useSpeech(static fn(): bool => $mediaSettings->models('speech') !== []);
// spec: brief/client-app.md#диктовка-удержанием-пробела — a dictation is recognised by the models of speech in the order
//      a voice message is, the member's preferred one first; the member's way for voice off — no dictation
$appProtocol->useDictation(new \OpenCCK\App\Api\AppDictation(
    $appFiles,
    $wsMessenger,
    static function (\OpenCCK\Domain\Entity\Member $m, string $bytes, string $name, ?string $model) use ($mediaModels, $mediaSettings, $mediaPrefs): ?string {
        // spec: brief/client-app.md#выбор-модели-диктовки — the model the device chose, checked against the member's list
        $refs = $model !== null ? [$model] : \OpenCCK\App\Agent\Media\MediaPrefs::candidates($mediaSettings, 'speech', $mediaPrefs->of($m->id, 'voice')->model);
        $call = new \OpenCCK\Infrastructure\Media\MediaCall(null, null, new \Amp\TimeoutCancellation(120));
        return $mediaModels->first($refs, static fn(string $ref): \OpenCCK\Infrastructure\Media\MediaAnswer => $mediaModels->transcribe($ref, $bytes, $name, $call))->text;
    },
    static fn(\OpenCCK\Domain\Entity\Member $m): bool => $mediaPrefs->of($m->id, 'voice')->mode !== 'off',
    $logger,
));
// spec: brief/client-app.md#потоковая-диктовка — a dictation recognised while spoken by the model of speech that takes a
//      stream (MEDIA_SPEECH_STREAM_MODEL, openai:<model> by the key of OpenAI), through the models' route; its own pool,
//      as a socket that became a websocket leaves the pool
$speechStreamHttp = \OpenCCK\Infrastructure\Http\HttpClients::create($llmSettings->routeUri(), $logger);
// spec: brief/internet.md#сервис-nemotron-без-настройки — the module of this host is reached directly, not by the models' route
// spec: brief/internet.md#сервис-parakeet-без-настройки — parakeet speaks the same stream as nemotron
$speechStreamLocalHttp = \OpenCCK\Infrastructure\Http\HttpClients::create(null, $logger);
$appProtocol->useSpeechStreams(new \OpenCCK\App\Api\AppSpeechStreams(
    $speechStreamModel,
    static function (\OpenCCK\Domain\Entity\Member $m, string $ref) use ($speechStreamHttp, $speechStreamLocalHttp, $openAiKey): \OpenCCK\Infrastructure\Media\SpeechStream {
        foreach (\OpenCCK\Infrastructure\Config\MediaSettings::STREAM_MODULES as $module) {
            if (str_starts_with($ref, $module . ':')) {
                return new \OpenCCK\Infrastructure\Media\NemotronSpeechStream(\OpenCCK\Infrastructure\Media\AmpSpeechSocket::open(
                    $speechStreamLocalHttp,
                    \OpenCCK\Infrastructure\Media\NemotronSpeechStream::url(\OpenCCK\Infrastructure\Config\MediaSettings::moduleUrl($_ENV, $module)),
                    ['Authorization' => 'Bearer ' . (string) \OpenCCK\Infrastructure\Config\Env::raw($_ENV, strtoupper($module) . '_TOKEN')],
                    new \Amp\TimeoutCancellation(10),
                ));
            }
        }
        $socket = \OpenCCK\Infrastructure\Media\AmpSpeechSocket::open(
            $speechStreamHttp,
            \OpenCCK\Infrastructure\Media\OpenAiSpeechStream::url(\OpenCCK\Infrastructure\Media\MediaModels::OPENAI),
            ['Authorization' => 'Bearer ' . (string) $openAiKey],
            new \Amp\TimeoutCancellation(10),
        );
        return new \OpenCCK\Infrastructure\Media\OpenAiSpeechStream($socket, substr($ref, strlen('openai:')));
    },
    static fn(\OpenCCK\Domain\Entity\Member $m): bool => $mediaPrefs->of($m->id, 'voice')->mode !== 'off',
    static function (string $ref, int $ms, ?string $error) use ($llmCalls, $callCost, $logger): void {
        try {
            $llmCalls->record(new \OpenCCK\Domain\Entity\LlmCall(null, 'media-speech', $ref, $error === null ? 'stop' : null, $error === null ? null : 'media', 0, 0, 0, 0, 0, $callCost->of($ref, null), max(0, $ms), null, null));
        } catch (\Throwable $e) {
            $logger->warning('Speech stream was not recorded', ['error' => $e::class]);
        }
    },
    $logger,
));
// spec: brief/client-app.md#выбор-модели-диктовки — the models a member may dictate with: the list of speech and the
//      speech services of this host that answer; a stream only of what can be opened here
$appProtocol->useSpeechModels(new \OpenCCK\App\Api\AppSpeechModels(
    static function (\OpenCCK\Domain\Entity\Member $m) use ($mediaSettings, $mediaPrefs): array {
        $refs = \OpenCCK\App\Agent\Media\MediaPrefs::candidates($mediaSettings, 'speech', $mediaPrefs->of($m->id, 'voice')->model);
        foreach ($mediaSettings->localModels() as $module => $model) {
            if ($mediaSettings->localUp($module) && !in_array($module . ':' . $model, $refs, true)) {
                $refs[] = $module . ':' . $model;
            }
        }
        return $refs;
    },
    static function (string $ref) use ($mediaSettings, $openAiKey): bool {
        foreach (\OpenCCK\Infrastructure\Config\MediaSettings::STREAM_MODULES as $module) {
            if (str_starts_with($ref, $module . ':')) {
                return $mediaSettings->localUp($module);
            }
        }
        return $openAiKey !== null && preg_match('~^openai:[A-Za-z0-9._-]{1,80}$~', $ref) === 1;
    },
    $speechStreamModel,
));
// spec: brief/client-app.md#живой-разговор — a live conversation: the stream of speech of the dictation, a stream of its
//      own for each utterance; beside it the voiceprint module, while it answers, with the member's known voices only in
//      their personal chat (a group sees no names of theirs); the answers aloud by the first model of speech synthesis
$conversationVoices = $knownVoices ?? null;
$appProtocol->useConversations(
    new \OpenCCK\App\Api\AppConversations(
        $speechStreamModel,
        static function (\OpenCCK\Domain\Entity\Member $m, string $ref) use ($speechStreamHttp, $speechStreamLocalHttp, $openAiKey): \OpenCCK\Infrastructure\Media\SpeechStream {
            foreach (\OpenCCK\Infrastructure\Config\MediaSettings::STREAM_MODULES as $module) {
                if (str_starts_with($ref, $module . ':')) {
                    return new \OpenCCK\Infrastructure\Media\NemotronSpeechStream(\OpenCCK\Infrastructure\Media\AmpSpeechSocket::open(
                        $speechStreamLocalHttp,
                        \OpenCCK\Infrastructure\Media\NemotronSpeechStream::url(\OpenCCK\Infrastructure\Config\MediaSettings::moduleUrl($_ENV, $module)),
                        ['Authorization' => 'Bearer ' . (string) \OpenCCK\Infrastructure\Config\Env::raw($_ENV, strtoupper($module) . '_TOKEN')],
                        new \Amp\TimeoutCancellation(10),
                    ));
                }
            }
            return new \OpenCCK\Infrastructure\Media\OpenAiSpeechStream(\OpenCCK\Infrastructure\Media\AmpSpeechSocket::open(
                $speechStreamHttp,
                \OpenCCK\Infrastructure\Media\OpenAiSpeechStream::url(\OpenCCK\Infrastructure\Media\MediaModels::OPENAI),
                ['Authorization' => 'Bearer ' . (string) $openAiKey],
                new \Amp\TimeoutCancellation(10),
            ), substr($ref, strlen('openai:')));
        },
        static function (\OpenCCK\Domain\Entity\Member $m, string $chat) use ($voiceprintService, $serviceModules, $speechStreamLocalHttp, $conversationVoices): ?array {
            $url = $serviceModules->url(\OpenCCK\Infrastructure\Media\VoiceprintService::MODULE);
            if (!$voiceprintService->up() || $url === null) {
                return null;
            }
            [$known, $names] = $conversationVoices !== null && $chat === \Mercurius\Messenger\Websocket\WebsocketMessenger::PREFIX . 'p' . $m->id ? $conversationVoices->forMatching($m->id) : [[], []];
            $own = null;
            foreach ($names as $id => $name) {
                if (mb_strtolower(trim($name)) === mb_strtolower(trim($m->displayName ?? ''))) {
                    $own = $id;
                }
            }
            $socket = \OpenCCK\Infrastructure\Media\AmpSpeechSocket::open(
                $speechStreamLocalHttp,
                \OpenCCK\Infrastructure\Media\VoiceprintStream::url($url),
                ['Authorization' => 'Bearer ' . (string) $serviceModules->token(\OpenCCK\Infrastructure\Media\VoiceprintService::MODULE)],
                new \Amp\TimeoutCancellation(10),
            );
            return ['stream' => new \OpenCCK\Infrastructure\Media\VoiceprintStream($socket, $known), 'names' => $names, 'own' => $own];
        },
        static fn(): bool => $voiceprintService->up(),
        static fn(\OpenCCK\Domain\Entity\Member $m): bool => $mediaPrefs->of($m->id, 'voice')->mode !== 'off',
        static function (string $ref, int $ms, ?string $error) use ($llmCalls, $callCost, $logger): void {
            try {
                $llmCalls->record(new \OpenCCK\Domain\Entity\LlmCall(null, 'media-speech', $ref, $error === null ? 'stop' : null, $error === null ? null : 'media', 0, 0, 0, 0, 0, $callCost->of($ref, null), max(0, $ms), null, null));
            } catch (\Throwable $e) {
                $logger->warning('Conversation speech was not recorded', ['error' => $e::class]);
            }
        },
        $logger,
    ),
    static function (\OpenCCK\Domain\Entity\Member $m, string $text, ?string $model) use ($mediaModels, $mediaSettings): ?array {
        $call = new \OpenCCK\Infrastructure\Media\MediaCall(null, null, new \Amp\TimeoutCancellation(60));
        // spec: brief/client-app.md#голос-в-настройках-клиента — the voice the device chose first, then the list
        foreach ($mediaSettings->ordered('voice', null, null, $model) as $ref) {
            [$file] = $mediaModels->voice($ref, $text, $call);
            if ($file !== null) {
                return ['bytes' => $file['bytes'], 'type' => $file['type']];
            }
        }
        return null;
    },
    static fn(): bool => $mediaSettings->models('voice') !== [],
    static fn(): array => $mediaSettings->models('voice'),
);
// what the member's own voice in a chat of the messenger ws said comes to the chat as its event and into the history
$chat->useTranscripts(static function (\Mercurius\Messenger\IncomingMessage $m, array $said) use ($wsMessenger): void {
    if ($m->messenger !== \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME) {
        return;
    }
    foreach ($said as $file => $text) {
        $wsMessenger->transcribed($m->chatId, $m->messageId, $file, $text);
    }
});
// spec: brief/client-app.md#отметки-чатов — read and pinned chats, unread counts of the list in one query each
$appProtocol->useMarks(new \OpenCCK\App\Api\AppChatMarks(
    new \OpenCCK\Infrastructure\Repository\PostgresAppChatMarkRepository($db),
    new \OpenCCK\Infrastructure\Repository\PostgresAppMessageRepository($db),
    $placeFeedRepository,
));
// spec: brief/client-app.md#страница-проекта — the card of a project and its folder, read by the project's own user with
//      the limits of its owner, as the folder moves with it (ProjectFolders)
$appProtocol->useProjects($appProjects = new \OpenCCK\App\Api\AppProjects(
    $projectRepository,
    $members,
    $logger,
    $sandbox,
    $sandboxHolders->forProject(...),
    static function (\OpenCCK\Domain\Project\Project $project) use ($members, $policies, $agentOwnerDirectory): ?\OpenCCK\Domain\Agent\SandboxLimits {
        $projectOwner = $project->ownerId === null ? $agentOwnerDirectory->member() : $members->find($project->ownerId);
        return $projectOwner === null ? null : $policies->forMember($projectOwner)->sandbox;
    },
));
// spec: brief/client-app.md#обозреватель-файлов — the files of a context: who sees it is the rule of jobs, the folder and
//      its limits are those the agent works with there
$fileExplorer = null;
if ($sandbox instanceof \OpenCCK\App\Agent\Sandbox\LooksInSandbox) {
    $contextFolder = static function (string $context) use ($projectRepository, $sandboxHolders, $members, $policies, $agentOwnerDirectory): ?array {
        $project = preg_match('/^project:(\d+)$/D', $context, $x) === 1 ? $projectRepository->find((int) $x[1]) : null;
        $keeper = match (true) {
            $project !== null => $project->ownerId === null ? $agentOwnerDirectory->member() : $members->find($project->ownerId),
            preg_match('/^member:(\d+)$/D', $context, $x) === 1 => $members->find((int) $x[1]),
            $context === \OpenCCK\Domain\Agent\WorkContext::GLOBAL => $agentOwnerDirectory->member(),
            default => null,
        };
        $holder = $project !== null ? $sandboxHolders->forProject($project) : ($context === \OpenCCK\Domain\Agent\WorkContext::GLOBAL ? \OpenCCK\Sandbox\Workspace::AGENT_OWNERS : $keeper?->id);
        $limits = $keeper === null ? null : $policies->forMember($keeper)->sandbox;
        return $holder === null || $limits === null ? null : [$holder, $limits];
    };
    $appProtocol->useExplorer($fileExplorer = new \OpenCCK\App\Api\FileExplorer(
        $sandbox,
        $appJobs->sees(...),
        static function (\OpenCCK\Domain\Entity\Member $m, string $context) use ($projectRepository): bool {
            if (preg_match('/^project:(\d+)$/D', $context, $x) !== 1) {
                return $context === \OpenCCK\Domain\Agent\WorkContext::member($m->id) || ($context === \OpenCCK\Domain\Agent\WorkContext::GLOBAL && $m->isAgentOwner());
            }
            return $projectRepository->find((int) $x[1])?->levelOf($m, null) === \OpenCCK\Domain\Project\ProjectLevel::Owner;
        },
        $contextFolder,
        $logger,
    ));
    $mayChange = static function (\OpenCCK\Domain\Entity\Member $m, string $context) use ($projectRepository): bool {
        $project = preg_match('/^project:(\d+)$/D', $context, $x) === 1 ? $projectRepository->find((int) $x[1]) : null;
        return $project !== null
            ? $project->levelOf($m, $projectRepository->memberLevel($project->id, $m->id))?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true
            : $context === \OpenCCK\Domain\Agent\WorkContext::member($m->id);
    };
    $sourceGit = new \OpenCCK\App\Api\SourceGit($fileExplorer, new \OpenCCK\App\Agent\Sandbox\FolderGit($sandbox), $mayChange, $logger);
    $appProtocol->useGit($sourceGit);
    // a call that may have changed files ended, or a run stopped: the trees of the folder and of those around it read again
    $filesChanged = static function (int $holder) use ($appProtocol): void {
        foreach (\OpenCCK\App\Api\FileExplorer::contextsOf($holder) as $context) {
            $appProtocol->contextChanged('files', $context);
        }
    };
    $toolExecutor->onChanged($filesChanged);
    $fileExplorer->useMachines($machineExplorer);
    // the same for the folders of a machine; its coming and going shows in the sources and in the panel of machines
    $machineFilesChanged = static function (int $id) use ($appProtocol, $machineRepository): void {
        $machine = $machineRepository->byId($id);
        foreach ($machine === null ? [] : [...\OpenCCK\App\Api\AppMachines::contextsOf($machine), ...($machine->projectId === null ? [\OpenCCK\Domain\Agent\WorkContext::GLOBAL] : [])] as $context) {
            $appProtocol->contextChanged('files', $context);
        }
    };
    $toolExecutor->onMachineChanged($machineFilesChanged);
    $machineExplorer->onWatched($machineFilesChanged);
    $sourceChanged = static function (string $source, string $context) use ($machineFilesChanged, $filesChanged, $contextFolder): void {
        if (preg_match('/^machine:(\d+):/', $source, $x) === 1) {
            $machineFilesChanged((int) $x[1]);
            return;
        }
        $place = $contextFolder($context);
        if ($place !== null) {
            $filesChanged($place[0]);
        }
    };
    // spec: brief/client-app.md#правка-файлов
    $appProtocol->useEdits(new \OpenCCK\App\Api\SourceEdits($fileExplorer, $sandbox, $mayChange, $sourceChanged, $logger));
    // spec: brief/client-app.md#действия-git-и-удалённые-репозитории — what a person does to a repository
    $appProtocol->useDeeds(new \OpenCCK\App\Api\SourceDeeds(
        $fileExplorer,
        $sourceGit,
        $sandbox,
        $vault,
        $sshKeys,
        $gitPeople,
        $mayChange,
        $sourceChanged,
        $logger,
    ));
    $machineHub->onPresence(static function (int $id) use ($machineRepository, $machineChanged, $machineFilesChanged, $logger): void {
        \Amp\async(static function () use ($id, $machineRepository, $machineChanged, $machineFilesChanged): void {
            $machine = $machineRepository->byId($id);
            if ($machine !== null) {
                $machineChanged($machine);
                $machineFilesChanged($id);
            }
        })->catch(static function (\Throwable $e) use ($logger): void {
            $logger->warning('The presence of a machine was not told', ['error' => $e::class]);
        });
    });
    $runQueue->onWorked($filesChanged);
}
// spec: brief/client-app.md#создание-и-удаление-проекта-в-приложении — the topics of a forum stay, as in the command
$appProjects->useDeleting(static function (\OpenCCK\Domain\Project\Project $project) use ($projectEditTool): array {
    $result = $projectEditTool->delete($project, false);
    return ['ok' => !$result->isError, 'text' => mb_substr($result->content, 0, 2000)];
});
$projectRepository->watch($appProtocol->projectsChanged(...));
// spec: brief/client-app.md#сведения-для-шапки-чата — the model and the effort of the main role, the spend of today
$conversationSpend = new \OpenCCK\App\Service\ConversationSpend($llmCalls);
$llmCalls->watch($conversationSpend->forget(...));
$appProtocol->useInfo(new \OpenCCK\App\Api\AppChatInfo(
    $appChatRepository,
    $projectRepository,
    $conversations,
    $conversationPlaces,
    static fn(?\OpenCCK\Domain\Agent\EffortScope $scope): ?string => $reasoningEfforts->explain(\OpenCCK\App\Api\AppChatInfo::ROLE, $scope)['effort'],
    static fn(): string => (string) $modelRoles->model(\OpenCCK\App\Api\AppChatInfo::ROLE),
    static function () use ($llmCalls, $logger): ?float {
        try {
            return $llmCalls->spentSince(new \DateTimeImmutable('today', new \DateTimeZone('UTC')));
        } catch (\Throwable $e) {
            $logger->warning('The spend of today is not known', ['error' => $e::class]);
            return null;
        }
    },
    // spec: brief/agent-loop.md#точка-сжатия — how full a conversation is and its point, as the compactor counts them
    $chatCompaction->now(...),
    $appChatModel = new \OpenCCK\App\Api\AppChatModel($chatModels, $chatChoices, $chatCompaction, $levelPoints),
    $appChatContext = new \OpenCCK\App\Api\AppChatContext($conversationPlaces, $conversations, $appChatRepository, $projectRepository),
    // spec: brief/client-app.md#токены-хода
    static function (int $conversation) use ($runs, $turnTokens, $runningSteps, $logger): ?array {
        $run = $runs->active($conversation);
        if ($run === null) {
            return null;
        }
        try {
            return ['tokens' => $turnTokens->of($run), 'written' => $turnTokens->written($run), 'steps' => $runningSteps->count($run->id)];
        } catch (\Throwable $e) {
            $logger->warning('The tokens of a turn are not known', ['error' => $e::class]);
            return ['tokens' => $run->tokensUsed, 'written' => 0, 'steps' => $runningSteps->count($run->id)];
        }
    },
    spentIn: static function (int $conversation) use ($conversationSpend, $logger): ?array {
        try {
            return $conversationSpend->of($conversation);
        } catch (\Throwable $e) {
            $logger->warning('The spend of a conversation is not known', ['error' => $e::class]);
            return null;
        }
    },
));
// spec: brief/client-app.md#файл-настроек — the settings files of the context of a chat
$levelSettings = new \OpenCCK\App\Service\LevelSettings(
    $sandbox,
    static function (int $id) use ($members, $policies, $agentOwnerDirectory): ?\OpenCCK\Domain\Agent\SandboxLimits {
        $member = $id === \OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::AGENT_OWNERS_AREA ? $agentOwnerDirectory->member() : $members->find($id);
        return $member === null ? null : $policies->forMember($member)->sandbox;
    },
    static fn(): ?int => $agentOwnerDirectory->member()?->id,
    static fn(\OpenCCK\Domain\Entity\Member $m, ?\OpenCCK\Domain\Project\Project $project): array => $machineRepository->inContext($m->id, $project?->id),
    $machineHub,
    static fn(\OpenCCK\Domain\Project\Project $project, \OpenCCK\Domain\Entity\Member $m): bool => $project->levelOf($m, $projectRepository->memberLevel($project->id, $m->id)) !== null,
    $logger,
    static fn(): float => microtime(true),
);
$appProtocol->useLevelSettings($levelSettings->of(...), $projectRepository->find(...));
// spec: brief/client-app.md#подсказка-следующего-сообщения
// spec: brief/models.md#модели-подсказки — a choice that left the list gives way to the model of the chat
$suggestModels = new \OpenCCK\App\Agent\Model\SuggestModels($modelLists, $chatModels, static fn(\OpenCCK\Domain\Agent\ModelRef $model): bool => in_array($model->provider, $modelRoles->known(), true));
$appProtocol->useNextMessage(static function (\OpenCCK\Domain\Entity\Member $m, string $chat, ?int $project, ?string $model) use ($suggestModels, $levelSettings, $projectRepository, $conversations, $nextMessage): ?string {
    if (($levelSettings->of($m, $project === null ? null : $projectRepository->find($project))['promptSuggestionEnabled'] ?? true) === false) {
        return null;
    }
    $place = \OpenCCK\App\Api\AppPlaces::parse($chat);
    $conversation = $place === null
        ? $conversations->openId(\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, $chat)
        : $conversations->openId($place->messenger, $place->chatId, $place->threadId);
    return $conversation === null ? null : $nextMessage->suggest($m->id, $conversation, $suggestModels->chosen($m, $model));
}, $suggestModels->of(...));
$appProtocol->useSteps($appSteps);
$appProtocol->useRunLinks($runLinks->beginnings());
// spec: brief/agent-loop.md#место-карточки
$appProtocol->usePresses(static function (\Mercurius\Messenger\IncomingCallback $c) use ($dispatcher): void {
    $dispatcher->dispatchCallback($c);
});
// spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении — chat.contexts and chat.context: what /context does
$appProtocol->useChatContext($appChatContext);
// spec: brief/models.md#модель-чата — chat.models and chat.model: an owner of the agent picks the model of a chat
$appProtocol->useChatModel($appChatModel);
// spec: brief/client-app.md#сведения-для-шапки-чата — a choice changed anywhere is shown at once on the devices of the chat
$chatModels->onChange($appProtocol->choiceChanged(...));
// spec: brief/client-app.md#контекст-беседы-в-клиентском-приложении — a context switched is read again everywhere
$conversationPlaces->onSwitch(static fn(string $messenger, string $chatId) => $appProtocol->choiceChanged($messenger, $chatId, ''));
// spec: brief/client-app.md#расход-беседы — after /new the sum and the meter of the context begin anew
$chat->useRenewed($appProtocol->choiceChanged(...));
$appProtocol->useLanguages($languages);
// spec: brief/client-app.md#чтения-разделов-управления — the sections of management: the same stores the
//      commands read, every action a command into the member's personal chat
$appManage = new \OpenCCK\App\Api\AppManage($projectRepository, $members, $logger);
$appManage->usePeerKeys($peerRepository->keys(...));
$appManage->useProjects($projectPrefs, $projectPolicy->entries(...), $jobRepository);
// spec: brief/client-app.md#параметры-проекта-в-управлении — the settings of a project changed in place, by project_edit
$appManage->useProjectEdit(
    $projectPolicy->tools(...),
    static function (\OpenCCK\Domain\Entity\Member $m, array $args) use ($projectEditTool): array {
        $result = $projectEditTool->execute($args, new \OpenCCK\App\Agent\Tool\ToolContext(0, 0, $m, new \Amp\NullCancellation(), approved: true));
        return ['ok' => !$result->isError, 'text' => mb_substr($result->content, 0, 2000)];
    },
);
$appManage->useCompaction(static fn(int $project): ?string => $levelPoints->value(\OpenCCK\Domain\Repository\ContextLimitRepository::PROJECT, $project));
$appManage->usePlaceTitles($appChats->titleOf(...));
$appManage->useSkills(
    static function (\OpenCCK\Domain\Entity\Member $m, ?\OpenCCK\Domain\Project\Project $project) use ($skillLibrary): array {
        $catalog = $skillLibrary->catalog($m, $project, new \Amp\TimeoutCancellation(30));
        return \OpenCCK\App\Api\AppManage::skillItems($catalog, $skillLibrary->stats($m, $project, $catalog), $skillLibrary->machineWaiting($m, $project), static fn(array $skill): bool => $skillLibrary->switchable($m, $project, $skill), $project !== null);
    },
    $skillLibrary->counts(...),
    static fn(\OpenCCK\Domain\Entity\Member $m, ?\OpenCCK\Domain\Project\Project $project, string $name, ?string $file): ?array => $skillLibrary->view($m, $project, $name, $file, new \Amp\TimeoutCancellation(30), false),
    $skillLibrary->turn(...),
);
$appManage->useMcp(
    $mcpServers,
    $mcpManager->tools(...),
    $mcpInstalls,
    // as McpInstaller::allowedIn: its installer's own context, the global one, or one it was allowed to
    static function (string $name, string $context) use ($mcpInstalls): bool {
        $install = $mcpInstalls->find($name);
        return $install === null || $context === \OpenCCK\Domain\Agent\WorkContext::GLOBAL || $context === \OpenCCK\Domain\Agent\WorkContext::member($install->installedBy)
            || in_array($context, $mcpInstalls->contexts($name), true);
    },
);
$appManage->useMachines($machineRepository, $machineHub->online(...));
$appManage->useRoles(new \OpenCCK\Infrastructure\Repository\PostgresRoleRepository($db));
$appManage->useModels(
    static function () use ($modelRoles): array {
        $out = [];
        foreach ($modelRoles->current() as $role) {
            $out[] = ['role' => $role->role, 'model' => (string) $role->model, 'by' => $role->setBy === \OpenCCK\Domain\Agent\ModelRole::SET_BY_LIST ? $role->reason : $role->setBy];
        }
        return $out;
    },
    static fn(): array => array_map(static fn(array $r): array => ['id' => $r['id'], 'role' => $r['role'], 'model' => (string) $r['model'], 'at' => $r['at']], $modelRoles->history(10)),
    \OpenCCK\App\Agent\Model\ModelLists::TEXT,
    // spec: brief/models.md#списки-категорий-в-клиентском-приложении — every category, changed by /models
    $modelListEditor->lists(...),
);
// spec: brief/models.md#списки-категорий-в-клиентском-приложении — the models of the catalog for «add»
$modelCatalogView = new \OpenCCK\App\Agent\Model\ModelCatalogView($modelCatalog, $modelRoles->builtin(...), $providerPauses, $providerRegistry);
$appProtocol->useModelCatalog($modelCatalogView);
// spec: brief/client-app.md#раздел-модели — the model of a live conversation: the one named, the one taken now, the
// models of speech that stream; whether the voices are told apart
$appManage->useModelBoard(
    static fn(): array => [
        'choice' => ($named = trim((string) $settingsService->current('MEDIA_SPEECH_STREAM_MODEL'))) === '' ? null : $named,
        'now' => $speechStreamModel(),
        'options' => $mediaSettings->speechStreams(),
        'speakers' => \OpenCCK\Infrastructure\Media\VoiceprintService::enabledBy($settingsService->current('MEDIA_SPEAKERS')),
    ],
    $modelCatalogView->detail(...),
);
// spec: brief/client-app.md#раздел-расход — the figures of /usage
$appManage->useSpend(static function (int $days) use ($db): array {
    $since = new \DateTimeImmutable(sprintf('-%d days', $days));
    $figures = new \OpenCCK\Infrastructure\Repository\PostgresTraceReportRepository($db);
    return [
        'models' => array_map(static fn(array $r): array => ['model' => $r['model'], 'calls' => $r['calls'], 'cost' => $r['cost']], $figures->usageByModel($since)),
        'days' => $figures->usageByDay($since),
    ];
});
$appManage->useModules($serviceModules->states(...));
$appManage->useKeys($wsApiKeys->active(...), $vault->names(...));
if ($sshKeys !== null) {
    $appManage->useSshKeys(static function (\OpenCCK\Domain\Entity\Member $m) use ($sshKeys, $projectRepository): array {
        $rows = [];
        $add = static function (int $holder, string $where) use ($sshKeys, &$rows): void {
            foreach ($sshKeys->of($holder) as $key) {
                $rows[] = ['name' => $key->name, 'where' => $where, 'fingerprint' => $key->fingerprint, 'passphrase' => $key->passphraseSecret];
            }
        };
        $add($m->id, \Mercurius\I18n\t('manage.ssh_keys.own'));
        foreach ($projectRepository->all(50, $m->isAgentOwner() ? null : $m->id) as $project) {
            $level = $project->levelOf($m, $projectRepository->memberLevel($project->id, $m->id));
            $projectOwner = $project->ownerId;
            if ($projectOwner !== null && $level?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true) {
                try {
                    $add(\OpenCCK\Sandbox\Workspace::projectHolder($project->id, $projectOwner), sprintf(\Mercurius\I18n\t('manage.ssh_keys.project'), $project->name));
                } catch (\Throwable) {
                    // a project out of the range of holders has no folder of its own
                }
            }
        }
        return $rows;
    });
}
$appManage->useVersion($version, (string) \OpenCCK\App\Service\CorePrompt::VERSION);
$appProtocol->useManage($appManage);
// spec: brief/client-app.md#вход-в-клиентское-приложение — the devices of a member and a code for the next one
if ($machineServerKey !== null && $config->appUrl !== null) {
    $appDevices = new \OpenCCK\App\Api\AppDevices($machineRepository, $machineHub, $enrollCode, $config->appUrl, $machineServerKey->fingerprint(), $logger);
    $appProtocol->useDevices($appDevices);
    $chat->useAppInvite(static fn(\OpenCCK\Domain\Entity\Member $m): string => $appDevices->invite($m)['line']);
}
$deviceChat->useProtocol($appProtocol);
$appFilesHandler = new \OpenCCK\Infrastructure\API\Handler\AppFilesHandler($appFileTickets, $appFiles, $wsMessenger, $appChats, $members, $logger, explorer: $fileExplorer);
// spec: brief/network.md#управление-по-a2a — a peer calls the methods of the client app with its own rights
if ($a2aServer !== null) {
    $a2aServer->useControl($peerControl = new \OpenCCK\App\Peer\PeerControl($appProtocol->call(...), $capabilityGroups, $logger));
    $peerControl->useFiles(
        static fn(string $ticket): ?array => $appFilesHandler->taken($ticket, \Mercurius\Peer\A2a::FILE_MAX),
        $appFilesHandler->given(...),
    );
    $peerControl->useWatch(new \OpenCCK\App\Peer\PeerWatch(
        static function (int $member, string $method, array $params) use ($peerRepository, $a2aLinks, $keyListeners): bool {
            $heard = false;
            foreach ($peerRepository->keys() as $key) {
                if ($key['member'] === $member && !$key['revoked']) {
                    $heard = $keyListeners->deliver($a2aLinks, $key['fingerprint'], $method, $params) || $heard;
                }
            }
            return $heard;
        },
        $appJobs->sees(...),
        static function (string $chat) use ($appChatRepository, $projectRepository): ?string {
            $place = \OpenCCK\App\Api\AppPlaces::parse($chat);
            $id = $place === null ? \OpenCCK\Domain\Messenger\AppChat::idOf($chat) : null;
            $project = $place === null
                ? ($id === null ? null : $appChatRepository->find($id)?->projectId)
                : $projectRepository->boundTo($place->messenger, $place->chatId, $place->threadId)?->id;
            return $project === null ? null : 'project:' . $project;
        },
        static fn(int $member, \Mercurius\Messenger\Websocket\Connection $c): int => $wsMessenger->attach('ws:p' . $member, $c),
        $appProtocol->attach(...),
        static function (int $member, int $chat, int $protocol) use ($wsMessenger, $appProtocol): void {
            $wsMessenger->detach('ws:p' . $member, $chat);
            $appProtocol->detach($protocol);
        },
        static fn(\OpenCCK\Domain\Entity\Member $m) => $members->bindMessengerAccount($m->id, \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, 'p' . $m->id),
    ));
}
if ($appBrowserControl !== null) {
    $appFilesHandler->useBrowser($appBrowserControl);
}
foreach (['GET', 'PUT'] as $appFilesMethod) {
    $routes[] = [$appFilesMethod, '/api/app/files/{ticket:[A-Za-z0-9_-]{43}}', $appFilesHandler];
}
// spec: brief/connections.md#вход-клиента-без-мессенджеров — a card for an owner whose client is closed goes to a messenger
$agentOwnerDirectory->useReach(static fn(string $messenger, int $memberId): bool => $messenger !== \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME || $wsApiGateway->online($memberId));
// spec: brief/agent-loop.md#место-карточки — a card its person decides is shown in the chat of the app where the turn goes
$approvals->usePlace(
    new \OpenCCK\App\Agent\CardPlace(
        static function (string $messenger, string $chat, int $memberId) use ($members, $appChatRepository): bool {
            if ($messenger !== \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME) {
                return false;
            }
            $account = $members->externalId($memberId, $messenger);
            if ($account !== null && \OpenCCK\App\Service\HomeMessenger::isPrivateChatOf($messenger, $chat, $account)) {
                return true;
            }
            $id = \OpenCCK\Domain\Messenger\AppChat::idOf($chat);
            $found = $id === null ? null : $appChatRepository->find($id);
            // a private chat of the app has one reader; one made shared since is read by others
            return $found !== null && $found->kind === \OpenCCK\Domain\Messenger\AppChat::PRIVATE && $appChatRepository->members($found->id) === [$memberId];
        },
        $wsApiGateway->online(...),
        \OpenCCK\App\Service\HomeMessenger::messengerOfChat(...),
        \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME,
    ),
    static function (\OpenCCK\Domain\Agent\Run $run) use ($conversations): ?array {
        $meta = $conversations->meta($run->conversationId);
        return $meta === null ? null : [$meta->messenger, $meta->chatId, $meta->threadId];
    },
);
$loop->useCardPlace($approvals->where(...));
// spec: brief/agent-loop.md#напоминание-о-карточке — a card nobody answered in the app is repeated in a messenger
$approvals->useReminders(
    (new \OpenCCK\App\Agent\CardReminders(
        /** @return array<string, string> */
        static fn(int $member): array => $members->messengerAccounts($member),
        static fn(string $account): ?int => $members->findByMessengerAccount(\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, $account)?->id,
        new \OpenCCK\Infrastructure\Repository\PostgresAgentOwnerCardRepository($db),
        $homeMessenger,
        $connectedMessengers,
    ))->chats(...),
    static function (string $chat) use ($appChatRepository): string {
        $id = \OpenCCK\Domain\Messenger\AppChat::idOf($chat);
        $title = $id === null ? null : $appChatRepository->find($id)?->title;
        return $title === null || $title === ''
            ? \Mercurius\I18n\t('agent.approval_service.reminder_private')
            : sprintf(\Mercurius\I18n\t('agent.approval_service.reminder_chat'), \OpenCCK\App\Service\MessageMeta::inline($title));
    },
);
$apiParser = new \Amp\Websocket\Parser\Rfc6455ParserFactory(messageSizeLimit: 30_000_000, frameSizeLimit: 30_000_000);
$routes[] = ['GET', '/api/ws', static fn(\Amp\Http\Server\HttpServer $http): \Amp\Websocket\Server\Websocket => new \Amp\Websocket\Server\Websocket(
    $http,
    $logger,
    $wsApiSocket,
    $wsApiSocket,
    clientFactory: new \Amp\Websocket\Server\Rfc6455ClientFactory(heartbeatQueue: new \Amp\Websocket\PeriodicHeartbeatQueue(heartbeatPeriod: 10, queuedPingLimit: 3), parserFactory: $apiParser),
)];

// spec: brief/connections.md#веб-приложение — the web app on the agent's own address: its files go to the web service
//       (WEB_URL, http://web:8080 by default; "off" — none), `/` falls back to the name and version when it is down
$webUrl = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'WEB_URL') ?? 'http://web:8080';
$webHome = null;
$webAppUrl = $config->appUrl ?? '';
if (strtolower($webUrl) !== 'off' && $webAppUrl !== '') {
    $webFiles = new \OpenCCK\Infrastructure\API\Handler\WebAppHandler($webAppUrl, $webUrl, new \Amp\Http\Server\RequestHandler\ClosureRequestHandler(
        static fn(): \Amp\Http\Server\Response => new \Amp\Http\Server\Response(404, ['content-type' => 'text/plain; charset=utf-8'], 'not found'),
    ), $logger);
    foreach (['/{file:index\.html|manifest\.webmanifest|sw\.js|favicon\.ico|version\.json}', '/assets/{name:[A-Za-z0-9][A-Za-z0-9._-]*}', '/icons/{name:[A-Za-z0-9][A-Za-z0-9._-]*}'] as $webPath) {
        $routes[] = ['GET', $webPath, $webFiles];
    }
    $webHome = static fn(\Amp\Http\Server\RequestHandler $about): \Amp\Http\Server\RequestHandler => new \OpenCCK\Infrastructure\API\Handler\WebAppHandler($webAppUrl, $webUrl, $about, $logger);
}
// spec: brief/connections.md#вход-клиента-без-мессенджеров — the Mini App asks for a code with the initData Telegram
//       signed; only with Telegram on and the device entrance working
if ($telegram->enabled && $deviceHandler !== null && $machineServerKey !== null) {
    $routes[] = ['POST', '/web/telegram', new \OpenCCK\Infrastructure\API\Handler\MiniAppHandler(new \OpenCCK\App\Api\MiniAppEndpoint(
        $telegram->token(),
        $members,
        $enrollCode,
        $machineRepository,
        $machineServerKey->fingerprint(),
        static fn(): int => time(),
        $logger,
    ))];
}
// spec: brief/client-app.md#вход-в-клиентское-приложение — sign-in through Telegram: the link to the bot with the
//       number the device shows; and OpenID Connect for the web app, only with the secret of BotFather and https
if ($botLogin !== null) {
    $routes[] = ['POST', '/web/login/start', new \OpenCCK\Infrastructure\API\Handler\TelegramLoginHandler(\OpenCCK\Infrastructure\API\Handler\TelegramLoginHandler::BOT_START, bot: $botLogin)];
    $routes[] = ['POST', '/web/login/poll', new \OpenCCK\Infrastructure\API\Handler\TelegramLoginHandler(\OpenCCK\Infrastructure\API\Handler\TelegramLoginHandler::BOT_POLL, bot: $botLogin)];
}
$telegramLoginSecret = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'TELEGRAM_LOGIN_CLIENT_SECRET');
if ($botLogin !== null && $machineServerKey !== null && $telegramLoginSecret !== null && str_starts_with($webAppUrl, 'https://')) {
    $telegramOidc = new \OpenCCK\App\Api\TelegramOidc(
        explode(':', $telegram->token(), 2)[0],
        $telegramLoginSecret,
        $webAppUrl,
        $members,
        $enrollCode,
        $machineRepository,
        $machineServerKey->fingerprint(),
        // the same route to Telegram as the bot's: directly, by proxy or VLESS
        new \OpenCCK\App\Api\TelegramIdTokens($telegramCloudHttp, static fn(): int => time(), $logger),
        $telegramCloudHttp,
        static fn(): int => time(),
        $logger,
    );
    foreach ([
        ['POST', '/web/telegram/oidc/start', \OpenCCK\Infrastructure\API\Handler\TelegramLoginHandler::OIDC_START],
        ['GET', \OpenCCK\App\Api\TelegramOidc::CALLBACK_PATH, \OpenCCK\Infrastructure\API\Handler\TelegramLoginHandler::OIDC_CALLBACK],
        ['POST', '/web/telegram/oidc/result', \OpenCCK\Infrastructure\API\Handler\TelegramLoginHandler::OIDC_RESULT],
    ] as [$oidcMethod, $oidcPath, $oidcAction]) {
        $routes[] = [$oidcMethod, $oidcPath, new \OpenCCK\Infrastructure\API\Handler\TelegramLoginHandler($oidcAction, oidc: $telegramOidc)];
    }
}

// spec: brief/client-app.md#вход-в-клиентское-приложение — the sign-in screen asks which ways this agent offers
$routes[] = ['GET', '/web/login/ways', new \OpenCCK\Infrastructure\API\Handler\LoginWaysHandler([
    'bot' => $botLogin !== null,
    'oidc' => isset($telegramOidc),
    'miniApp' => $telegram->enabled && $deviceHandler !== null && $machineServerKey !== null,
])];

// spec: brief/scheduler.md#как-сделано-задания-по-событию-и-проекты — a signed event starts a job by event
$routes[] = ['POST', '/hooks/{id:\d+}', new JobHookHandler(new HookReceiver($jobRepository, $scheduler, $vault, $members, $logger))];

// Prometheus: GET /metrics behind METRICS_TOKEN; without the token the endpoint does not exist.
/** @var (\Closure(): array{calls: list<array{state: string, error: ?string, calls: int, tokens: int}>, refusals: array<string, int>})|null $givenMetrics */
$routes[] = ['GET', '/metrics', new MetricsHandler(new MetricsText(new PostgresMetricsRepository($db), $serviceModules->states(...), $mcpServers->all(...), $givenMetrics, static function () use ($machineRepository, $machineHub): array {
    $status = [];
    foreach ($machineRepository->live() as $m) {
        if ($m->type !== \OpenCCK\Domain\Machine\Machine::TYPE_MACHINE) {
            continue;
        }
        $status[$m->status] = ($status[$m->status] ?? 0) + 1;
    }
    return ['status' => $status, 'online' => count($machineHub->onlineMachineIds())];
}, static function () use ($machineRepository, $deviceChat, $appChatRepository): array {
    // spec: brief/client-app.md#устройство-протокола — devices of the client app and its chats
    $devices = [];
    foreach ($machineRepository->live() as $m) {
        if ($m->type === \OpenCCK\Domain\Machine\Machine::TYPE_CHAT) {
            $devices[$m->status] = ($devices[$m->status] ?? 0) + 1;
        }
    }
    return ['devices' => $devices, 'online' => $deviceChat->online(), 'chats' => $appChatRepository->countByKind()];
}), $traceSettings->metricsToken())];

$health = new HealthService([new DatabaseHealthCheck($db)], 2.0, $logger);

// every part has added its work by now
$dailyCleanup->start();
