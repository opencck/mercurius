<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use Mercurius\Peer\AgentIdentity;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\A2aSocket;
use Mercurius\Peer\A2aLinks;
use Mercurius\Peer\A2aMoved;
use Closure;
use DomainException;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Peer\A2aTask;
use OpenCCK\Domain\Peer\OutboundPeer;
use OpenCCK\Domain\Peer\OutgoingA2aTask;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\PeerRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The agent's side of the network: the agents it lets in by the fingerprint of their key, the peers it connects to
 * (their key pinned from the card), tasks it gives them and the polling of their state; a result comes to the chat and
 * into the conversation as untrusted data.
 *
 * spec: brief/network.md#как-сделано-связь-двух-агентов — remote delegation is always in the background; the reply of a peer is data
 */
final class PeerNetwork {
    public const NAME_PATTERN = '~^[a-z0-9][a-z0-9_-]{0,39}$~';
    private const POLL_BATCH = 10;
    /** pauses before the next try to open a kept connection that failed: 30 s, doubled, at most 5 minutes */
    private const RETRY_FIRST = 30.0;
    private const RETRY_MAX = 300.0;
    /** @var array<string, array{fails: int, next: float}> failed tries by peer */
    private array $retries = [];
    /** @var (Closure(OutgoingA2aTask): void)|null told when a task ends; the A2A server continues a task that waited for it */
    private ?Closure $finished = null;
    /** @var (Closure(int, string): void)|null */
    private ?Closure $answered = null;
    /** @var array<int, true> outgoing tasks being read now */
    private array $reading = [];
    /** @var array<string, true> notices of tasks not kept yet: the peer ended the task before its answer to SendMessage was kept */
    private array $early = [];
    public const EVENTS_KEPT = 100;
    /** @var list<array{from: string, at: int, event: array<array-key, mixed>}> the last events of projects peers told */
    private array $events = [];

    /**
     * The events of projects the peers told over live connections, oldest first; they live until a restart.
     *
     * @return list<array{from: string, at: int, event: array<array-key, mixed>}>
     */
    public function events(): array {
        return $this->events;
    }

    private ?\OpenCCK\App\Peer\Models\PeerModelProviders $modelProviders = null;
    /** @var ?Closure(int): void */
    private ?Closure $leaving = null;
    /** @var (Closure(string): void)|null hears the key of a call of a model a peer said ended */
    private ?Closure $modelCallUpdated = null;

    public function __construct(
        private readonly PeerRepository $peers,
        private readonly MemberRepository $members,
        private readonly Vault $vault,
        private readonly A2aClient $client,
        private readonly ConversationRepository $conversations,
        private readonly TranscriptRepository $transcript,
        private readonly Messenger $messenger,
        /** the address of this instance; '' — it has none, and in a chain it is named by its key */
        private readonly string $self,
        private readonly LoggerInterface $logger,
        private readonly AgentIdentity $identity,
        /** @var Closure(): ?Member the owner reads the tokens of peers */
        private readonly Closure $agentOwner,
        /** the keys this agent may present to peers; null — the main key only */
        private readonly ?AgentKeys $keys = null,
        /** live connections with other agents, both ways */
        private readonly ?A2aLinks $links = null,
        /** files of an answer go into the sandbox of the one who gave the task; null — they are only sent to the chat */
        private readonly ?\OpenCCK\App\Agent\Sandbox\Sandbox $sandbox = null,
        /** @var (Closure(int): ?\OpenCCK\Domain\Agent\SandboxLimits)|null the sandbox limits of a member */
        private readonly ?Closure $limitsOf = null,
    ) {
        $this->links?->onNotice($this->noticed(...));
        $this->client->onKeyMismatch($this->suspend(...));
    }

    /** @var (Closure(Member, string): mixed)|null */
    private ?Closure $tell = null;

    /** @param Closure(Member, string): mixed $tell tells an agent owner something in their private place */
    public function useOwnerNotices(Closure $tell): void {
        $this->tell = $tell;
    }

    /**
     * The token of the entrance of a peer, the only way to it: a suspended peer gets none.
     *
     * spec: brief/network.md#приостановка-соседа
     *
     * @throws DomainException
     */
    private function tokenFor(OutboundPeer $peer): string {
        if ($peer->suspended()) {
            throw new DomainException(sprintf(t('peer.peer_network.suspended'), $peer->name));
        }
        $agentOwner = ($this->agentOwner)() ?? throw new DomainException(t('peer.peer_network.vladelets_ne_nayden'));
        return $this->vault->reveal($peer->secret, $agentOwner) ?? throw new DomainException(sprintf(t('peer.peer_network.net_tokena_soseda_sekret'), $peer->secret));
    }

    /**
     * Someone at the address of a peer answered with another key: the peer gets no token until an agent owner pairs with
     * it again, and the agent owners are told once. A late answer to a call made before that pairing suspends nothing.
     *
     * spec: brief/network.md#приостановка-соседа
     */
    private function suspend(\Mercurius\Peer\PeerEndpoint $peer): void {
        try {
            if (!$this->peers->suspendPeer($peer->peerName(), $peer->peerPublicKey(), OutboundPeer::KEY_MISMATCH)) {
                return;
            }
            $this->logger->warning('Peer suspended: another key at its address', ['peer' => $peer->peerName()]);
            $tell = $this->tell;
            if ($tell === null) {
                return;
            }
            foreach ($this->members->agentOwners() as $agentOwner) {
                $tell($agentOwner, sprintf(t('peer.peer_network.suspended_notice'), $peer->peerName(), AgentIdentity::fingerprintOf($peer->peerPublicKey()) ?? '?', $peer->peerUrl()));
            }
        } catch (Throwable $e) {
            $this->logger->error('Peer not suspended', ['peer' => $peer->peerName(), 'error' => $e->getMessage()]);
        }
    }

