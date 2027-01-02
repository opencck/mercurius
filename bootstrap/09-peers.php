<?php

declare(strict_types=1);

/**
 * The agent network: keys, the A2A client and server, connections and unknown agents.
 *
 * A part of the start of the agent: bootstrap/index.php includes the parts in order, in one scope. A part reads what the parts
 * before it made and leaves what it makes to the parts after it.
 */

use Mercurius\Messenger\Telegram\TelegramMessenger;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Http\HttpClients;

/**
 * Made by the parts before this one:
 *
 * @var OpenCCK\App\Peer\A2aServer|null $a2aServer
 * @var OpenCCK\App\Service\AgentOwnersBroadcast $messenger
 * @var OpenCCK\Infrastructure\Config\Config $config
 * @var OpenCCK\Infrastructure\Repository\PostgresConversationRepository $conversations
 * @var Amp\Postgres\PostgresConnectionPool $db
 * @var OpenCCK\Infrastructure\Config\LlmSettings $llmSettings
 * @var Monolog\Logger $logger
 * @var OpenCCK\App\Agent\AgentLoop $loop
 * @var OpenCCK\Domain\Entity\Member $configAgentOwner
 * @var string $homeMessenger
 * @var OpenCCK\App\Service\AgentOwnerDirectory $agentOwnerDirectory
 * @var OpenCCK\App\Service\PersonalPlace $personalPlace
 * @var OpenCCK\App\Service\PolicyService $policies
 * @var OpenCCK\Infrastructure\Repository\PostgresMemberRepository $members
 * @var OpenCCK\Infrastructure\Repository\PostgresRunRepository $runs
 * @var OpenCCK\Infrastructure\Sandbox\HttpSandboxClient|null $sandbox
 * @var OpenCCK\App\Agent\RunQueue $runQueue
 * @var OpenCCK\Infrastructure\Config\TelegramSettings $telegram
 * @var OpenCCK\App\Agent\Tool\ToolRegistry $tools
 * @var OpenCCK\App\Agent\Tool\Messaging\Recipients $recipients
 * @var OpenCCK\App\Agent\Trace\Tracer $tracer
 * @var OpenCCK\Infrastructure\Repository\PostgresTranscriptRepository $transcript
 * @var OpenCCK\App\Vault\Vault $vault
 * @var OpenCCK\App\Peer\ProjectWatch $projectWatch
 * @var OpenCCK\App\Service\ProjectPolicy $projectPolicy
 * @var OpenCCK\App\Service\SandboxHolders $sandboxHolders
 * @var OpenCCK\Infrastructure\Repository\PostgresProjectRepository $projectRepository
 * @var OpenCCK\Infrastructure\Repository\PostgresGroupRepository $groupRepository
 * @var OpenCCK\Infrastructure\Llm\ProviderRouter $llm
 * @var array<string, Mercurius\Llm\LlmClient> $clients
 * @var OpenCCK\App\Agent\Model\ProviderPauses $providerPauses
 * @var OpenCCK\App\Agent\Model\ProviderRegistry $providerRegistry
 * @var OpenCCK\Infrastructure\Repository\PostgresModelCatalogRepository $modelCatalog
 * @var OpenCCK\Infrastructure\Repository\PostgresLlmCallRepository $llmCalls
 * @var OpenCCK\App\Settings\SettingsService $settingsService
 * @var OpenCCK\Infrastructure\Media\MediaModels $mediaModels
 */

// spec: brief/network.md#подключения-агентов — A2A v1.0: peers connect with their own tokens; the agent gives tasks to its own
$peerRepository = new \OpenCCK\Infrastructure\Repository\PostgresPeerRepository($db);
$selfUrl = $config->appUrl === null ? null : rtrim($config->appUrl, '/');
// The entrance token comes from .env; who speaks is known by the ECDSA key of each agent (kept in the vault).
$a2aToken = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'A2A_TOKEN');
$agentIdentity = $vault->enabled()
    ? \OpenCCK\App\Peer\AgentKeys::loadMain($vault, $configAgentOwner)
    : \Mercurius\Peer\AgentIdentity::generate();