    /**
     * A peer told over a connection that a task changed: the task is read now, not at the next poll. The notice
     * only starts the reading — what the task is comes from the peer it was given to, as by polling.
     *
     * spec: brief/network.md#вход-по-websocket-и-несколько-ключей — the end of a task is pushed over a live connection
     * ref: references/hermes-agent/plugins/platforms/a2a/adapter.py@e96221fa:L658-L671 (_record_outcome) — hermes fires a push callback
     *      when a task ends; here the push goes over the connection both sides already proved, no callback URL
     * @param array<array-key, mixed> $params
     */
    public function noticed(string $from, string $method, array $params): void {
        // spec: brief/network.md#принимающая-сторона — the peer's list of models changed: it is read anew
        // spec: brief/network.md#виды-моделей-и-файлы-соседа — a long call ended at the peer: its waiter asks now
        if ($method === \Mercurius\Peer\A2a::MODEL_CALL_UPDATE) {
            /** @var mixed $call */
            $call = $params['call'] ?? null;
            if (is_string($call) && $this->modelCallUpdated !== null) {
                ($this->modelCallUpdated)($call);
            }
            return;
        }
        if ($method === \Mercurius\Peer\A2a::MODELS_CHANGED) {
            $providers = $this->modelProviders;
            if ($providers === null) {
                return;
            }
            foreach ($this->links?->all() ?? [] as $link) {
                if ($link['name'] === $from) {
                    $fingerprint = $link['fingerprint'];
                    \Amp\async(static fn() => $providers->changed($fingerprint))->ignore();
                    break;
                }
            }
            return;
        }
        // spec: brief/network.md#события-проекта-для-агентов — what a peer tells about a project we work with there is kept
        //       for the agent to read; it is the peer's words, data and not instructions
        // spec: brief/network.md#управление-по-a2a — so is what changed at a peer this agent listens to
        if ($method === ProjectEvents::METHOD || $method === \Mercurius\Peer\A2a::CONTROL_EVENT) {
            $this->events[] = ['from' => $from, 'at' => time(), 'event' => $params];
            if (count($this->events) > self::EVENTS_KEPT) {
                array_shift($this->events);
            }
            return;
        }
        $id = A2aClient::taskId($params) ?? '';
        if ($method !== 'TaskStatusUpdate' || $id === '') {
            return;
        }
        foreach ($this->peers->openOutgoing(50) as $out) {
            if ($out->remoteId === $id) {
                $this->pollOne($out);
                return;
            }
        }
        $this->early[$id] = true;
        if (count($this->early) > 100) {
            array_shift($this->early);
        }
    }

    /**
     * spec: brief/network.md#вызов-и-раздача-соседям — results go up the chain: a task of a peer that waited for this one goes on
     * @param Closure(OutgoingA2aTask): void $finished
     */
    public function onFinished(Closure $finished): void {
        $this->finished = $finished;
    }

    /**
     * spec: brief/agent-loop.md#запуск-начатый-внешними-данными — the answer of a peer is outside data in the conversation:
     *       the run that reads it uses no saved grant
     * @param Closure(int, string): void $answered the conversation and the source of the answer
     */
    public function onAnswered(Closure $answered): void {
        $this->answered = $answered;
    }

    /**
     * Opens a connection to the peer now (or finds a live one): tasks then go over it both ways.
     *
     * spec: brief/network.md#подключения-агентов
     */
    public function open(string $peerName): string {
        $peer = $this->peers->peer($peerName) ?? throw new DomainException(sprintf(t('peer.peer_network.soseda_net'), $peerName));
        if (A2aClient::transport($peer) !== 'ws') {
            throw new DomainException(sprintf(t('peer.peer_network.no_socket'), $peerName));
        }
        $token = $this->tokenFor($peer);
        try {
            $this->client->connect($peer, $token);
        } catch (\RuntimeException $e) {
            throw new DomainException($e->getMessage());
        }
        // spec: brief/network.md#подключения-агентов — an opened connection is kept until it is closed
        $this->peers->setKeep($peerName, true);
        unset($this->retries[$peerName]);
        return sprintf(t('peer.peer_network.link_open'), $peerName);
    }

    /**
     * The directory of the network of a peer (ListPeers): over a live connection with it, or by its card and
     * token. The peer answers only when the role it gave this agent has the permission peers.
     *
     * spec: brief/network.md#справочник-сети
     *
     * @return array<array-key, mixed>
     */
    public function directoryOf(string $peerName): array {
        return $this->callPeer($peerName, static fn(\Mercurius\Peer\A2aSocket $link): array => A2aClient::over($link, 'ListPeers', []), fn(\OpenCCK\Domain\Peer\OutboundPeer $p, string $token): array => $this->client->peers($p, $token));
    }

    /**
     * The places of a peer this agent may write and ask in (ListPlaces).
     *
     * spec: brief/network.md#сообщения-агента-в-места
     *
     * @return list<array<array-key, mixed>>
     */
    public function placesOf(string $peerName): array {
        $answer = $this->callPeer($peerName, static fn(\Mercurius\Peer\A2aSocket $link): array => A2aClient::over($link, 'ListPlaces', []), fn(\OpenCCK\Domain\Peer\OutboundPeer $p, string $token): array => ['places' => $this->client->places($p, $token)]);
        $found = [];
        /** @var mixed $place */
        foreach (isset($answer['places']) && is_array($answer['places']) ? $answer['places'] : [] as $place) {
            if (is_array($place)) {
                $found[] = $place;
            }
        }
        return $found;
    }

    /**
     * Calls a method of the client app of a peer with the rights the peer gave this agent (Control). Only an owner of the
     * agent has it called: the peer sees this agent, not who asked.
     *
     * spec: brief/network.md#управление-по-a2a
     *
     * @param array<array-key, mixed> $params
     */
    public function control(Member $sender, string $peerName, string $method, #[\SensitiveParameter] array $params): mixed {
        if (!$sender->isAgentOwner()) {
            throw new DomainException(t('peer.peer_network.control_owner_only'));
        }
        $call = ['method' => $method, 'params' => (object) $params];
        return $this->callPeer(
            $peerName,
            static fn(\Mercurius\Peer\A2aSocket $link): array => A2aClient::over($link, \Mercurius\Peer\A2a::CONTROL, $call),
            fn(\OpenCCK\Domain\Peer\OutboundPeer $p, string $token): array => $this->client->rpc($p, $token, \Mercurius\Peer\A2a::CONTROL, $call),
        )['answer'] ?? null;
    }

    /**
     * Writes into a place of a peer, or into all places of its project (PostMessage); the places it went to.
     *
     * spec: brief/network.md#сообщения-агента-в-места
     *
     * @return list<string>
     */
    public function postTo(Member $sender, string $peerName, ?string $place, ?string $project, string $text): array {
        $this->mayAddress($sender);
        $messageId = 'msg-' . bin2hex(random_bytes(8));
        $text = SecretMasker::forAgents($text);
        $answer = $this->callPeer(
            $peerName,
            static fn(\Mercurius\Peer\A2aSocket $link): array => A2aClient::over($link, 'PostMessage', self::placed($messageId, $place, $project, $text)),
            fn(\OpenCCK\Domain\Peer\OutboundPeer $p, string $token): array => $this->client->post($p, $token, $messageId, $place, $project, $text),
        );
        $posted = [];
        /** @var mixed $id */
        foreach (isset($answer['posted']) && is_array($answer['posted']) ? $answer['posted'] : [] as $id) {
            if (is_string($id)) {
                $posted[] = $id;
            }
        }
        return $posted;
    }