// spec: brief/network.md#вход-по-websocket-и-несколько-ключей — keys the agent makes itself, the
// transport of a peer from its card: a WebSocket opened with the entrance token, or HTTP
$agentKeys = new \OpenCCK\App\Peer\AgentKeys($vault, static fn(): ?Member => $agentOwnerDirectory->member(), $agentIdentity);
// native WebSocket pings from this side too: every 10 s; three unanswered — the connection is dead and is closed
// spec: brief/internet.md#между-агентами — files go ahead by POST /a2a/files (http, by default) or as bytes over a WebSocket (ws)
// spec: brief/network.md#запрос-к-текстовой-модели — a frame after the handshake may reach 28 MB: a call of a model of a
//       peer the owner let in; the handshake itself stays at 256 KB
$a2aFileTransport = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'A2A_FILE_TRANSPORT') === 'ws' ? 'ws' : 'http';
$a2aFrameMax = \OpenCCK\Infrastructure\Peer\WebsocketA2aTransport::FILES_MAX;
$a2aParser = new \Amp\Websocket\Parser\Rfc6455ParserFactory(messageSizeLimit: max($a2aFrameMax, 10_485_760));
$a2aFiles = new \OpenCCK\App\Peer\A2aFiles(new \OpenCCK\Infrastructure\Repository\PostgresA2aFileRepository($db));
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(600, static function () use ($a2aFiles): void {
    $a2aFiles->sweep(new \DateTimeImmutable());
}));
$a2aConnector = new \Amp\Websocket\Client\Rfc6455Connector(new \Amp\Websocket\Client\Rfc6455ConnectionFactory(heartbeatQueue: new \Amp\Websocket\PeriodicHeartbeatQueue(heartbeatPeriod: 10, queuedPingLimit: 3), parserFactory: $a2aParser));
$a2aConnect = static function (string $url, string $token) use ($a2aConnector, $a2aFrameMax): \Mercurius\Peer\A2aTransport {
    if (preg_match('~^wss?://~', $url) !== 1) {
        throw new \RuntimeException('not a websocket address');
    }
    $handshake = (new \Amp\Websocket\Client\WebsocketHandshake($url, ['authorization' => 'Bearer ' . $token]))->withTcpConnectTimeout(10)->withTlsHandshakeTimeout(10);
    return new \OpenCCK\Infrastructure\Peer\WebsocketA2aTransport($a2aConnector->connect($handshake, new \Amp\TimeoutCancellation(20)), $a2aFrameMax);
};
// spec: brief/network.md#подключения-агентов — live connections both ways, shared by the client and
// the server; requests a peer sends back on a connection this agent opened are answered by the server
$a2aLinks = new \Mercurius\Peer\A2aLinks();
// spec: brief/network.md#как-устроен-вход-mcp — the sessions of /mcp hear the notifications of their key too
$keyListeners = new \OpenCCK\App\Peer\KeyListeners();
$a2aServeFor = static function (string $fingerprint, string $name, string $url) use (&$a2aServer): ?\Closure {
    return $a2aServer?->handlerFor($fingerprint, $name, $url);
};
$peerNetwork = new \OpenCCK\App\Peer\PeerNetwork(
    $peerRepository,
    $members,
    $vault,
    new \Mercurius\Peer\A2aClient(HttpClients::create(), $agentIdentity, $agentKeys, $a2aConnect, $a2aLinks, $a2aServeFor, $selfUrl ?? '', $a2aFileTransport),
    $conversations,
    $transcript,
    $messenger,
    $selfUrl ?? 'local:' . ($telegram->ownerId === '' ? 'owner' : $telegram->ownerId),
    $logger,
    $agentIdentity,
    static fn(): ?Member => $agentOwnerDirectory->member(),
    $agentKeys,
    $a2aLinks,
    $sandbox,
    static fn(int $memberId): ?\OpenCCK\Domain\Agent\SandboxLimits => ($p = $members->find($memberId)) === null ? null : $policies->forMember($p)->sandbox,
);
// spec: brief/network.md#принимающая-сторона — a peer that gives this agent models is a provider of models here:
//       known from the base at start, available while its connection is open, its list read again when it changes
// spec: brief/network.md#виды-моделей-и-файлы-соседа — the largest file of a model call, given and taken alike
$modelFilesMax = static fn(): ?int => \OpenCCK\App\Peer\Models\CallFiles::modelFilesMax($settingsService->current('A2A_MODEL_FILES_MAX'));
$peerModelProviders = null;
$peerRename = null;
if ($vault->enabled()) {
    // the name of a peer's provider is the one the renaming knows: an admission name cleaned, two equal names told apart
    $peerRename = new \OpenCCK\App\Peer\Models\PeerRename($peerRepository, $settingsService, $providerPauses, static function (string $fingerprint) use (&$peerModelProviders): void {
        /** @var \OpenCCK\App\Peer\Models\PeerModelProviders|null $peerModelProviders made just below */
        $peerModelProviders?->renamed($fingerprint);
    });
    $peerModelProviders = new \OpenCCK\App\Peer\Models\PeerModelProviders(
        $providerRegistry,
        $modelCatalog,
        new \OpenCCK\Infrastructure\Repository\PostgresPeerModelRepository($db),
        // a peer is one added or admitted, reachable now or not; one not reachable is asked nothing anyway
        static function (string $fingerprint) use ($peerNetwork, $peerRename): ?array {
            $provider = $peerRename->providerOf($fingerprint);
            return $provider === null ? null : ['name' => substr($provider, strlen(\OpenCCK\App\Peer\Models\PeerModelProviders::PREFIX)), 'declares' => $peerNetwork->reach($fingerprint)['declares'] ?? true];
        },
        $peerNetwork->modelList(...),
        $peerNetwork->modelPeers(...),
        static function (string $provider, string $fingerprint) use ($peerNetwork, $providerPauses, $modelFilesMax, &$peerModelProviders): \OpenCCK\Infrastructure\Llm\PeerChatClient {
            return new \OpenCCK\Infrastructure\Llm\PeerChatClient(
                $provider,
                // spec: brief/network.md#цепочки-моделей — the path of the call this one serves goes up with it
                static fn(string $call, string $model, array $request, bool $stream, ?\Amp\Cancellation $cancellation, array $path = []): \Mercurius\Peer\Models\ModelCallStream => $peerNetwork->callModel($fingerprint, $call, $model, 'chat', $request, $path, $stream, $cancellation),
                $providerPauses,
                static function () use (&$peerModelProviders, $fingerprint): void {
                    /** @var \OpenCCK\App\Peer\Models\PeerModelProviders|null $peerModelProviders */
                    $peerModelProviders?->changed($fingerprint);
                },
                static fn(string $path, string $name, string $mime): string => $peerNetwork->putFile($fingerprint, $path, $name, $mime, $modelFilesMax()),
            );
        },
        $peerNetwork->modelUsage(...),
        $logger,
    );
    $peerModelProviders->atStart();
    $peerNetwork->useModelProviders($peerModelProviders);
    // spec: brief/network.md#виды-моделей-и-файлы-соседа — the models of media of peers stand in the categories of
    //       media; their files go ahead and come back by references
    $peerMedia = new \OpenCCK\Infrastructure\Media\PeerMedia(
        $peerModelProviders->fingerprintOf(...),
        static fn(string $fingerprint, string $call, string $model, string $kind, array $request, \Amp\Cancellation $cancellation, array $path = []): array => $peerNetwork->callModel($fingerprint, $call, $model, $kind, $request, $path, false, $cancellation)->result(),
        static fn(string $fingerprint, string $call, \Amp\Cancellation $cancellation): array => $peerNetwork->modelCallState($fingerprint, $call, $cancellation),
        static fn(string $fingerprint, string $path, string $name, string $mime): string => $peerNetwork->putFile($fingerprint, $path, $name, $mime, $modelFilesMax()),
        static function (string $fingerprint, string $id, string $toPath, int $max) use ($peerNetwork): void {
            $peerNetwork->getFile($fingerprint, $id, $toPath, $max);
        },
        $providerPauses,
    );
    $mediaModels->useMedia($peerMedia);
    $peerNetwork->onModelCallUpdate($peerMedia->updated(...));
    $a2aLinks->onChange(static function (string $fingerprint, string $name, bool $up) use ($peerModelProviders): void {
        $up ? $peerModelProviders->linked($fingerprint) : $peerModelProviders->unlinked($fingerprint);
    });
    // a peer over HTTP sends no notices: its list is read by the clock
    \Amp\async(static fn() => $peerModelProviders->pollHttp())->ignore();
    \Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(\OpenCCK\App\Peer\Models\PeerModelProviders::REFRESH, static function () use ($peerModelProviders, $logger): void {
        try {
            $peerModelProviders->pollHttp();
        } catch (\Throwable $e) {
            $logger->warning('The lists of the peers over HTTP were not read', ['error' => $e::class]);
        }
    }));
}
// spec: brief/members.md#доступ-к-проектам-и-передача — what the code tells a member reaches an agent over the
//       network of agents, as it reaches a person in their private chat
$personalPlace->useAgents(static function (Member $agent, string $text) use ($peerNetwork, $agentOwnerDirectory, $homeMessenger): bool {
    $agentOwner = $agentOwnerDirectory->member();
    if ($agentOwner === null || $agent->displayName === null || !in_array($agent->displayName, $peerNetwork->names(), true)) {
        return false;
    }
    try {
        $peerNetwork->delegate($agentOwner, $agent->displayName, $text, $homeMessenger, $agentOwnerDirectory->chatId(), 0, []);
    } catch (\DomainException) {
        return false;
    }
    return true;
});
// spec: brief/network.md#события-проекта-для-агентов — what is said in the chats and topics of a project reaches the agents
//       that work with it, over their live connections
$projectEvents = new \OpenCCK\App\Peer\ProjectEvents(
    $runs,
    $conversations,
    $transcript,
    new \OpenCCK\Infrastructure\Repository\PostgresProjectRepository($db),
    $members,
    static function (int $memberId, string $method, array $params) use ($peerRepository, $a2aLinks, $keyListeners): bool {
        $sent = false;
        foreach ($peerRepository->keys() as $key) {
            if ($key['member'] === $memberId && !$key['revoked']) {
                $sent = $keyListeners->deliver($a2aLinks, $key['fingerprint'], $method, $params) || $sent;
            }
        }
        return $sent;
    },
    $logger,
    $projectWatch->subscribed(...),
);
$tracer->onRunFinished($projectEvents->finished(...));
// spec: brief/network.md#потоки-мест-для-агентов — the streams of places the owner gives to agents of the network
$placeStreams = new \OpenCCK\Infrastructure\Repository\PostgresPlaceStreamRepository($db);
$projectEvents->useStreams($placeStreams);
$tools->register(new \OpenCCK\App\Agent\Tool\Agents\PeerDelegateTool($peerNetwork, $peerRepository, $conversations, $sandbox));
// spec: brief/network.md#вызов-и-раздача-соседям — call one peer and wait, or give parts to several and merge
$tools->register(new \OpenCCK\App\Agent\Tool\Agents\PeerCallTool($peerNetwork, $peerRepository, $conversations));
$tools->register(new \OpenCCK\App\Agent\Tool\Agents\PeerOrchestrateTool($peerNetwork, $peerRepository, $conversations));
$tools->register(new \OpenCCK\App\Agent\Tool\Agents\PeerCancelTool($peerNetwork));
$tools->register(new \OpenCCK\App\Agent\Tool\Agents\PeerLinksTool($peerNetwork));
// spec: brief/network.md#подключения-агентов — an opened connection is kept: idle ones are not closed,
// dropped ones are opened again (after a restart too); WebSocket pings keep a live one through NPM
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(30, static function (string $id) use ($peerNetwork): void {
    $peerNetwork->keepAlive();
}));
$tools->register(new \OpenCCK\App\Agent\Tool\Agents\PeerKeysTool($peerNetwork, $agentKeys));
// spec: brief/network.md#незнакомый-агент-стучится — an unknown agent knocks, the owner decides
$agentKnocks = new \OpenCCK\App\Peer\AgentKnocks($peerRepository, $members, $messenger, $agentOwnerDirectory, $logger, conversations: $conversations, transcript: $transcript);
// ws (by default) — peers connect by WebSocket only; http — by POST /a2a only
$a2aTransport = (\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'A2A_TRANSPORT') ?? 'ws') === 'http' ? 'http' : 'ws';
// spec: brief/network.md#одно-соединение-и-агент-без-адреса — the server is made without an address and a token too: it
//       serves what comes over the connections this agent opened; only its entrances need both
$a2aServer = !$vault->enabled() ? null : new \OpenCCK\App\Peer\A2aServer(
    $peerRepository,
    $members,
    $loop,
    $runs,
    $transcript,
    $conversations,
    $policies,
    $llmSettings->model,
    $selfUrl ?? '',
    \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'A2A_NAME') ?? 'Mercurius',
    \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'A2A_DESCRIPTION') ?? 'Персональный агент: задачи по правилам и правам своего владельца.',
    $logger,
    $agentIdentity,
    $a2aToken ?? '',
    transport: $a2aTransport,
    links: $a2aLinks,
    sandbox: $sandbox,
    requests: $agentKnocks,
    files: $a2aFiles,
    // spec: brief/network.md#как-сделано-связь-двух-агентов — the cost of a task's run (its subagents too) in USD goes to the leader's trace
    costOf: static function (int $runId) use ($db): ?float {
        $row = $db->execute(
            'SELECT coalesce(sum(cost_usd), 0)::float8 AS usd FROM llm_calls WHERE run_id = ? OR run_id IN (SELECT id FROM runs WHERE parent_run_id = ?)',
            [$runId, $runId],
        )->fetchRow();
        $usd = $row['usd'] ?? null;
        return is_float($usd) ? $usd : null;
    },
);
// spec: brief/agent-loop.md#запуск-начатый-внешними-данными — the answer of a peer marks the run that reads it
$peerNetwork->onAnswered($runQueue->taint(...));
// spec: brief/network.md#приостановка-соседа
$peerNetwork->useOwnerNotices($personalPlace->tell(...));
// spec: brief/network.md#справочник-сети — who the agent knows and how to reach them, for the permission peers
$peerDirectory = new \OpenCCK\App\Peer\PeerDirectory(
    $peerRepository,
    static fn(): array => array_map(static fn(array $l): array => ['direction' => $l['direction'], 'name' => $l['name'], 'fingerprint' => $l['fingerprint'], 'opened' => $l['opened']], $a2aLinks->all()),
    static function () use (&$a2aServer, $agentIdentity, $selfUrl): array {
        $card = $a2aServer?->card() ?? [];
        /** @var mixed $meta */
        $meta = $card['mercurius'] ?? null;
        $meta = is_array($meta) ? $meta : [];
        $text = static function (mixed $value): string {
            return is_string($value) ? $value : '';
        };
        return [
            'name' => $text($card['name'] ?? null),
            'url' => $selfUrl === null ? '' : $selfUrl . '/.well-known/agent-card.json',
            'transport' => $text($meta['transport'] ?? null),
            'ws' => $text($meta['ws'] ?? null),
            'fingerprint' => $agentIdentity->fingerprint(),
            'publicKey' => $agentIdentity->publicKey,
        ];
    },
);
$tools->register(new \OpenCCK\App\Agent\Tool\Agents\PeerDirectoryTool($peerDirectory, $peerNetwork));
// spec: brief/network.md#сообщения-агента-в-места — this agent writes and asks in the places a peer gave it
$tools->register(new \OpenCCK\App\Agent\Tool\Agents\PeerPlacesTool($peerNetwork, $conversations));
// spec: brief/network.md#управление-по-a2a — this agent does at a peer what a member does in its client app
$tools->register(new \OpenCCK\App\Agent\Tool\Agents\PeerControlTool($peerNetwork, $sandbox));
// spec: brief/network.md#чтение-мест-агентами — a place is an approved group (and its topics) or an owner's private chat
$isPlace = static function (string $messenger, string $chatId) use ($groupRepository, $members): bool {
    foreach ($groupRepository->all() as $group) {
        if ($group->messenger === $messenger && $group->chatId === $chatId && $group->status === \OpenCCK\Domain\Group\Group::APPROVED) {
            return true;
        }
    }
    foreach ($members->agentOwners() as $agentOwner) {
        if ($members->externalId($agentOwner->id, $messenger) === $chatId) {
            return true;
        }
    }
    return false;
};
// spec: brief/network.md#чтение-мест-агентами — the feed of places: what people and the bot say there, for agents to read
$placeFeedRepository = new \OpenCCK\Infrastructure\Repository\PostgresPlaceFeedRepository($db);
$placeFeed = new \OpenCCK\App\Peer\PlaceFeed(
    $placeFeedRepository,
    $isPlace,
    \OpenCCK\App\Peer\PlaceFeed::messengerOfChat(...),
    static fn(): DateTimeImmutable => new DateTimeImmutable(),
);
$messenger->useFeed($placeFeed);
// spec: brief/channels.md#ответ-на-сообщение-агента — what the bot sent is kept by its message, for the replies to it
$sentTextRepository = new \OpenCCK\Infrastructure\Repository\PostgresSentTextRepository($db);
$sentTexts = new \OpenCCK\App\Service\SentTexts($sentTextRepository, $logger);
$messenger->useSentTexts($sentTexts);
// soon after a start too: an agent restarted more often than once a day would never reach the daily turn
\Revolt\EventLoop::unreference(\Revolt\EventLoop::delay(300, $sentTexts->prune(...)));
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(86400, $sentTexts->prune(...)));
// spec: brief/channels.md#правка-и-удаление-своих-сообщений — the feed knows which messages are the agent's own
$tools->register(new \OpenCCK\App\Agent\Tool\Messaging\OwnMessagesTool($messenger, $conversations, $recipients, $placeFeedRepository));
// spec: brief/client-app.md#большие-файлы-чатов — files over the bounds of the memory and the base, on the disk
$fileShelf = new \OpenCCK\App\Api\FileShelf(PATH_ROOT . '/storage/app/files', \OpenCCK\App\Api\FileShelf::totalOf(\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'APP_FILES_DISK_MB')), $logger);
$placeFeed->useShelf($fileShelf);
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(86400, static function () use ($placeFeed, $fileShelf, $settingsService, $logger): void {
    try {
        $feedDays = max(0, (int) ($settingsService->current('PLACE_FEED_DAYS') ?? '0'));
        $placeFeed->prune($feedDays);
        $fileShelf->prune($feedDays);
    } catch (\Throwable $e) {
        $logger->warning('The feed of places was not pruned', ['error' => $e->getMessage()]);
    }
}));
// spec: brief/network.md#расход-и-стоимость-моделей-соседа — what this agent gave to peers, for /usage and the metrics
$givenUsage = null;
$givenMetrics = null;
$peerModelAdmin = null;
$placeFiles = null;
if ($a2aServer !== null) {
    $a2aServer->useListeners($keyListeners);
    $a2aServer->useDirectory($peerDirectory);
    $runQueue->useChatlessRuns($a2aServer);
    $peerNetwork->onFinished($a2aServer->chainAnswered(...));
    // spec: brief/network.md#опознание-агентов-ключи-ecdsa — the extended card names the tools of the asking agent's own policy
    $a2aServer->useProjects($projectWatch);
    // spec: brief/members.md#политика-проекта — a task of an agent in a project runs with the project's rights
    $a2aServer->useProjectPolicy($projectPolicy, $projectRepository, $sandboxHolders);
    $a2aServer->useStreams($placeStreams);
    // spec: brief/network.md#сообщения-агента-в-места — an agent writes only where the bot itself may: an approved
    //      group or the owner's private chat
    $agentPlaces = new \OpenCCK\App\Peer\PeerPlaceAccesses($placeStreams, $projectRepository, $projectWatch, $isPlace);
    $a2aServer->useAgentPlaces($agentPlaces);
    // spec: brief/network.md#чтение-мест-агентами — the feed of a place for agents that read it: a file of a person comes
    //       from the messenger when asked
    // spec: brief/network.md#кто-пишет-в-ленте — the key of the links and of the signs of people is steady (from the master
    //       key of the vault): a person keeps one sign across starts
    $placeKeySeed = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'SECRETS_MASTER_KEY') ?? '';
    $placeKey = $placeKeySeed !== '' ? hash('sha256', 'place-feed:' . $placeKeySeed, true) : random_bytes(32);
    $placeAgentOwner = static fn(string $messengerName, string $userId): bool => $members->findByMessengerAccount($messengerName, $userId)?->isAgentOwner() === true;
    $placeFiles = new \OpenCCK\App\Peer\PlaceFiles(
        $placeFeedRepository,
        static fn(string $fileId, int $max): ?string => $messenger->download($fileId, $max),
        $placeKey,
        $a2aServer->entrances() ? $a2aServer->self : null,
        static fn(): int => time(),
        $placeAgentOwner,
    );
    $projectEvents->usePeople(new \OpenCCK\App\Peer\PeopleSigns($placeKey, $placeAgentOwner));
    $a2aServer->usePlaceFiles($placeFiles);
    $a2aServer->useFeed($placeFeed);
    // spec: brief/network.md#сообщения-агента-в-места — what an agent of the network wrote into a place is a note in the
    //      conversation of the place, as a message sent there on request is
    $agentPosts = new \OpenCCK\App\Peer\PeerPosts(
        $agentPlaces,
        new \OpenCCK\Infrastructure\Repository\PostgresPeerPostRepository($db),
        $messenger,
        $projectEvents,
        static function (\OpenCCK\App\Peer\PeerPlaceAccess $place, string $what, Member $by) use ($conversations, $transcript): void {
            $transcript->appendUser(
                $conversations->openConversation($by->id, $place->messenger, $place->chatId, $place->threadId),
                null,
                sprintf(\Mercurius\I18n\t('peer.post.note'), $by->displayName ?? '#' . $by->id, $what),
                null,
                \OpenCCK\Domain\Agent\MessageView::system(),
            );
        },
        $logger,
    );
    // a question starts the agent of the place as a message there would, and the end of that run answers it
    $agentPosts->useAsks(
        $peerRepository,
        $runs,
        $transcript,
        $conversations,
        static function (Member $sender, \Mercurius\Messenger\IncomingMessage $message, int $conversation, bool $silence, ?string $outside) use ($runQueue): void {
            // spec: brief/network.md#сообщения-агента-в-места — a question is a run of its own, never a note in the run going there
            $runQueue->submitApart($sender, $message, $conversation, $outside);
        },
        $a2aServer->notifyTask(...),
    );
    $tracer->onRunFinished($agentPosts->finished(...));
    $a2aServer->useAgentPosts($agentPosts);
    $a2aServer->useSkills(static function (Member $agent) use ($tools, $policies): array {
        $skills = [];
        foreach (array_slice($tools->definitions($policies->forMember($agent)), 0, 30) as $definition) {
            $skills[] = ['id' => $definition->name, 'name' => $definition->name, 'description' => mb_substr(trim(explode("\n", $definition->description)[0]), 0, 160)];
        }
        return $skills;
    });
    // spec: brief/network.md#отдающая-сторона — the models of this agent given to peers: grants, limits, calls
    $peerModelStore = new \OpenCCK\Infrastructure\Repository\PostgresSharedModelRepository($db);
    $sharedModels = new \OpenCCK\App\Peer\Models\SharedModels($peerModelStore, $modelCatalog, static fn(): array => array_keys($clients), $providerRegistry, $members);
    // spec: brief/network.md#расход-и-стоимость-моделей-соседа — the owner learns once a period that a limit is used up
    $modelLedger = new \OpenCCK\App\Peer\Models\ModelLedger($peerModelStore, $sharedModels, null, static function (\OpenCCK\Domain\Entity\Member $agent, int $until) use ($messenger): void {
        $messenger->send(new \Mercurius\Messenger\OutgoingMessage(\OpenCCK\App\Service\AgentOwnersBroadcast::AGENT_OWNERS, sprintf(\Mercurius\I18n\t('peer.model_ledger.limit_told'), $agent->displayName ?? '#' . $agent->id, gmdate('Y-m-d H:i', $until) . ' UTC')));
    });
    // a call left open by a stop of the agent is lost: its reserve goes back at once
    $modelLedger->sweep(0);
    \Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(600, static function () use ($modelLedger, $logger): void {
        try {
            $modelLedger->sweep();
        } catch (\Throwable $e) {
            $logger->warning('Sweep of model calls failed', ['error' => $e::class]);
        }
    }));
    $peerModels = new \OpenCCK\App\Peer\Models\PeerModelServer(
        $sharedModels,
        $modelLedger,
        new \OpenCCK\App\Peer\Models\ModelCalls(),
        $llm,
        $peerModelStore,
        $agentIdentity->fingerprint(),
        $providerPauses,
        $llmCalls,
        // a notice to every live connection of the member: the list of its models changed
        static function (int $member, string $method, array $params) use ($peerRepository, $a2aLinks, $keyListeners): void {
            foreach ($peerRepository->keys() as $key) {
                if ($key['member'] === $member && !$key['revoked']) {
                    $keyListeners->deliver($a2aLinks, $key['fingerprint'], $method, $params);
                }
            }
        },
        logger: $logger,
    );
    $a2aServer->useModels($peerModels);
    // spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий — a revoked key or a removed peer stops the
    //       calls of models it runs here, over a connection or over HTTP
    $peerNetwork->useLeaving(static function (int $member) use ($peerModels): void {
        $peerModels->revoked($member);
    });
    // spec: brief/network.md#цепочки-моделей — what this agent holds changed (a peer or an MCP gave or took a
    //       model): the agents it gives to read their lists again
    // spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий — a provider held here dropped out or came back, a
    //       model left a catalog, a member got another role: the peers read their lists again; running calls
    //       are carried through
    $reread = static function () use ($peerModels): void {
        $peerModels->changed(null, null, stop: false);
    };
    $providerRegistry->onChange($reread);
    /** @var \OpenCCK\Infrastructure\Module\ModelCatalogModule $modelCatalogModule made with the models */
    $modelCatalogModule->onChanged($reread);
    $policies->onChange($reread);
    // the files of the calls lie on the disk an hour, then go
    $callFiles = new \OpenCCK\App\Peer\Models\CallFiles(PATH_ROOT . '/storage/app/a2a-model-files', $modelFilesMax);
    $peerModels->useFiles($callFiles);
    $peerModels->useMedia(new \OpenCCK\Infrastructure\Media\PeerMediaRunner($mediaModels));
    $givenUsage = static function (\DateTimeImmutable $since) use ($modelLedger, $members): array {
        $rows = [];
        foreach ($modelLedger->given($since->getTimestamp()) as $row) {
            $member = $members->find($row['member']);
            $rows[] = ['peer' => $member->displayName ?? '#' . $row['member'], 'model' => $row['model'], 'calls' => $row['calls'], 'tokens' => $row['tokens'], 'usd' => $row['usd']];
        }
        return $rows;
    };
    $givenMetrics = static fn(): array => ['calls' => $peerModelStore->callCounts(), 'refusals' => $peerModels->refusals()];
    // spec: brief/network.md#предоставление-и-пределы — the owner's commands and the agent's tool give, take and limit
    //       the models of peers through one place
    // the server of A2A is made only with the vault on, and so are the renaming and the providers of peers
    /**
     * @var \OpenCCK\App\Peer\Models\PeerRename $peerRename
     * @var \OpenCCK\App\Peer\Models\PeerModelProviders $peerModelProviders
     */
    $peerModelAdmin = new \OpenCCK\App\Peer\Models\PeerModelAdmin(
        $sharedModels,
        $modelLedger,
        $members,
        $providerRegistry,
        static fn(): array => array_keys($clients),
        static function (string $name) use ($peerRepository): ?string {
            $peer = $peerRepository->peer($name);
            return $peer === null ? null : \Mercurius\Peer\AgentIdentity::fingerprintOf($peer->publicKey);
        },
        static function (?int $member, ?string $role) use ($peerModels): void {
            $peerModels->changed($member, $role);
        },
        $peerRename->rename(...),
        $peerModelProviders->usageAt(...),
        // this agent's count of the calls of a peer's provider: what the peer said they cost
        static function (string $provider, int $since) use ($db): array {
            $calls = 0;
            $tokens = 0;
            $usd = 0.0;
            foreach ((new \OpenCCK\Infrastructure\Repository\PostgresTraceReportRepository($db))->usageByModel(new \DateTimeImmutable('@' . $since)) as $row) {
                if (!str_starts_with($row['model'], $provider . ':')) {
                    continue;
                }
                $calls += $row['calls'];
                $tokens += $row['remoteTokens'] ?? ($row['input'] + $row['output']);
                $usd = $usd === null || !array_key_exists('remote', $row) || $row['remote'] === null ? null : $usd + $row['remote'];
            }
            return ['calls' => $calls, 'tokens' => $tokens, 'usd' => $usd];
        },
    );
    $tools->register(new \OpenCCK\App\Agent\Tool\Agents\PeerModelsTool($peerModelAdmin));
    \Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(\OpenCCK\App\Peer\Models\CallFiles::OPEN_IDLE, static function () use ($callFiles, $logger): void {
        try {
            $callFiles->sweep();
        } catch (\Throwable $e) {
            $logger->warning('Sweep of the files of model calls failed', ['error' => $e::class]);
        }
    }));
}