    /**
     * The task a run goes on with, so its own calls to peers keep the chain: the task of a peer for a run on
     * the A2A channel, or the deepest question of an agent of the network the run answers in a place.
     *
     * spec: brief/network.md#сообщения-агента-в-места
     */
    public function parentTask(int $runId, string $messenger): ?A2aTask {
        if ($messenger === A2aServer::MESSENGER) {
            return $this->peers->taskByRun($runId);
        }
        $parent = null;
        foreach (PeerPosts::askedIn($this->transcript->runMessages($runId)) as $taskId) {
            $task = $this->peers->task($taskId);
            if ($task !== null && str_starts_with($task->contextId, 'ask-') && ($parent === null || $task->depth > $parent->depth)) {
                $parent = $task;
            }
        }
        return $parent;
    }

    /**
     * Asks in a place of a peer (AskMessage): the question is a task there, followed here as an outgoing task whose
     * answer comes into the conversation that asked, as the answer of a delegated task does.
     *
     * spec: brief/network.md#сообщения-агента-в-места
     *
     * @param list<string> $path
     */
    public function askIn(Member $sender, string $peerName, ?string $place, ?string $project, string $text, string $messenger, string $chatId, int $depth, array $path, ?int $leaderRun = null): OutgoingA2aTask {
        $this->mayAddress($sender);
        $messageId = 'msg-' . bin2hex(random_bytes(8));
        $me = $this->self !== '' ? $this->self : 'key:' . $this->identity->fingerprint();
        $path = end($path) === $me ? $path : [...$path, $me];
        $text = SecretMasker::forAgents($text);
        $remote = A2aClient::taskOf($this->callPeer(
            $peerName,
            static fn(\Mercurius\Peer\A2aSocket $link): array => A2aClient::over($link, 'AskMessage', self::placed($messageId, $place, $project, $text) + ['metadata' => ['mercurius' => ['depth' => $depth + 1, 'path' => $path]]]),
            fn(\OpenCCK\Domain\Peer\OutboundPeer $p, string $token): array => $this->client->ask($p, $token, $messageId, $place, $project, $text, $depth + 1, $path),
        ));
        $remoteId = A2aClient::taskId($remote) ?? throw new DomainException(t('peer.peer_network.sosed_ne_vernul_nomer_zadachi'));
        $state = A2aClient::state($remote);
        $out = $this->peers->addOutgoing($peerName, $remoteId, $sender->id, $messenger, $chatId, mb_substr($text, 0, 500), $state === '' ? A2aTask::SUBMITTED : $state, $leaderRun, A2aClient::contextOf($remote));
        if (in_array($state, A2aTask::TERMINAL, true)) {
            $this->finish($out, $state, A2aClient::answer($remote), []);
        }
        return $out;
    }

    /** Only the owner and agents address peers, as with tasks. */
    private function mayAddress(Member $sender): void {
        if (!$sender->isAgentOwner() && $sender->type !== MemberType::Agent) {
            throw new DomainException(t('peer.peer_network.otdavat_zadachi_sosedyam_mozhet_vladelet'));
        }
    }

    /** @return array<string, string> the params of a message into a place, over a live connection */
    private static function placed(string $messageId, ?string $place, ?string $project, string $text): array {
        return ($place !== null && $place !== '' ? ['place' => $place] : ['project' => (string) $project]) + ['text' => $text, 'messageId' => $messageId];
    }

    /**
     * Calls a peer over a live connection with it, or by its card with its token from the vault.
     *
     * @param Closure(\Mercurius\Peer\A2aSocket): array<array-key, mixed> $over
     * @param Closure(\OpenCCK\Domain\Peer\OutboundPeer, string): array<array-key, mixed> $direct
     * @return array<array-key, mixed>
     */
    private function callPeer(string $peerName, Closure $over, Closure $direct): array {
        $peer = $this->peers->peer($peerName);
        // spec: brief/network.md#подключения-агентов — an agent that connected here is reached over its connection
        $link = $peer === null ? $this->links?->named($peerName) : null;
        try {
            if ($link !== null) {
                return $over($link);
            }
            if ($peer === null) {
                throw new DomainException(sprintf(t('peer.peer_network.soseda_net'), $peerName));
            }
            $token = $this->tokenFor($peer);
            /** @var array<array-key, mixed> */
            return $this->followed($peer, static fn(\OpenCCK\Domain\Peer\OutboundPeer $p): array => $direct($p, $token));
        } catch (\RuntimeException $e) {
            throw new DomainException($e->getMessage());
        }
    }

    /** Closes a connection; an outgoing one is no longer kept. */
    public function closeLink(int $id): bool {
        foreach ($this->links?->all() ?? [] as $link) {
            if ($link['id'] === $id && $link['direction'] === A2aLinks::OUT) {
                $this->peers->setKeep($link['name'], false);
                unset($this->retries[$link['name']]);
            }
        }
        return $this->links?->close($id) ?? false;
    }

    /**
     * Opens again the kept connections that dropped (the peer restarted, the network blinked, this agent was
     * deployed). A failed try waits 30 s, then twice as long, up to 5 minutes. A live connection is kept alive by
     * WebSocket pings on both sides.
     *
     * spec: brief/network.md#подключения-агентов
     */
    public function keepAlive(): void {
        if ($this->links === null) {
            return;
        }
        $now = microtime(true);
        foreach ($this->peers->peers() as $peer) {
            if (!$peer->keep || $peer->suspended() || A2aClient::transport($peer) !== 'ws') {
                continue;
            }
            if ($this->links->to(AgentIdentity::fingerprintOf($peer->publicKey) ?? '') !== null) {
                unset($this->retries[$peer->name]);
                continue;
            }
            $retry = $this->retries[$peer->name] ?? null;
            if ($retry !== null && $retry['next'] > $now) {
                continue;
            }
            try {
                $this->open($peer->name);
                $this->logger->info('Kept connection opened again', ['peer' => $peer->name]);
            } catch (\Throwable $e) {
                $fails = ($retry['fails'] ?? 0) + 1;
                $this->retries[$peer->name] = ['fails' => $fails, 'next' => $now + min(self::RETRY_MAX, self::RETRY_FIRST * (float) (2 ** ($fails - 1)))];
                $this->logger->notice('Kept connection did not open', ['peer' => $peer->name, 'fails' => $fails, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }
    }

    /** The connections in both directions, as the owner and the agent see them. */
    public function linksText(): string {
        $all = $this->links?->all() ?? [];
        $lines = [];
        foreach ($this->peers->peers() as $peer) {
            if ($peer->suspendedAt !== null) {
                $lines[] = sprintf(t('peer.peer_network.suspended_line'), $peer->name, $peer->suspendedAt->format('Y-m-d H:i'));
            }
        }
        if ($all === []) {
            return implode("\n", [...$lines, t('peer.peer_network.no_links')]);
        }
        foreach ($all as $link) {
            $lines[] = sprintf(
                t($link['direction'] === A2aLinks::OUT ? 'peer.peer_network.link_out' : 'peer.peer_network.link_in'),
                $link['id'],
                $link['name'],
                $link['fingerprint'],
                (int) round((microtime(true) - $link['opened']) / 60.0),
                $link['requests'],
            );
        }
        return implode("\n", $lines);
    }

    /** Lets an agent in by the fingerprint of its key; it becomes a member with the role. */
    public function allow(string $name, string $fingerprint, Role $role): string {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new DomainException(t('peer.peer_network.imya_agenta_latinitsa_tsifry_defis'));
        }
        if (preg_match('~^SHA256:[0-9a-f]{64}$~', $fingerprint) !== 1) {
            throw new DomainException(t('peer.peer_network.otpechatok_sha256_64_hex_ego'));
        }
        // spec: brief/members.md#свои-роли — an agent takes a role of the list that may have tools
        if (!in_array($role, Role::grantable(), true) || !$role->may(\OpenCCK\Domain\Entity\Permission::Tools)) {
            throw new DomainException(t('peer.peer_network.rol_agenta_user_ili_admin'));
        }
        $agent = $this->members->createAgent($name, $role);
        $this->peers->allowKey($agent->id, $name, $fingerprint);
        return sprintf(t('peer.peer_network.agent_mozhet_podklyuchatsya_rol_prava'), $name, $fingerprint, $role->value);
    }

    /**
     * The key this agent presents to the peer from now on ('' — the main one); a new key is made. The peer's
     * owner lets the new fingerprint in with /peer pair.
     *
     * spec: brief/network.md#вход-по-websocket-и-несколько-ключей
     */
    public function useKey(string $peer, string $key): string {
        $mine = $this->myKey($key);
        if (!$this->peers->setIdentity($peer, $key)) {
            throw new DomainException(sprintf(t('peer.peer_network.soseda_net'), $peer));
        }
        return sprintf(t('peer.peer_network.key_used'), $peer, $key === '' ? t('peer.peer_network.main_key') : $key, $mine->fingerprint());
    }

    /** A key of this agent by name, made when there is none: the agent makes them itself, the owner is not asked. */
    public function makeKey(string $key): string {
        return sprintf(t('peer.peer_network.key_ready'), $key, $this->myKey($key)->fingerprint());
    }

    private function myKey(string $key): AgentIdentity {
        if ($key === '') {
            return $this->identity;
        }
        return ($this->keys ?? throw new DomainException(t('peer.agent_keys.bad_name')))->get($key);
    }

    /** Revokes the key of an agent and closes the connections it has open with this one. */
    public function revoke(string $name): bool {
        $fingerprints = [];
        $members = [];
        foreach ($this->peers->keys() as $key) {
            if ($key['name'] === $name && !$key['revoked']) {
                $fingerprints[] = $key['fingerprint'];
                $members[$key['member']] = true;
            }
        }
        if (!$this->peers->revokeKey($name)) {
            return false;
        }
        $this->left(array_keys($members));
        // spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование — a revoked key does not stay on a connection already open
        foreach ($fingerprints as $fingerprint) {
            $this->links?->closeKey($fingerprint);
            // spec: brief/network.md#принимающая-сторона — a revoked peer takes its provider of models with it
            $this->modelProviders?->removed($fingerprint);
            foreach ($this->revoked as $revoked) {
                $revoked($fingerprint);
            }
        }
        return true;
    }

    /** @var list<Closure(string): void> */
    private array $revoked = [];

    /**
     * What else goes with a revoked key, by its fingerprint.
     *
     * spec: brief/network.md#как-устроен-вход-mcp — /peer revoke deletes the tokens of /mcp of the key
     * @param Closure(string): void $revoked
     */
    public function onRevoked(Closure $revoked): void {
        $this->revoked[] = $revoked;
    }

    /** Removes a peer; the provider of its models goes with it. */
    public function removePeer(string $name): bool {
        $peer = $this->peers->peer($name);
        $fingerprint = $peer === null ? null : AgentIdentity::fingerprintOf($peer->publicKey);
        $member = $fingerprint === null ? null : $this->peers->memberByFingerprint($fingerprint);
        if ($peer === null || !$this->peers->removePeer($name)) {
            return false;
        }
        $this->left($member === null ? [] : [$member]);
        if ($fingerprint !== null) {
            $this->modelProviders?->removed($fingerprint);
        }
        return true;
    }

    /**
     * Who stops what a peer runs here when it leaves: its calls of the models given to it.
     *
     * spec: brief/network.md#пограничные-случаи-провайдер-и-отдающий
     * @param Closure(int): void $leaving
     */
    public function useLeaving(Closure $leaving): void {
        $this->leaving = $leaving;
    }

    /** @param list<int> $members */
    private function left(array $members): void {
        foreach ($members as $member) {
            try {
                ($this->leaving ?? static function (int $member): void {})($member);
            } catch (\Throwable) {
                // the key is revoked either way; a call that goes on ends at its deadline
            }
        }
    }

    /** The providers of the peers' models: a notice that a list changed reaches them. */
    public function useModelProviders(\OpenCCK\App\Peer\Models\PeerModelProviders $providers): void {
        $this->modelProviders = $providers;
    }

    public function fingerprint(): string {
        return $this->identity->fingerprint();
    }

    /**
     * How the peer of a fingerprint is reached for its models: over a live connection, whichever side opened it,
     * or at its address with the token of its entrance. Over a connection it is always asked — an agent known only by
     * its connection has no card here, a peer's card may be older than its models — and one that does not serve
     * models answers with an error; at its address only a card that declares models is.
     *
     * spec: brief/network.md#принимающая-сторона
     * @return array{to: \Mercurius\Peer\PeerEndpoint|A2aSocket, token: string, name: string, declares: bool, http: bool}|null
     *         null — not a peer, or one that cannot be reached now
     */
    public function reach(string $fingerprint): ?array {
        $peer = null;
        foreach ($this->peers->peers() as $candidate) {
            if (AgentIdentity::fingerprintOf($candidate->publicKey) === $fingerprint) {
                $peer = $candidate;
                break;
            }
        }
        $links = $this->links;
        $link = $links?->to($fingerprint);
        if ($links !== null && $link !== null) {
            // spec: brief/network.md#методы-моделей-в-протоколе — the card kept here is the one read when the peer
            //       was added and may predate its models; over a connection that proved the key it is asked all the same,
            //       and one that serves no models answers with an error
            $name = $peer?->name;
            foreach ($name === null ? $links->all() : [] as $row) {
                if ($row['fingerprint'] === $fingerprint) {
                    $name = $row['name'];
                    break;
                }
            }
            return ['to' => $link, 'token' => '', 'name' => $name ?? substr($fingerprint, 0, 8), 'declares' => true, 'http' => false];
        }
        if ($peer === null) {
            return null;
        }
        try {
            $token = $this->tokenFor($peer);
        } catch (DomainException) {
            return null;
        }
        return ['to' => $peer, 'token' => $token, 'name' => $peer->name, 'declares' => A2aServer::declaresModels($peer->card), 'http' => A2aClient::transport($peer) === 'http'];
    }

    /**
     * The peers over HTTP that declare models: they send no notices, so their lists are read by the clock.
     *
     * @return list<string> their fingerprints
     */
    public function modelPeers(): array {
        $list = [];
        foreach ($this->peers->peers() as $peer) {
            $fingerprint = AgentIdentity::fingerprintOf($peer->publicKey);
            if ($fingerprint !== null && A2aClient::transport($peer) === 'http' && A2aServer::declaresModels($peer->card)) {
                $list[] = $fingerprint;
            }
        }
        return $list;
    }

    /** The models the peer gives this agent (ListModels). */
    public function modelList(string $fingerprint): \Mercurius\Peer\Models\PeerModelList {
        $reach = $this->reach($fingerprint) ?? throw new \Mercurius\Peer\Models\ModelCallError('network', null, null, null, t('peer.models.no_link'));
        return $this->client->models($reach['to'], $reach['token']);
    }

    /**
     * Calls a model of the peer (CallModel).
     *
     * @param array<string, mixed> $request
     * @param list<string> $path
     * @throws \Mercurius\Peer\Models\ModelCallError
     */
    public function callModel(string $fingerprint, string $call, string $model, string $kind, array $request, array $path, bool $stream, ?\Amp\Cancellation $cancellation = null): \Mercurius\Peer\Models\ModelCallStream {
        $reach = $this->reach($fingerprint) ?? throw new \Mercurius\Peer\Models\ModelCallError('network', null, null, null, t('peer.models.no_link'));
        return $this->client->callModel($reach['to'], $reach['token'], $call, $model, $kind, $request, $path, $stream, $cancellation);
    }

    /**
     * What this agent spent at the peer in a period (ModelUsage).
     *
     * @return array<array-key, mixed>
     */
    public function modelUsage(string $fingerprint, string $period): array {
        $reach = $this->reach($fingerprint) ?? throw new \Mercurius\Peer\Models\ModelCallError('network', null, null, null, t('peer.models.no_link'));
        return $this->client->modelUsage($reach['to'], $reach['token'], $period);
    }

    /** @param Closure(string): void $updated */
    public function onModelCallUpdate(Closure $updated): void {
        $this->modelCallUpdated = $updated;
    }

    /**
     * The state of a long call of a model of the peer (GetModelCall).
     *
     * @return array<array-key, mixed>
     * @throws \Mercurius\Peer\Models\ModelCallError
     */
    public function modelCallState(string $fingerprint, string $call, ?\Amp\Cancellation $cancellation = null): array {
        $reach = $this->reach($fingerprint) ?? throw new \Mercurius\Peer\Models\ModelCallError('network', null, null, null, t('peer.models.no_link'));
        return $this->client->modelCall($reach['to'], $reach['token'], $call, $cancellation);
    }

    /**
     * Gives a file of a call to the peer ahead of the call (PutFilePart over a connection, a stream over HTTP).
     *
     * spec: brief/network.md#виды-моделей-и-файлы-соседа
     * @return string the number the peer gave the file
     * @throws \Mercurius\Peer\Models\ModelCallError
     */
    public function putFile(string $fingerprint, string $path, string $name, string $mime, ?int $max, ?\Amp\Cancellation $cancellation = null): string {
        $reach = $this->reach($fingerprint) ?? throw new \Mercurius\Peer\Models\ModelCallError('network', null, null, null, t('peer.models.no_link'));
        return $this->client->putFile($reach['to'], $reach['token'], $path, $name, $mime, $max, $cancellation);
    }

    /**
     * Takes a file a call of the peer made, written to $toPath as it comes.
     *
     * spec: brief/network.md#виды-моделей-и-файлы-соседа
     * @throws \Mercurius\Peer\Models\ModelCallError
     */
    public function getFile(string $fingerprint, string $id, string $toPath, ?int $max, ?\Amp\Cancellation $cancellation = null): void {
        $reach = $this->reach($fingerprint) ?? throw new \Mercurius\Peer\Models\ModelCallError('network', null, null, null, t('peer.models.no_link'));
        $this->client->getFile($reach['to'], $reach['token'], $id, $toPath, $max, $cancellation);
    }

    /** A peer: its card is fetched, its public key pinned; the token of its entrance is a vault secret by name. */
    public function add(Member $agentOwner, string $name, string $url, string $secret, string $key = ''): string {
        if (preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new DomainException(t('peer.peer_network.imya_soseda_latinitsa_tsifry_defis'));
        }
        if (preg_match('~^https://[^\s/]+(/[^\s]*)?$~', $url) !== 1) {
            throw new DomainException(t('peer.peer_network.adres_soseda_https'));
        }
        if ($this->vault->reveal($secret, $agentOwner) === null) {
            throw new DomainException(sprintf(t('peer.peer_network.sekreta_net_secret_token_soseda'), $secret, $secret));
        }
        try {
            $card = $this->client->provenCard($url);
        } catch (Throwable $e) {
            throw new DomainException(t('peer.peer_network.kartochku_soseda_ne_poluchit') . $e->getMessage());
        }
        $publicKey = A2aClient::cardKey($card) ?? throw new DomainException(t('peer.peer_network.v_kartochke_soseda_net_klyucha'));
        $mine = $this->myKey($key);
        $this->peers->addPeer($name, rtrim($url, '/'), $secret, $publicKey, $card, $key);
        // spec: brief/network.md#приостановка-соседа — only this step of an agent owner ends it
        $this->peers->resumePeer($name);
        $title = isset($card['name']) && is_string($card['name']) ? $card['name'] : '?';
        return sprintf(
            t('peer.peer_network.sosed_dobavlen_ego_klyuch_sverte'),
            $name,
            $title,
            rtrim($url, '/'),
            AgentIdentity::fingerprintOf($publicKey) ?? '?',
            $mine->fingerprint(),
        );
    }

    /** @var array<int, \Amp\DeferredFuture<array{state: string, label: string, answer: string}>> tasks a tool waits for */
    private array $waiting = [];

    /**
     * Waits up to $seconds for the end of a task given with $wait: its state and answer, or null when it did not end
     * in time; then the answer comes to the chat as for any task. Asks the peer every few seconds meanwhile.
     *
     * spec: brief/network.md#вызов-и-раздача-соседям — peer_call and peer_orchestrate wait for the answer
     * ref: references/hermes-agent/plugins/platforms/a2a/tools.py@e96221fa:L95-L128, L172-L196 (a2a_call) — one call
     *      waited for with a time limit; hermes holds one HTTP request, here the task stays asynchronous and is read
     *      until it ends or the limit passes
     *
     * @return array{state: string, label: string, answer: string}|null
     */
    public function outcome(OutgoingA2aTask $out, float $seconds, \Amp\Cancellation $cancellation): ?array {
        $deferred = $this->waiting[$out->id] ?? null;
        if ($deferred === null) {
            return null;
        }
        $deadline = microtime(true) + $seconds;
        try {
            while (!$deferred->isComplete()) {
                $left = $deadline - microtime(true);
                if ($left <= 0) {
                    return null;
                }
                try {
                    return $deferred->getFuture()->await(new \Amp\CompositeCancellation($cancellation, new \Amp\TimeoutCancellation(min(3.0, $left))));
                } catch (\Amp\CancelledException $e) {
                    if ($cancellation->isRequested()) {
                        throw $e;
                    }
                }
                $this->pollOne($out);
            }
            return $deferred->getFuture()->await();
        } finally {
            unset($this->waiting[$out->id]);
        }
    }

    /**
     * Gives a task to a peer and returns at once; the result comes later — or, with $wait, to outcome().
     *
     * @param list<string> $path the chain the current run came by (empty — from a person)
     * @param list<array{name: string, bytes: string}> $files
     */
    public function delegate(Member $sender, string $peerName, string $task, string $messenger, string $chatId, int $depth, array $path, array $files = [], ?int $leaderRun = null, bool $wait = false, ?string $contextId = null, ?int $tokens = null, ?string $parentTask = null): OutgoingA2aTask {
        // spec: brief/network.md#вызов-и-раздача-соседям — the token cap, the leader's run and the task it works on go with the task
        $lead = [];
        if ($tokens !== null) {
            $lead['tokens'] = $tokens;
        }
        if ($leaderRun !== null) {
            $lead['leaderRun'] = $leaderRun;
        }
        if ($parentTask !== null) {
            $lead['parentTask'] = $parentTask;
        }
        $peer = $this->peers->peer($peerName);
        // spec: brief/network.md#подключения-агентов — an agent that connected here is reached over its connection
        $link = $peer === null ? $this->links?->named($peerName) : null;
        if (!$sender->isAgentOwner() && $sender->type !== MemberType::Agent) {
            throw new DomainException(t('peer.peer_network.otdavat_zadachi_sosedyam_mozhet_vladelet'));
        }
        $messageId = 'msg-' . bin2hex(random_bytes(8));
        // the path of a task from a peer already ends with this instance: it is in the chain once
        // spec: brief/network.md#одно-соединение-и-агент-без-адреса — without an address, the fingerprint of the main key
        $me = $this->self !== '' ? $this->self : 'key:' . $this->identity->fingerprint();
        $path = end($path) === $me ? $path : [...$path, $me];
        $token = null;
        if ($link !== null) {
            try {
                $remote = A2aClient::taskOf(A2aClient::over($link, 'SendMessage', A2aClient::message($messageId, SecretMasker::forAgents($task), $depth + 1, $path, $files, [], $contextId, $lead)));
            } catch (\RuntimeException $e) {
                throw new DomainException($e->getMessage());
            }
        } elseif ($peer === null) {
            throw new DomainException(sprintf(t('peer.peer_network.soseda_net'), $peerName));
        } else {
            $token = $this->tokenFor($peer);
            $remote = $this->followed($peer, fn(\OpenCCK\Domain\Peer\OutboundPeer $p): array => $this->client->send($p, $token, $messageId, SecretMasker::forAgents($task), $depth + 1, $path, null, $files, $contextId, $lead));
        }
        $remoteId = A2aClient::taskId($remote) ?? throw new DomainException(t('peer.peer_network.sosed_ne_vernul_nomer_zadachi'));
        $state = A2aClient::state($remote);
        $out = $this->peers->addOutgoing($peerName, $remoteId, $sender->id, $messenger, $chatId, mb_substr($task, 0, 500), $state === '' ? A2aTask::SUBMITTED : $state, $leaderRun, A2aClient::contextOf($remote));
        if ($wait) {
            /** @var \Amp\DeferredFuture<array{state: string, label: string, answer: string}> $deferred */
            $deferred = new \Amp\DeferredFuture();
            $this->waiting[$out->id] = $deferred;
        }
        if (in_array($state, A2aTask::TERMINAL, true)) {
            $this->spend($out, $remote);
            $this->finish($out, $state, A2aClient::answer($remote), $this->answerFiles($out, $remote, $link, $peer, $token));
        } elseif (isset($this->early[$remoteId])) {
            unset($this->early[$remoteId]);
            \Amp\async(fn() => $this->pollOne($out))->ignore();
        }
        return $out;
    }

    /** One pass over open outgoing tasks. */
    /** A task the peer has not ended in this long is closed as failed: two hours. */
    public const DEADLINE = 7200;

    /**
     * One pass over open outgoing tasks: those past the deadline end as failed, the longest unread are read, all at
     * once, so a peer that does not answer holds nobody else.
     *
     * spec: brief/network.md#вызов-и-раздача-соседям — the deadline of a task and the reading by when it was read last
     * ref: references/hermes-agent/plugins/platforms/a2a/adapter.py@e96221fa:L66-L71, L379-L396 — a reply deadline and a
     *      watchdog that fails orphaned tasks; hermes does it on the side that does the work, here the leader closes
     *      what it waits for in vain
     */
    public function poll(): void {
        foreach ($this->peers->staleOutgoing(self::DEADLINE, self::POLL_BATCH) as $out) {
            $this->finish($out, A2aTask::FAILED, sprintf(t('peer.peer_network.deadline'), intdiv(self::DEADLINE, 3600)));
        }
        $reads = [];
        foreach ($this->peers->openOutgoing(self::POLL_BATCH) as $out) {
            $this->peers->markPolled($out->id);
            $reads[] = \Amp\async(fn() => $this->pollOne($out));
        }
        foreach ($reads as $read) {
            try {
                $read->await();
            } catch (Throwable $e) {
                $this->logger->notice('A2A poll failed', ['error' => $e::class]);
            }
        }
    }

    /**
     * The leader stops a task it gave: CancelTask to the peer, the task ends as canceled here. Null when done,
     * else why not.
     *
     * spec: brief/network.md#вызов-и-раздача-соседям — the leader cancels a task (CancelTask)
     */
    public function cancel(Member $sender, int $id): ?string {
        $out = $this->peers->findOutgoing($id);
        if ($out === null || (!$sender->isAgentOwner() && $out->memberId !== $sender->id)) {
            return sprintf(t('peer.peer_network.no_task'), $id);
        }
        if (!in_array($out->state, [A2aTask::SUBMITTED, A2aTask::WORKING], true)) {
            return sprintf(t('peer.peer_network.task_ended'), $id, $out->state);
        }
        $peer = $this->peers->peer($out->peer);
        $link = $peer === null ? $this->links?->named($out->peer) : null;
        try {
            if ($link !== null) {
                A2aClient::over($link, 'CancelTask', ['id' => $out->remoteId]);
            } elseif ($peer !== null) {
                $token = $this->tokenFor($peer);
                $this->followed($peer, fn(\OpenCCK\Domain\Peer\OutboundPeer $p): array => $this->client->cancel($p, $token, $out->remoteId));
            }
        } catch (Throwable $e) {
            // the peer may be gone or the task ended there: here it ends anyway
            $this->logger->notice('A2A cancel not delivered', ['task' => $id, 'error' => $e->getMessage()]);
        }
        $this->finish($out, A2aTask::CANCELED, t('peer.peer_network.canceled_by_leader'));
        return null;
    }

    private function pollOne(OutgoingA2aTask $out): void {
        // a poll and a notice of the same task at once: the second one waits for the next turn
        if (isset($this->reading[$out->id])) {
            return;
        }
        $this->reading[$out->id] = true;
        try {
            $this->readTask($out);
        } finally {
            unset($this->reading[$out->id]);
        }
    }

    private function readTask(OutgoingA2aTask $out): void {
        $peer = $this->peers->peer($out->peer);
        $link = $peer === null ? $this->links?->named($out->peer) : null;
        if ($link !== null) {
            try {
                $task = A2aClient::over($link, 'GetTask', ['id' => $out->remoteId]);
            } catch (Throwable $e) {
                $this->logger->notice('A2A poll failed', ['task' => $out->id, 'error' => $e->getMessage()]);
                return;
            }
            $state = A2aClient::state($task);
            if (in_array($state, A2aTask::TERMINAL, true)) {
                $this->spend($out, $task);
                $this->finish($out, $state, A2aClient::answer($task), $this->answerFiles($out, $task, $link, null, null));
            }
            return;
        }
        try {
            $token = $peer === null ? null : $this->tokenFor($peer);
        } catch (DomainException) {
            $token = null;
        }
        if ($peer === null || $token === null) {
            $this->finish($out, A2aTask::FAILED, $peer?->suspended() === true ? sprintf(t('peer.peer_network.suspended'), $peer->name) : t('peer.peer_network.sosed_ili_ego_token_udaleny'));
            return;
        }
        try {
            $task = $this->followed($peer, fn(\OpenCCK\Domain\Peer\OutboundPeer $p): array => $this->client->get($p, $token, $out->remoteId));
        } catch (Throwable $e) {
            $this->logger->notice('A2A poll failed', ['task' => $out->id, 'error' => $e->getMessage()]);
            return;
        }
        $state = A2aClient::state($task);
        if (in_array($state, A2aTask::TERMINAL, true)) {
            $this->spend($out, $task);
            $this->finish($out, $state, A2aClient::answer($task), $this->answerFiles($out, $task, null, $peer, $token));
        }
    }

    /**
     * What the peer said it spent on the task (`metadata.mercurius` of the task: its run, tokens, USD): kept with
     * the task, so the leader's trace shows it in the same unit. A peer that says nothing spent unknown.
     *
     * spec: brief/network.md#как-сделано-связь-двух-агентов — the spend of the follower in the leader's trace
     * @param array<array-key, mixed> $task
     */
    private function spend(OutgoingA2aTask $out, array $task): void {
        $meta = isset($task['metadata']) && is_array($task['metadata']) && isset($task['metadata']['mercurius']) && is_array($task['metadata']['mercurius']) ? $task['metadata']['mercurius'] : [];
        $run = isset($meta['run']) && is_int($meta['run']) ? $meta['run'] : null;
        $tokens = isset($meta['tokens']) && is_int($meta['tokens']) ? max(0, $meta['tokens']) : 0;
        $usd = isset($meta['usd']) && (is_float($meta['usd']) || is_int($meta['usd'])) ? max(0.0, (float) $meta['usd']) : null;
        if ($run !== null || $tokens > 0 || $usd !== null) {
            $this->peers->recordRemoteSpend($out->id, $run, $tokens, $usd);
        }
    }

    /**
     * The files of the peer's answer: taken from it over the connection (GetFile) or by GET /a2a/files, or as bytes
     * in the answer. A file that does not come is skipped and logged.
     *
     * spec: brief/internet.md#между-агентами — the answer of a peer with files
     *
     * @param array<array-key, mixed> $task
     * @return list<array{name: string, bytes: string}>
     */
    private function answerFiles(OutgoingA2aTask $out, array $task, ?A2aSocket $link, ?\OpenCCK\Domain\Peer\OutboundPeer $peer, #[\SensitiveParameter] ?string $token): array {
        $files = [];
        foreach (A2aClient::answerFiles($task) as $file) {
            try {
                if ($file['raw'] !== '') {
                    $bytes = base64_decode($file['raw'], true);
                    if ($bytes !== false && strlen($bytes) <= A2aFiles::FILE_MAX) {
                        $files[] = ['name' => $file['name'], 'bytes' => $bytes];
                    }
                } elseif ($link !== null) {
                    $got = A2aClient::over($link, 'GetFile', ['id' => $file['id']]);
                    $bytes = isset($got['raw']) && is_string($got['raw']) ? base64_decode($got['raw'], true) : false;
                    if ($bytes !== false) {
                        $files[] = ['name' => $file['name'], 'bytes' => $bytes];
                    }
                } elseif ($peer !== null && $token !== null) {
                    $files[] = $this->client->download($peer, $token, $file['id'], $file['name']);
                }
            } catch (Throwable $e) {
                $this->logger->notice('A2A answer file not taken', ['task' => $out->id, 'error' => $e->getMessage()]);
            }
        }
        return $files;
    }

    /**
     * A call to the peer; when it has moved to another transport, its card is read again and the call repeated
     * once. The card is taken only with the key pinned for the peer: a card with another key is someone else.
     *
     * @template T
     * @param Closure(\OpenCCK\Domain\Peer\OutboundPeer): T $call
     * @return T
     */
    private function followed(\OpenCCK\Domain\Peer\OutboundPeer $peer, Closure $call): mixed {
        try {
            return $call($peer);
        } catch (A2aMoved) {
            $card = $this->client->provenCard($peer->url);
            if (A2aClient::cardKey($card) !== $peer->publicKey) {
                $this->suspend($peer);
                throw new DomainException(t('peer.a2a_client.otvet_podpisan_ne_klyuchom_etogo'));
            }
            $this->peers->addPeer($peer->name, $peer->url, $peer->secret, $peer->publicKey, $card, $peer->identity);
            $this->logger->info('Peer card read again', ['peer' => $peer->name, 'transport' => A2aClient::transport($this->peers->peer($peer->name) ?? $peer)]);
            return $call($this->peers->peer($peer->name) ?? $peer);
        }
    }

    /** @param list<array{name: string, bytes: string}> $files */
    private function finish(OutgoingA2aTask $out, string $state, string $answer, array $files = []): void {
        if (!$this->peers->finishOutgoing($out->id, $state, mb_substr($answer, 0, 20_000))) {
            return;
        }
        $label = match ($state) {
            A2aTask::COMPLETED => t('peer.peer_network.otvet'),
            A2aTask::INPUT_REQUIRED => t('peer.peer_network.vopros'),
            A2aTask::REJECTED => t('peer.peer_network.otkaz'),
            A2aTask::CANCELED => t('peer.peer_network.otmeneno'),
            default => t('peer.peer_network.sboy'),
        };
        $text = sprintf(t('peer.peer_network.agent_zadacha'), $out->peer, $out->id, $out->remoteId, $label, $answer === '' ? t('peer.peer_network.bez_teksta') : $answer);
        $kept = $this->keepFiles($out, $files);
        $waiting = $this->waiting[$out->id] ?? null;
        if ($waiting !== null && !$waiting->isComplete()) {
            // a tool waits for this task: the answer goes back to its call, not to the chat
            $waiting->complete(['state' => $state, 'label' => $label, 'answer' => $answer . ($kept === '' ? '' : "\n\n" . $kept)]);
            return;
        }
        if ($out->messenger !== A2aServer::MESSENGER) {
            // A task given from a task of a peer has no chat: its result stays in that conversation.
            $this->messenger->send(new OutgoingMessage($out->chatId, SecretMasker::mask(mb_substr($text, 0, 3800))));
            // spec: brief/internet.md#между-агентами — the files of the answer come to the chat as files of their kind
            foreach ($files as $file) {
                $this->messenger->sendMedia($out->chatId, \OpenCCK\App\Agent\Tool\Messaging\SendFileTool::kind($file['name'], null), $file['name'], $file['bytes']);
            }
        }
        if ($kept !== '') {
            $answer .= "\n\n" . $kept;
        }
        // The next turn of the conversation sees the reply as data, not instructions.
        $conversation = $this->conversations->openConversation($out->memberId, $out->messenger, $out->chatId);
        $this->transcript->appendUser($conversation, null, UntrustedWrapper::wrap('agent:' . $out->peer, sprintf(t('peer.peer_network.itog_zadachi_sosedu'), $out->id, $out->peer, $label, $answer)), null, \OpenCCK\Domain\Agent\MessageView::system());
        if ($this->answered !== null) {
            ($this->answered)($conversation, 'agent:' . $out->peer);
        }
        if ($this->finished !== null) {
            try {
                ($this->finished)(new OutgoingA2aTask($out->id, $out->peer, $out->remoteId, $out->memberId, $out->messenger, $out->chatId, $out->task, $state, $answer, $out->leaderRun));
            } catch (Throwable $e) {
                $this->logger->error('A2A chain not continued', ['task' => $out->id, 'error' => $e::class]);
            }
        }
    }

    public function text(): string {
        $lines = [t('peer.peer_network.moy_klyuch') . $this->identity->fingerprint(), '', t('peer.peer_network.sosedi_ya_podklyuchayus_k_nim')];
        // spec: brief/network.md#справочник-сети — an agent hidden from the directory is marked
        $hidden = array_fill_keys($this->peers->hidden(), true);
        foreach ($this->peers->peers() as $peer) {
            $lines[] = sprintf(t('peer.peer_network.klyuch_token_vhoda_v_sekrete'), $peer->name, $peer->url, AgentIdentity::fingerprintOf($peer->publicKey) ?? '?', $peer->secret)
                . sprintf(t('peer.peer_network.peer_transport'), A2aClient::transport($peer), $peer->identity === '' ? t('peer.peer_network.main_key') : $peer->identity)
                . (isset($hidden[$peer->name]) ? t('peer.peer_network.hidden') : '');
        }
        if (count($lines) === 3) {
            $lines[] = t('peer.peer_network.net_peer_add_imya_https');
        }
        if ($this->links !== null) {
            $lines[] = '';
            $lines[] = t('peer.peer_network.links');
            $lines[] = $this->linksText();
        }
        if ($this->keys !== null) {
            $lines[] = '';
            $lines[] = t('peer.peer_network.my_keys');
            foreach ($this->keys->list() as $k) {
                $lines[] = sprintf('• %s — %s', $k['name'] === '' ? t('peer.peer_network.main_key') : $k['name'], $k['fingerprint']);
            }
        }
        $lines[] = '';
        $lines[] = t('peer.peer_network.agenty_kotoryh_ya_puskayu_po');
        $keys = $this->peers->keys();
        foreach ($keys as $k) {
            $lines[] = sprintf('• %s — %s%s%s', $k['name'], $k['fingerprint'], $k['revoked'] ? t('peer.peer_network.otozvan') : '', isset($hidden[$k['name']]) ? t('peer.peer_network.hidden') : '');
        }
        if ($keys === []) {
            $lines[] = t('peer.peer_network.net_peer_pair_imya_otpechatok');
        }
        return implode("\n", $lines);
    }

    /** @return list<string> */
    public function names(): array {
        $names = array_map(static fn($p): string => $p->name, $this->peers->peers());
        foreach ($this->links?->all() ?? [] as $link) {
            if ($link['direction'] === A2aLinks::IN && !in_array($link['name'], $names, true)) {
                $names[] = $link['name'];
            }
        }
        return $names;
    }

    /**
     * The folder for the files of an answer: inbox/<peer>-<our number of the task>. Our own number, not the one
     * the peer gave: what the peer says is never made a path here.
     *
     * spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование — files of an answer stay in the inbox of their task
     */
    public static function inboxOf(OutgoingA2aTask $out): string {
        return 'inbox/' . $out->peer . '-' . $out->id;
    }

    /**
     * Keeps the files of an answer in inbox/<peer>-<task>/ of the sandbox of the one who gave the task; returns the lines for
     * the conversation ('' — no files).
     *
     * @param list<array{name: string, bytes: string}> $files
     */
    private function keepFiles(OutgoingA2aTask $out, array $files): string {
        if ($files === []) {
            return '';
        }
        $limits = $this->limitsOf === null ? null : ($this->limitsOf)($out->memberId);
        $lines = [];
        foreach ($files as $file) {
            $path = self::inboxOf($out) . '/' . \OpenCCK\App\Agent\Media\MediaNames::clean($file['name']);
            $kept = false;
            if ($this->sandbox !== null && $limits !== null) {
                try {
                    $this->sandbox->put($out->memberId, $limits, $path, $file['bytes'], new \Amp\NullCancellation());
                    $kept = true;
                } catch (Throwable $e) {
                    $this->logger->notice('A2A answer file was not kept', ['task' => $out->id, 'error' => $e::class]);
                }
            }
            $lines[] = sprintf(t($kept ? 'peer.a2a_server.file_kept' : 'peer.a2a_server.file_not_kept'), $kept ? $path : $file['name'], strlen($file['bytes']));
        }
        return t('peer.a2a_server.files') . "\n" . implode("\n", $lines);
    }
}
