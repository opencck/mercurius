<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use Mercurius\Peer\A2a;
use Mercurius\Peer\AgentIdentity;
use Mercurius\Peer\A2aSocket;
use Mercurius\Peer\A2aLinks;
use Mercurius\Peer\A2aTransport;
use Amp\DeferredCancellation;
use Closure;
use DateTimeImmutable;
use Mercurius\Llm\MessageRole as LlmRole;
use OpenCCK\App\Agent\AgentLoop;
use OpenCCK\App\Agent\ChatlessRuns;
use OpenCCK\App\Agent\PromptBuilder;
use OpenCCK\App\Agent\RunObserver;
use OpenCCK\App\Agent\WorkObserver;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Peer\A2aTask;
use OpenCCK\Domain\Peer\OutgoingA2aTask;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\PeerRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\RunRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

use function Amp\async;

use function Mercurius\I18n\t;

/**
 * The side that takes tasks from peers over A2A v1.0 (JSON-RPC). The entrance needs the token of this
 * instance (A2A_TOKEN); who speaks is known by the ECDSA key that signs each request (method, path, time, a one-time
 * number, the hash of the body), and the owner lets an agent in by the fingerprint of its key. A known agent is a
 * member of kind agent with its own policy; its task runs under that policy, approvals go to this agent's owner,
 * the answer leaves without secrets and signed by this agent's key. Checks in order: token, signature, time, replay,
 * known key, rate, method, a repeated message, a loop in the chain, the cap of turns in one context.
 *
 * spec: brief/network.md#протокол-a2a-v10 — the protocol, trust and safety
 * ref: references/hermes-agent/plugins/platforms/a2a/adapter.py@e96221fa:L229-L270 (do_POST) — ordered checks, first
 *      failure wins; L577-L588 — idempotency by message; L379-L396 (_watchdog_loop) — stale tasks fail
 * ref: references/hermes-agent/plugins/platforms/a2a/protocol.py@e96221fa:L23-L53 — states, roles, error codes, the
 *      INPUT_REQUIRED marker, the ping-pong cap; L60-L91 (build_agent_card); L258-L276 — 60 requests a minute
 * ref: references/hermes-agent/plugins/platforms/a2a/security.py@e96221fa:L101-L130 (authenticate) — identity from the
 *      credential, never the body. Here the credential is a signature by the agent's key, the token only opens the entrance; answers are signed too, hermes does not sign them
 */
final class A2aServer implements ChatlessRuns {
    public const MESSENGER = 'a2a';
    /** how the id of a conversation with a peer begins */
    public const CHAT_PREFIX = 'a2a-';
    public const MAX_DEPTH = 3;
    public const MAX_TURNS = 5;
    public const RATE = 60;
    public const TEXT_MAX = 20_000;
    public const STALE_SECONDS = 3600;
    public const CLOCK_SKEW = 300;
    public const INPUT_REQUIRED_MARKER = '[INPUT_REQUIRED]';

    public const ERR_PARSE = -32700;
    public const ERR_INVALID_PARAMS = -32602;
    public const ERR_METHOD_NOT_FOUND = -32601;
    public const ERR_TASK_NOT_FOUND = -32001;
    public const ERR_TASK_NOT_CANCELABLE = -32002;
    public const ERR_UNAUTHORIZED = A2a::ERR_UNAUTHORIZED;
    public const ERR_RATE_LIMITED = A2a::ERR_RATE_LIMITED;

    /** method => [handler, is A2A v1.0 name] */
    private const METHODS = [
        'SendMessage' => ['send', true], 'message/send' => ['send', false],
        'GetTask' => ['get', true], 'tasks/get' => ['get', false],
        'CancelTask' => ['cancel', true], 'tasks/cancel' => ['cancel', false],
        'GetExtendedAgentCard' => ['extended', true], 'agent/getAuthenticatedExtendedCard' => ['extended', false],
        // spec: brief/internet.md#между-агентами — a file of an answer over a connection, when the peer has no address
        'GetFile' => ['file', true],
        // spec: brief/network.md#слежение-за-проектом — the projects an agent may work with, as channels
        'ListProjects' => ['projects', true],
        'SubscribeProject' => ['subscribe', true],
        'UnsubscribeProject' => ['unsubscribe', true],
        // spec: brief/network.md#потоки-мест-для-агентов — the streams of places the owner gave to this agent
        'ListStreams' => ['streams', true],
        'SubscribeStream' => ['stream_on', true],
        'UnsubscribeStream' => ['stream_off', true],
        // spec: brief/network.md#сообщения-агента-в-места — the chats and topics this agent may write and ask in
        'ListPlaces' => ['places', true],
        'PostMessage' => ['post', true],
        'AskMessage' => ['ask', true],
        // spec: brief/network.md#чтение-мест-агентами — the feed of a place this agent may read, and its files
        'ReadPlace' => ['read_place', true],
        'GetPlaceFile' => ['place_file', true],
        // spec: brief/network.md#справочник-сети — the directory of the network, for an agent with the permission peers
        'ListPeers' => ['peers', true],
    ];
    /** spec: brief/network.md#управление-по-a2a — a method of the client app, called by a peer with its own rights */
    public const CONTROL = A2a::CONTROL;

    /** @var (Closure(Run): ?RunObserver)|null */
    private ?Closure $stepsOf = null;

    /**
     * Who keeps the steps of a run a peer started: the peer reads them as a member reads those of its own chat.
     *
     * @param Closure(Run): ?RunObserver $observer
     */
    public function useSteps(Closure $observer): void {
        $this->stepsOf = $observer;
    }

    private ?PeerControl $control = null;

    public function useControl(PeerControl $control): void {
        $this->control = $control;
    }

    /**
     * Control {method, params}: the answer of the protocol of the app is the result.
     *
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function controlled(PeerControl $control, Member $agent, mixed $id, array $params): array {
        $method = isset($params['method']) && is_string($params['method']) ? $params['method'] : '';
        $given = $params['params'] ?? [];
        if ($method === '' || !is_array($given)) {
            return self::error($id, self::ERR_INVALID_PARAMS, 'Control needs method and params, an object');
        }
        // the role may have changed since the connection was opened
        $now = $this->members->find($agent->id);
        if ($now === null || $now->status !== \OpenCCK\Domain\Entity\MemberStatus::Active) {
            return self::error($id, self::ERR_UNAUTHORIZED, 'this agent is not let in');
        }
        try {
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['answer' => $control->call($now, $method, $given)]];
        } catch (PeerControlRefused $e) {
            return self::error($id, $e->rpcCode, $e->getMessage());
        }
    }

    private ?PeerDirectory $directory = null;
    private ?\OpenCCK\App\Peer\Models\PeerModelServer $models = null;

    /**
     * The models this agent gives to peers. Their calls have their own limits (calls a minute, at once, money):
     * the limit of tasks does not count them.
     *
     * spec: brief/network.md#отдающая-сторона
     */
    public function useModels(\OpenCCK\App\Peer\Models\PeerModelServer $models): void {
        $this->models = $models;
    }

    public function models(): ?\OpenCCK\App\Peer\Models\PeerModelServer {
        return $this->models;
    }

    public function useDirectory(PeerDirectory $directory): void {
        $this->directory = $directory;
    }

    /**
     * The directory of the network to an agent whose role has the permission peers: deterministic, no run of a model.
     *
     * @return array<string, mixed>
     */
    private function peerDirectory(Member $agent, mixed $id): array {
        if ($this->directory === null) {
            return self::error($id, self::ERR_METHOD_NOT_FOUND, 'the directory of the network is not available');
        }
        if (!$agent->role->may(\OpenCCK\Domain\Entity\Permission::Peers)) {
            return self::error($id, self::ERR_UNAUTHORIZED, 'the role of this agent has no permission peers');
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->directory->of($agent)];
    }

    private ?\OpenCCK\Domain\Repository\PlaceStreamRepository $streams = null;

    public function useStreams(\OpenCCK\Domain\Repository\PlaceStreamRepository $streams): void {
        $this->streams = $streams;
    }

    /**
     * The streams of places given to the agent, subscribing and leaving; a stream not given to it is refused with why.
     *
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function streams(Member $agent, mixed $id, string $handler, array $params): array {
        if ($this->streams === null) {
            return self::error($id, self::ERR_METHOD_NOT_FOUND, 'streams are not available');
        }
        if ($handler !== 'streams') {
            $stream = isset($params['stream']) && is_int($params['stream']) ? $this->streams->find($params['stream']) : null;
            if ($stream === null || $stream->memberId !== $agent->id) {
                return self::error($id, self::ERR_INVALID_PARAMS, 'this stream is not given to this agent: the owner of the agent gives streams (ListStreams)');
            }
            $this->streams->setSubscribed($stream->id, $handler === 'stream_on');
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['streams' => array_map(static fn(\OpenCCK\Domain\Peer\PlaceStream $s): array => $s->toArray(), $this->streams->of($agent->id))]];
    }

    private ?PeerPlaceAccesses $places = null;

    /** spec: brief/network.md#сообщения-агента-в-места */
    public function useAgentPlaces(PeerPlaceAccesses $places): void {
        $this->places = $places;
    }

    /** @return array<string, mixed> */
    private function placesOf(Member $agent, mixed $id): array {
        if ($this->places === null) {
            return self::error($id, self::ERR_METHOD_NOT_FOUND, 'places are not available');
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['places' => array_map(static fn(PeerPlaceAccess $p): array => $p->toArray(), $this->places->of($agent, true))]];
    }

    private ?PlaceFiles $placeFiles = null;
    private ?PlaceFeed $feed = null;

    /** spec: brief/network.md#личка-агента-как-место — tasks of agents and their answers go to their private conversation */
    public function useFeed(PlaceFeed $feed): void {
        $this->feed = $feed;
    }

    /** spec: brief/network.md#чтение-мест-агентами */
    public function usePlaceFiles(PlaceFiles $files): void {
        $this->placeFiles = $files;
    }

    /**
     * ReadPlace {place, since?, until?, before?, limit?}: the messages of a place the agent may read, oldest first.
     *
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function readPlace(Member $agent, mixed $id, array $params): array {
        $place = $this->readable($agent, $params);
        if (!$place instanceof PeerPlaceAccess) {
            return self::error($id, $place[0], $place[1]);
        }
        $since = self::moment($params, 'since');
        $until = self::moment($params, 'until');
        if ($since === false || $until === false) {
            return self::error($id, self::ERR_INVALID_PARAMS, 'since and until are times in ISO 8601, like 2026-12-04T10:00:00Z');
        }
        $before = isset($params['before']) && is_int($params['before']) ? $params['before'] : null;
        $limit = isset($params['limit']) && is_int($params['limit']) ? $params['limit'] : 50;
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->placeFiles()->page($place, $since, $until, $before, $limit)];
    }

    /**
     * GetPlaceFile {place, entry, file}: a file of a message of a place the agent may read.
     *
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function placeFile(Member $agent, mixed $id, array $params): array {
        $place = $this->readable($agent, $params);
        if (!$place instanceof PeerPlaceAccess) {
            return self::error($id, $place[0], $place[1]);
        }
        $entry = isset($params['entry']) && is_int($params['entry']) ? $params['entry'] : null;
        $file = isset($params['file']) && is_int($params['file']) ? $params['file'] : 0;
        if ($entry === null) {
            return self::error($id, self::ERR_INVALID_PARAMS, 'entry is the number of a message from ReadPlace');
        }
        $answer = $this->placeFiles()->file($place, $entry, $file);
        return is_string($answer) ? self::error($id, self::ERR_INVALID_PARAMS, $answer) : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $answer];
    }

    private function placeFiles(): PlaceFiles {
        return $this->placeFiles ?? throw new \LogicException('the files of places are not set');
    }

    /**
     * The place the agent reads, or [code, why not].
     *
     * @param array<array-key, mixed> $params
     * @return PeerPlaceAccess|array{int, string}
     */
    private function readable(Member $agent, array $params): PeerPlaceAccess|array {
        if ($this->places === null || $this->placeFiles === null) {
            return [self::ERR_METHOD_NOT_FOUND, 'reading places is not available'];
        }
        $placeId = isset($params['place']) && is_string($params['place']) ? $params['place'] : '';
        $place = $placeId === '' ? null : $this->places->find($agent, $placeId, true);
        return $place ?? [self::ERR_INVALID_PARAMS, 'not a place this agent may read (ListPlaces)'];
    }

    /**
     * A time of the params: null — not given, false — not a time.
     *
     * @param array<array-key, mixed> $params
     */
    private static function moment(array $params, string $key): \DateTimeImmutable|null|false {
        /** @var mixed $value */
        $value = $params[$key] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || preg_match('~^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?)?(Z|[+-]\d{2}:?\d{2})?$~', $value) !== 1) {
            return false;
        }
        try {
            return new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return false;
        }
    }

    private ?PeerPosts $posts = null;

    /** spec: brief/network.md#сообщения-агента-в-места */
    public function useAgentPosts(PeerPosts $posts): void {
        $this->posts = $posts;
    }

    /**
     * PostMessage: the message of the agent goes into a place it may write to; files are parts of params.files, as in
     * the parts of a message.
     *
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function post(Member $agent, mixed $id, array $params): array {
        if ($this->posts === null) {
            return self::error($id, self::ERR_METHOD_NOT_FOUND, 'posting into places is not available');
        }
        $parts = ['parts' => isset($params['files']) && is_array($params['files']) ? $params['files'] : []];
        try {
            return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->posts->post($agent, $params, $this->files?->ofMessage($agent->id, $parts) ?? self::files($parts))];
        } catch (PeerPostRefused $e) {
            return self::error($id, self::ERR_INVALID_PARAMS, $e->getMessage());
        }
    }

    /**
     * AskMessage: the question goes into the place and starts the agent there; the answer is an A2A task, read with
     * GetTask and told with TaskStatusUpdate. A question that came around the chain is refused before it is sent; one to a
     * project without places is a task of the project, as SendMessage with metadata.project.
     *
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function ask(Member $agent, mixed $id, array $params, string $via): array {
        if ($this->posts === null) {
            return self::error($id, self::ERR_METHOD_NOT_FOUND, 'questions in places are not available');
        }
        [$depth, $path] = self::chain($params);
        if (in_array($this->chainName(), $path, true) || $depth >= self::MAX_DEPTH) {
            return self::error($id, self::ERR_INVALID_PARAMS, 'the question came around the chain of agents or the chain is longer than ' . self::MAX_DEPTH);
        }
        $parts = isset($params['files']) && is_array($params['files']) ? $params['files'] : [];
        try {
            $task = $this->posts->ask($agent, $params, $this->files?->ofMessage($agent->id, ['parts' => $parts]) ?? self::files(['parts' => $parts]), $depth, [...$path, $this->chainName()]);
        } catch (PeerPostRefused $e) {
            return self::error($id, self::ERR_INVALID_PARAMS, $e->getMessage());
        }
        if ($task !== null) {
            return self::result($id, $this->view($task), true);
        }
        $text = isset($params['text']) && is_string($params['text']) ? $params['text'] : '';
        $metadata = isset($params['metadata']) && is_array($params['metadata']) ? $params['metadata'] : [];
        return $this->send($agent, $id, ['message' => ['messageId' => $params['messageId'] ?? '', 'parts' => [['text' => $text], ...$parts], 'metadata' => ['project' => $params['project'] ?? null]], 'metadata' => $metadata], true, $via);
    }

    /** Tells the agent of a task over its live connections that the task changed: the answer of a question. */
    public function notifyTask(A2aTask $task, string $state): void {
        $this->tell($task, $state);
    }

    private ?ProjectWatch $projectWatch = null;

    /** spec: brief/network.md#слежение-за-проектом */
    public function useProjects(ProjectWatch $projectWatch): void {
        $this->projectWatch = $projectWatch;
    }

    private ?\OpenCCK\App\Service\ProjectPolicy $projectRights = null;
    private ?\OpenCCK\Domain\Repository\ProjectRepository $projectsOfChats = null;

    /** spec: brief/members.md#политика-проекта — a task of an agent in a project runs with the project's rights */
    public function useProjectPolicy(\OpenCCK\App\Service\ProjectPolicy $rights, \OpenCCK\Domain\Repository\ProjectRepository $projects, ?\OpenCCK\App\Service\SandboxHolders $holders = null): void {
        $this->projectRights = $rights;
        $this->projectsOfChats = $projects;
        $this->holders = $holders;
    }

    /** spec: brief/agent-loop.md#папка-контекста — an agent in a project works in the project's folder */
    private ?\OpenCCK\App\Service\SandboxHolders $holders = null;

    /**
     * The rights of the agent's run in this conversation: in a project — the project's, as for a person who writes in
     * the project's chat (a reader only reads); elsewhere, or without access to the project, — the agent's own.
     *
     * spec: brief/members.md#политика-проекта
     */
    private function policyIn(Member $agent, int $conversationId): \OpenCCK\Domain\Agent\MemberPolicy {
        $rights = $this->projectRights;
        if ($rights !== null) {
            $meta = $this->conversations->meta($conversationId);
            $project = $meta === null ? null : $this->projectsOfChats?->active($meta->messenger, $meta->chatId, $meta->threadId);
            if ($project !== null) {
                $inProject = $rights->forRun($project, $agent);
                if ($inProject !== null) {
                    // spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — an agent in a project gets its connections
                    return $inProject->withMcpContext(\OpenCCK\Domain\Agent\WorkContext::project($project->id), open: true, holder: $this->holders?->forProject($project));
                }
            }
        }
        return $this->policies->forMember($agent);
    }

    /**
     * The list of projects of an agent, subscribing and leaving: what joining and leaving a chat is for a person.
     *
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function projects(Member $agent, mixed $id, string $handler, array $params): array {
        if ($this->projectWatch === null) {
            return self::error($id, self::ERR_METHOD_NOT_FOUND, 'projects are not available');
        }
        if ($handler !== 'projects') {
            /** @var mixed $named */
            $named = $params['project'] ?? null;
            $project = is_string($named) || is_int($named) ? $this->projectWatch->find($agent, (string) $named) : null;
            if ($project === null) {
                return self::error($id, self::ERR_INVALID_PARAMS, 'no such project among the projects of this agent (ListProjects)');
            }
            if ($handler === 'unsubscribe') {
                $this->projectWatch->unsubscribe($agent, $project);
            } elseif (($params['work'] ?? false) === true) {
                $this->projectWatch->enter($agent, $project);
            } else {
                $this->projectWatch->subscribe($agent, $project);
            }
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['projects' => $this->projectWatch->available($agent)]];
    }

    /** @var array<int, list<float>> request times by agent */
    private array $hits = [];
    /** @var array<string, DeferredCancellation> */
    private array $cancels = [];
    /** the counts of the last runs: they go with the answer, and a restart may lose them */
    private const WORK_KEPT = 200;
    /** @var array<int, WorkObserver> by the number of the run */
    private array $work = [];
    /** @var array<int, true> runs whose peers answered while the run still worked: they sum up when it ends */
    private array $answered = [];
    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;

    /** @param (Closure(): DateTimeImmutable)|null $now */
    public function __construct(
        private readonly PeerRepository $peers,
        private readonly MemberRepository $members,
        private readonly AgentLoop $loop,
        private readonly RunRepository $runs,
        private readonly TranscriptRepository $transcript,
        private readonly ConversationRepository $conversations,
        private readonly PolicyService $policies,
        private readonly string $model,
        /** the public address of this instance; '' — it has none and only dials (no entrances) */
        public readonly string $self,
        private readonly string $name,
        private readonly string $description,
        private readonly LoggerInterface $logger,
        private readonly AgentIdentity $identity,
        #[SensitiveParameter] private readonly string $token,
        ?Closure $now = null,
        /** ws — peers connect by WebSocket (/a2a/ws) and prove their keys once; http — POST /a2a, every request signed */
        public readonly string $transport = 'http',
        /** the live connections: an incoming one is listed here once the agent proved its key */
        private readonly ?A2aLinks $links = null,
        /** files a peer sends go into the sandbox home of its agent; null — they are not kept */
        private readonly ?\OpenCCK\App\Agent\Sandbox\Sandbox $sandbox = null,
        /** an unknown agent that proved its key is shown to the owner; null — it is only told to ask for /peer pair */
        private readonly ?AgentKnocks $requests = null,
        /** files between agents: uploads, references, answers; null — only bytes in parts, up to 5 MB */
        private readonly ?A2aFiles $files = null,
        /** @var (Closure(int): ?float)|null the cost of a run in USD, for the leader's trace; null — not reported */
        private readonly ?Closure $costOf = null,
        /** seconds the old connection has to answer when a second one with the same agent is refused */
        private readonly float $probe = 5.0,
    ) {
        $this->now = $now ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * Whether peers may connect here: an address and an entrance token. Without them the agent still serves
     * whatever comes over the connections it opened.
     *
     * spec: brief/network.md#одно-соединение-и-агент-без-адреса
     */
    public function entrances(): bool {
        return $this->self !== '' && $this->token !== '';
    }

    /**
     * This instance in the path of a chain: its address, or the fingerprint of its main key when it has none — a loop
     * is caught either way.
     *
     * spec: brief/network.md#одно-соединение-и-агент-без-адреса
     */
    public function chainName(): string {
        return $this->self !== '' ? $this->self : 'key:' . $this->identity->fingerprint();
    }

    /**
     * Who answers requests a peer sends back on a connection this agent opened. Checked on every request: the
     * agent of that key, if this agent's owner let it in; otherwise the peer knocks (the owner gets a card) and is
     * refused — once the owner lets it in, the same connection carries its tasks, no reconnecting.
     *
     * spec: brief/network.md#незнакомый-агент-стучится — a peer on my connection knocks too
     * ref: references/hermes-agent/plugins/platforms/a2a/security.py@e96221fa:L121-L129 — hermes keeps whom it calls and
     *      whom it serves apart (trusted_peers); here too, and the owner adds to the second list with a card
     *
     * @return \Closure(array<array-key, mixed>, A2aSocket): array<string, mixed>
     */
    public function handlerFor(string $fingerprint, string $name = '', string $url = ''): \Closure {
        return function (array $request, A2aSocket $socket) use ($fingerprint, $name, $url): array {
            $id = $this->peers->memberByFingerprint($fingerprint);
            $agent = $id === null ? null : $this->members->find($id);
            if ($agent === null || $agent->type !== MemberType::Agent) {
                /** @var mixed $requestId */
                $requestId = $request['id'] ?? null;
                return self::error($requestId, self::ERR_UNAUTHORIZED, $this->unknown($fingerprint, $name, $url, 'out'));
            }
            return $this->handle($agent, $request, 'out', $socket->notify(...), $socket->gone())[1];
        };
    }

    /** The entrance token of this instance, as the Authorization header carries it. */
    public function entrance(string $authorization): bool {
        return $this->token !== '' && hash_equals('Bearer ' . $this->token, trim($authorization));
    }

    /**
     * The key in the header is of an agent the owner let in. Only says how much of the body to read: the signature is
     * checked after.
     */
    public function knows(string $keyHeader): bool {
        $key = base64_decode($keyHeader, true);
        $fingerprint = $key === false || $key === '' ? null : AgentIdentity::fingerprintOf($key);
        return $fingerprint !== null && $this->peers->memberByFingerprint($fingerprint) !== null;
    }

    public function identity(): AgentIdentity {
        return $this->identity;
    }

    /**
     * Who sends the request: the token of the entrance, then the signature by the agent's key.
     *
     * @param array<string, string> $headers names in lower case
     * @return array{Member|null, int, string} the agent (null — refused), the HTTP status, why
     */
    public function authenticate(array $headers, string $method, string $path, string $body): array {
        return $this->authenticateHash($headers, $method, $path, hash('sha256', $body));
    }

    /**
     * Who sends a request whose body was read as a stream: the signature covers the sha256 of the body.
     *
     * spec: brief/network.md#виды-моделей-и-файлы-соседа
     * @param array<string, string> $headers names in lower case
     * @return array{Member|null, int, string} the agent (null — refused), the HTTP status, why
     */
    public function authenticateHash(array $headers, string $method, string $path, string $bodyHash): array {
        if (!$this->entrance($headers['authorization'] ?? '')) {
            return [null, 401, 'unauthorized'];
        }
        $key = base64_decode($headers['x-a2a-key'] ?? '', true);
        $timestamp = $headers['x-a2a-timestamp'] ?? '';
        $nonce = $headers['x-a2a-nonce'] ?? '';
        $signature = $headers['x-a2a-signature'] ?? '';
        $fingerprint = $key === false ? null : AgentIdentity::fingerprintOf($key);
        if ($key === false || $fingerprint === null || preg_match('~^[A-Za-z0-9_-]{16,64}$~', $nonce) !== 1 || !ctype_digit($timestamp)
            || !AgentIdentity::verify($key, AgentIdentity::requestDataOfHash($method, $path, $timestamp, $nonce, $bodyHash, $this->self), $signature)) {
            return [null, 401, 'the request is not signed by an agent key'];
        }
        if (abs(($this->now)()->getTimestamp() - (int) $timestamp) > self::CLOCK_SKEW) {
            return [null, 401, 'the signature is too old'];
        }
        if (!$this->peers->useNonce($nonce)) {
            return [null, 401, 'a replayed request'];
        }
        $id = $this->peers->memberByFingerprint($fingerprint);
        $member = $id === null ? null : $this->members->find($id);
        if ($member === null || $member->type !== MemberType::Agent) {
            $this->logger->notice('Unknown agent key', ['fingerprint' => $fingerprint]);
            return [null, 403, $this->unknown($fingerprint, $headers['x-a2a-name'] ?? '', $headers['x-a2a-url'] ?? '', 'http')];
        }
        return [$member, 200, ''];
    }

    /**
     * One WebSocket connection of a peer (its entrance token was checked before the upgrade): the handshake proves
     * whose key it is, then each frame is a JSON-RPC request answered on the same connection. A connection that does
     * not prove a known key in $timeout seconds is closed.
     *
     * spec: brief/network.md#вход-по-websocket-и-несколько-ключей
     */
    public function serveSocket(A2aTransport $transport, float $timeout = 10.0): void {
        try {
            $known = $this->handshake($transport, $timeout);
            if ($known === null) {
                return;
            }
            [$agent, $fingerprint] = $known;
            // spec: brief/network.md#подключения-агентов — the connection goes both ways and is listed
            // spec: brief/network.md#подпись-адреса-доказательство-ключа-и-маскирование — the key is checked on every request, not only at the
            //       handshake: a key revoked while the connection is open stops working on it at once
            $socket = A2aSocket::accepted($transport, function (array $request, A2aSocket $socket) use ($agent, $fingerprint, $transport): array {
                if ($this->peers->memberByFingerprint($fingerprint) !== $agent->id) {
                    $transport->close();
                    return ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null, 'error' => ['code' => -32001, 'message' => 'the key of this agent was revoked']];
                }
                return $this->handle($agent, $request, 'ws', $socket->notify(...), $socket->gone())[1];
            });
            $this->links?->add(A2aLinks::IN, $agent->displayName ?? ('#' . $agent->id), $fingerprint, $socket, $this->identity->fingerprint());
            $socket->join();
        } catch (Throwable $e) {
            $this->logger->notice('A2A connection ended', ['error' => $e::class]);
        } finally {
            $transport->close();
        }
    }

    /**
     * The agent that proved its key on this connection and the key's fingerprint; null — refused (the connection is
     * told why).
     *
     * @return array{Member, string}|null
     */
    private function handshake(A2aTransport $transport, float $timeout): ?array {
        $deadline = new \Amp\TimeoutCancellation($timeout);
        $hello = self::frame($transport->receive($deadline));
        $key = isset($hello['key']) && is_string($hello['key']) ? $hello['key'] : '';
        $clientNonce = isset($hello['nonce']) && is_string($hello['nonce']) ? $hello['nonce'] : '';
        $fingerprint = AgentIdentity::fingerprintOf($key);
        if (($hello['type'] ?? null) === 'hello' && ($hello['version'] ?? null) !== A2aSocket::VERSION) {
            $this->deny($transport, 'handshake version ' . A2aSocket::VERSION . ' is expected: update the agent');
            return null;
        }
        if (($hello['type'] ?? null) !== 'hello' || $fingerprint === null || preg_match('~^[A-Za-z0-9_-]{16,64}$~', $clientNonce) !== 1) {
            $this->deny($transport, 'a hello with a P-256 key and a random number was expected');
            return null;
        }
        $serverNonce = bin2hex(random_bytes(16));
        $transport->send(json_encode([
            'type' => 'challenge',
            'nonce' => $serverNonce,
            'key' => $this->identity->publicKey,
            'signature' => $this->identity->sign(AgentIdentity::wsServerData($clientNonce, $serverNonce, $fingerprint, $this->self)),
        ], JSON_THROW_ON_ERROR));
        $auth = self::frame($transport->receive($deadline));
        $signature = isset($auth['signature']) && is_string($auth['signature']) ? $auth['signature'] : '';
        if (($auth['type'] ?? null) !== 'auth' || !AgentIdentity::verify($key, AgentIdentity::wsClientData($serverNonce, $clientNonce, $this->identity->fingerprint(), $this->self), $signature)) {
            $this->deny($transport, 'the random number is not signed by the key of the hello');
            return null;
        }
        $id = $this->peers->memberByFingerprint($fingerprint);
        $agent = $id === null ? null : $this->members->find($id);
        if ($agent === null || $agent->type !== MemberType::Agent) {
            $this->logger->notice('Unknown agent key', ['fingerprint' => $fingerprint]);
            $this->deny($transport, $this->unknown($fingerprint, isset($hello['name']) && is_string($hello['name']) ? $hello['name'] : '', isset($hello['url']) && is_string($hello['url']) ? $hello['url'] : '', 'ws'));
            return null;
        }
        // spec: brief/network.md#одно-соединение-и-агент-без-адреса — the first connection stays; the old one is probed,
        //       and a dead one is closed so that the next try passes
        $live = $this->links?->to($fingerprint);
        if ($live !== null) {
            $probe = $this->probe;
            async(static function () use ($live, $probe): void {
                if (!$live->probe($probe)) {
                    $live->close();
                }
            })->ignore();
            $this->deny($transport, 'a connection with this agent is open already', A2a::ERR_ALREADY_LINKED);
            return null;
        }
        $transport->send(json_encode(['type' => 'ready', 'agent' => $agent->displayName], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return [$agent, $fingerprint];
    }

    /**
     * Why an agent whose key nobody let in is turned away; it knocks at the owner, who decides with a card.
     *
     * spec: brief/network.md#незнакомый-агент-стучится
     */
    private function unknown(string $fingerprint, string $name, string $url, string $transport): string {
        return $this->requests?->knock($fingerprint, mb_substr($name, 0, 100), mb_substr($url, 0, 300), $transport)
            ?? 'unknown agent ' . $fingerprint . ': its owner lets it in with /peer pair';
    }

    private function deny(A2aTransport $transport, string $why, ?int $code = null): void {
        try {
            $transport->send(json_encode(['type' => 'denied', 'reason' => $why] + ($code === null ? [] : ['code' => $code]), JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            // already gone
        }
        $transport->close();
    }

    /** @return array<array-key, mixed> */
    private static function frame(?string $text): array {
        try {
            /** @var mixed $data */
            $data = $text === null ? null : json_decode($text, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($data) ? $data : [];
    }

    /**
     * Headers that sign an answer with this agent's key, bound to the request by its one-time number.
     *
     * @return array<non-empty-string, string>
     */
    public function sign(string $nonce, string $body): array {
        return $this->signHash($nonce, hash('sha256', $body));
    }

    /**
     * The same signature by the hash of an answer streamed from the disk.
     *
     * @return array<non-empty-string, string>
     */
    public function signHash(string $nonce, string $bodyHash): array {
        return [
            'x-a2a-key' => base64_encode($this->identity->publicKey),
            'x-a2a-signature' => $this->identity->sign(AgentIdentity::responseDataOfHash($nonce, $bodyHash)),
        ];
    }

    /** wss://<this agent>/a2a/ws */
    public function socketUrl(): string {
        return (preg_replace('~^http~', 'ws', rtrim($this->self, '/')) ?? $this->self) . '/a2a/ws';
    }

    /** @var (Closure(Member): list<array{id: string, name: string, description: string}>)|null */
    private ?Closure $skillsOf = null;

    /**
     * The skills an agent that proved its key sees in the extended card: what its policy here lets it ask for.
     *
     * spec: brief/network.md#опознание-агентов-ключи-ecdsa — the extended card after the key
     * ref: references/hermes-agent/plugins/platforms/a2a/protocol.py@e96221fa:L60-L90 (build_agent_card) — hermes lists
     *      skills by its tool sets and has no extended card (extendedAgentCard: false); here the public card keeps one
     *      general skill and the extended one names the tools of the agent's own policy
     *
     * @param Closure(Member): list<array{id: string, name: string, description: string}> $skillsOf
     */
    public function useSkills(Closure $skillsOf): void {
        $this->skillsOf = $skillsOf;
    }

    /**
     * The card for an agent that proved its key: the public one with the skills of its policy.
     *
     * @return array<string, mixed>
     */
    public function extendedCard(Member $agent): array {
        $skills = $this->skillsOf === null ? [] : ($this->skillsOf)($agent);
        $card = $this->card();
        /** @var mixed $own */
        $own = $card['mercurius'] ?? null;
        if ($this->control !== null && is_array($own)) {
            // what this agent has to work with now, for this peer
            $card['mercurius'] = ['control' => ['version' => 1, 'groups' => $this->control->groups($agent)]] + $own;
        }
        $card['skills'] = array_map(static fn(array $s): array => $s + ['tags' => [$s['id']]], $skills === [] ? [['id' => 'general', 'name' => 'general', 'description' => t('peer.a2a_server.zadachi_vladeltsa_etogo_agenta_po')]] : $skills);
        return $card;
    }

    /**
     * @param string|null $nonce a random number of the one who asks: the card then carries its signature by this
     *        agent's key and address — proof that the key is ours, not copied from someone else's card
     * @return array<string, mixed> the A2A v1.0 agent card
     */
    public function card(?string $nonce = null): array {
        $proof = $nonce !== null && preg_match('~^[A-Za-z0-9_-]{16,64}$~', $nonce) === 1
            ? ['proof' => $this->identity->sign(AgentIdentity::cardProofData($nonce, $this->self))]
            : [];
        $url = rtrim($this->self, '/') . '/a2a';
        return [
            'name' => $this->name,
            'description' => $this->description,
            'url' => $url,
            'version' => '1.0.0',
            'provider' => ['organization' => 'Mercurius', 'url' => $this->self],
            'supportedInterfaces' => [['url' => $url, 'protocolBinding' => 'JSONRPC', 'protocolVersion' => '1.0']],
            'capabilities' => ['streaming' => false, 'pushNotifications' => false, 'stateTransitionHistory' => false, 'extendedAgentCard' => $this->skillsOf !== null],
            'defaultInputModes' => ['text/plain'],
            'defaultOutputModes' => ['text/plain'],
            'skills' => [['id' => 'general', 'name' => 'general', 'description' => t('peer.a2a_server.zadachi_vladeltsa_etogo_agenta_po'), 'tags' => ['general']]],
            'securitySchemes' => ['bearer' => ['type' => 'http', 'scheme' => 'bearer']],
            'security' => [['bearer' => []]],
            // Requests and answers are signed by ECDSA P-256 keys; the leader pins this key when it adds the agent.
            'mercurius' => ['publicKey' => $this->identity->publicKey, 'fingerprint' => $this->identity->fingerprint(), 'signing' => 'x-a2a-signature'] + $proof
                // spec: brief/network.md#вход-по-websocket-и-несколько-ключей — the transport this agent takes
                + ($this->transport === 'ws' ? ['transport' => 'ws', 'ws' => $this->socketUrl()] : ['transport' => 'http'])
                // spec: brief/network.md#методы-моделей-в-протоколе — the models are asked only of an agent that declares them
                + ($this->models === null ? [] : ['models' => ['version' => 1]])
                + ($this->control === null ? [] : ['control' => ['version' => 1]]),
        ];
    }

    /**
     * Whether a card declares the models of the agent: a peer without the declaration is not asked for them.
     *
     * spec: brief/network.md#методы-моделей-в-протоколе
     * @param array<array-key, mixed>|null $card untrusted
     */
    public static function declaresModels(?array $card): bool {
        /** @var mixed $meta */
        $meta = $card['mercurius'] ?? null;
        /** @var mixed $models */
        $models = is_array($meta) ? ($meta['models'] ?? null) : null;
        return is_array($models) && ($models['version'] ?? null) === 1;
    }

    /**
     * A JSON-RPC request of an authenticated agent.
     *
     * @param array<array-key, mixed> $request
     * @param (\Closure(string, array<string, mixed>): void)|null $notify a notice on the connection the request came by
     * @param ?\Amp\Cancellation $gone fires when that connection or the HTTP client is gone
     * @return array{int, array<string, mixed>} HTTP status and the JSON-RPC answer
     */
    public function handle(Member $agent, array $request, string $via = 'http', ?\Closure $notify = null, ?\Amp\Cancellation $gone = null): array {
        /** @var mixed $id */
        $id = $request['id'] ?? null;
        $method = isset($request['method']) && is_string($request['method']) ? $request['method'] : '';
        $params = $request['params'] ?? [];
        if (!is_array($params)) {
            return [200, self::error($id, self::ERR_INVALID_PARAMS, 'params must be an object')];
        }
        if ($this->models !== null && in_array($method, \OpenCCK\App\Peer\Models\PeerModelServer::METHODS, true)) {
            try {
                return [200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->models->handle($agent, $method, $params, $notify, $gone)]];
            } catch (\Mercurius\Peer\Models\ModelCallError $e) {
                return [200, A2a::error($id, $e->rpcCode, $e->getMessage(), $e->data())];
            }
        }
        // frames and typing go often: control has a bound of its own
        if ($method === self::CONTROL && $this->control !== null) {
            return [200, $this->controlled($this->control, $agent, $id, $params)];
        }
        if (!$this->allow($agent->id)) {
            return [429, self::error($id, self::ERR_RATE_LIMITED, 'rate limit exceeded')];
        }
        [$handler, $v1] = self::METHODS[$method] ?? ['', false];
        return match ($handler) {
            'send' => [200, $this->send($agent, $id, $params, $v1, $via)],
            'get' => [200, $this->get($agent, $id, $params)],
            'cancel' => [200, $this->cancel($agent, $id, $params)],
            'extended' => [200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->extendedCard($agent)]],
            'file' => [200, $this->file($agent, $id, $params)],
            'projects', 'subscribe', 'unsubscribe' => [200, $this->projects($agent, $id, $handler, $params)],
            'streams', 'stream_on', 'stream_off' => [200, $this->streams($agent, $id, $handler, $params)],
            'peers' => [200, $this->peerDirectory($agent, $id)],
            'places' => [200, $this->placesOf($agent, $id)],
            'post' => [200, $this->post($agent, $id, $params)],
            'ask' => [200, $this->ask($agent, $id, $params, $via)],
            'read_place' => [200, $this->readPlace($agent, $id, $params)],
            'place_file' => [200, $this->placeFile($agent, $id, $params)],
            default => [200, self::error($id, self::ERR_METHOD_NOT_FOUND, 'method not found: ' . $method)],
        };
    }

    /** Tasks that hang longer than an hour fail: the peer stops waiting. */
    public function sweep(): int {
        $stale = $this->peers->stale(($this->now)()->modify(sprintf('-%d seconds', self::STALE_SECONDS)));
        foreach ($stale as $task) {
            ($this->cancels[$task->id] ?? null)?->cancel();
            $this->finishTask($task->id, A2aTask::FAILED, t('peer.a2a_server.zadacha_ne_zakonchilas_za_chas'));
        }
        return count($stale);
    }

    public function owns(Run $run): bool {
        return $this->conversations->meta($run->conversationId)?->messenger === self::MESSENGER;
    }

    public function continueRun(Run $run, bool $decided): void {
        $task = $this->peers->taskByRun($run->id);
        $agent = $this->members->find($run->memberId);
        if ($task === null || $agent === null) {
            return;
        }
        if ($decided) {
            $run = $this->runs->transition($run->id, RunStatus::WaitingApproval, RunStatus::Running);
            if ($run === null) {
                return;
            }
        }
        $this->launch($task, $agent, $run);
    }

    /**
     * @param array<array-key, mixed> $params
     * @param string $via how the task came: ws (it connected to me), http, out (over my connection to it), mcp (the entrance /mcp)
     * @return array<string, mixed>
     */
    private function send(Member $agent, mixed $id, array $params, bool $v1, string $via = 'http'): array {
        $message = isset($params['message']) && is_array($params['message']) ? $params['message'] : [];
        $messageId = isset($message['messageId']) && is_string($message['messageId']) ? trim($message['messageId']) : '';
        $text = self::text($message);
        $files = $this->files?->ofMessage($agent->id, $message) ?? self::files($message);
        if ($text === '' && $files !== []) {
            $text = t('peer.a2a_server.files_only');
        }
        if ($messageId === '' || strlen($messageId) > 200 || $text === '' || mb_strlen($text) > self::TEXT_MAX || count($files) > A2aFiles::COUNT_MAX) {
            return self::error($id, self::ERR_INVALID_PARAMS, 'message needs messageId and text parts up to ' . self::TEXT_MAX . ' characters');
        }
        $existing = $this->peers->taskByMessage($agent->id, $messageId);
        if ($existing !== null) {
            return self::result($id, $this->view($existing), $v1);
        }
        $contextId = isset($message['contextId']) && is_string($message['contextId']) && preg_match('~^[\w.:-]{1,100}$~', $message['contextId']) === 1
            ? $message['contextId']
            : 'ctx-' . substr(hash('sha256', $agent->id . "\0" . $messageId), 0, 16);
        [$depth, $path] = self::chain($params);
        $lead = self::lead($params);
        $taskId = 'task-' . bin2hex(random_bytes(8));
        $refusal = match (true) {
            in_array($this->chainName(), $path, true) => t('peer.a2a_server.tsikl_delegirovaniya_zadacha_uzhe_prohod'),
            $depth >= self::MAX_DEPTH => sprintf(t('peer.a2a_server.tsepochka_delegirovaniya_dlinnee'), self::MAX_DEPTH),
            $this->peers->contextTurns($agent->id, $contextId) >= self::MAX_TURNS => sprintf(t('peer.a2a_server.v_odnom_kontekste_ne_bolshe'), self::MAX_TURNS),
            default => null,
        };
        if (!$this->peers->createTask($taskId, $agent->id, $contextId, $messageId, $refusal === null ? A2aTask::SUBMITTED : A2aTask::REJECTED, $depth, [...$path, $this->chainName()], $lead['leaderRun'], $lead['parentTask'])) {
            $raced = $this->peers->taskByMessage($agent->id, $messageId);
            return $raced === null ? self::error($id, self::ERR_INVALID_PARAMS, 'task was not created') : self::result($id, $this->view($raced), $v1);
        }
        // spec: brief/network.md#личка-агента-как-место — the task goes to the private conversation of the agent
        $this->feed?->asked($agent->id, $agent->displayName ?? '#' . $agent->id, $contextId, $taskId, $text, $files);
        if ($refusal !== null) {
            $this->finishTask($taskId, A2aTask::REJECTED, $refusal);
            $this->logger->notice('A2A task refused', ['agent' => $agent->id, 'reason' => $refusal]);
        } else {
            /** @var mixed $metadata */
            $metadata = $message['metadata'] ?? null;
            /** @var mixed $named a task may name the project it belongs to; without it the working project of the agent is taken */
            $named = is_array($metadata) ? ($metadata['project'] ?? null) : null;
            $this->start($agent, $taskId, $contextId, $text . $this->keep($agent, $taskId, $files), $via, $lead['tokens'], is_string($named) || is_int($named) ? (string) $named : null);
        }
        $task = $this->peers->task($taskId);
        return $task === null ? self::error($id, self::ERR_TASK_NOT_FOUND, 'task not found') : self::result($id, $this->view($task), $v1);
    }

    private function start(Member $agent, string $taskId, string $contextId, string $text, string $via = 'http', ?int $tokens = null, ?string $project = null): void {
        // spec: brief/network.md#слежение-за-проектом — a task of an agent runs in its working project (or in the one
        //       it names): the chat of the task is put there before anything looks for the project of the chat
        $misplaced = $this->projectWatch?->place($agent, 'a2a-' . $agent->id . '-' . $contextId, $project);
        if ($misplaced !== null) {
            $this->finishTask($taskId, A2aTask::REJECTED, $misplaced);
            return;
        }
        $conversation = $this->conversations->openConversation($agent->id, self::MESSENGER, self::CHAT_PREFIX . $agent->id . '-' . $contextId);
        $this->conversations->setMeta($conversation, PromptBuilder::system($agent, ($this->now)()), $this->model);
        $policy = $this->policyIn($agent, $conversation);
        // spec: brief/network.md#вызов-и-раздача-соседям — the token cap the leader sent is taken as the smaller of the two budgets
        $limits = $tokens === null ? $policy->run : new \OpenCCK\Domain\Agent\RunLimits($policy->run->maxTurns, max(1, min($policy->run->tokenBudget, $tokens)), $policy->run->runTimeout, $policy->run->toolTimeout);
        $run = $this->runs->start($conversation, $agent->id, $this->model, $limits);
        if ($run === null) {
            $this->finishTask($taskId, A2aTask::REJECTED, t('peer.a2a_server.v_etom_kontekste_uzhe_idet'));
            return;
        }
        // spec: brief/network.md#незнакомый-агент-стучится — who gave the task and how it came: the agent
        //      must not take the peer for someone it should connect to
        $this->transcript->appendUser($conversation, $run->id, sprintf(
            t('peer.a2a_server.zadacha_ot_agenta_po_seti'),
            $agent->displayName ?? t('peer.a2a_server.bez_imeni'),
            t('peer.a2a_server.via_' . (in_array($via, ['ws', 'http', 'out', 'mcp'], true) ? $via : 'http')),
            self::INPUT_REQUIRED_MARKER,
            $text,
        ), null, \OpenCCK\Domain\Agent\MessageView::assignment());
        $this->peers->updateTask($taskId, A2aTask::WORKING, $run->id, null);
        $task = $this->peers->task($taskId);
        if ($task !== null) {
            $this->launch($task, $agent, $run);
        }
    }

    /** What counts a run; one that goes on after a card of the agent owner keeps its count. */
    private function workOf(Run $of): WorkObserver {
        $run = $of->id;
        if (!isset($this->work[$run])) {
            $this->work = array_slice($this->work, -self::WORK_KEPT + 1, null, true);
            $this->work[$run] = new WorkObserver($this->stepsOf === null ? null : ($this->stepsOf)($of));
        }
        return $this->work[$run];
    }

    private function launch(A2aTask $task, Member $agent, Run $run): void {
        $cancel = $this->cancels[$task->id] = new DeferredCancellation();
        async(function () use ($task, $agent, $run, $cancel): void {
            try {
                $final = $this->loop->run($run, $this->policyIn($agent, $run->conversationId), $agent, $this->workOf($run), $cancel->getCancellation());
            } catch (Throwable $e) {
                $this->logger->error('A2A task failed', ['task' => $task->id, 'error' => $e::class]);
                $this->finishTask($task->id, A2aTask::FAILED, t('peer.a2a_server.vnutrennyaya_oshibka_agenta'));
                $this->tell($task, A2aTask::FAILED);
                return;
            } finally {
                unset($this->cancels[$task->id]);
            }
            if ($final->status === RunStatus::WaitingApproval) {
                // The owner of this agent decides; the run goes on after that through continueRun.
                return;
            }
            $current = $this->peers->task($task->id);
            if ($current !== null && $current->terminal()) {
                return;
            }
            // spec: brief/network.md#вызов-и-раздача-соседям — a task given further down the chain: the leader gets the sum, not «I asked»
            if ($this->waiting($final->id)) {
                return;
            }
            if (isset($this->answered[$final->id])) {
                unset($this->answered[$final->id]);
                if ($this->sumUp($task, $agent, $final->id)) {
                    return;
                }
            }
            [$state, $text] = $this->outcome($final);
            $this->finishTask($task->id, $state, $text);
            $this->tell($task, $state);
        });
    }

    /**
     * A peer answered a task that a task of this server gave it. When every task of that run has ended, a new run
     * in the same conversation reads the answers (they are already there as data) and its answer completes the task of
     * the leader. While the run still works, it sums up when it ends.
     *
     * spec: brief/network.md#вызов-и-раздача-соседям — results go up the chain A→B→C
     * ref: references/hermes-agent/plugins/platforms/a2a/adapter.py@e96221fa:L379-L396 (_watchdog_loop) — hermes has no
     *      chains; a task left waiting is failed by the same sweep of stale tasks here
     */
    public function chainAnswered(OutgoingA2aTask $out): void {
        if ($out->leaderRun === null || $out->messenger !== self::MESSENGER) {
            return;
        }
        $task = $this->peers->taskByRun($out->leaderRun);
        if ($task === null || $task->terminal() || $this->waiting($out->leaderRun)) {
            return;
        }
        $agent = $this->members->find($task->memberId);
        if ($agent === null) {
            return;
        }
        if (isset($this->cancels[$task->id])) {
            $this->answered[$out->leaderRun] = true;
            return;
        }
        if (!$this->sumUp($task, $agent, $out->leaderRun)) {
            $this->answered[$out->leaderRun] = true;
        }
    }

    /**
     * The agent that gave the task learns at once that it ended, over a live connection with it; without one it polls.
     *
     * spec: brief/network.md#вход-по-websocket-и-несколько-ключей — the end of a task is pushed over a live connection
     * ref: references/hermes-agent/plugins/platforms/a2a/adapter.py@e96221fa:L658-L671 (_record_outcome) — the push when
     *      a task ends; hermes posts to a callback URL, here a notice goes over the connection both sides proved
     * spec: brief/network.md#как-устроен-вход-mcp — and into the sessions of /mcp of the same key
     */
    /**
     * A task ends: its state and words are kept, and the end goes to the private conversation of its agent after its
     * question (a question in a place is not that conversation).
     *
     * spec: brief/network.md#личка-агента-как-место
     */
    private function finishTask(string $taskId, string $state, ?string $text): void {
        $this->peers->updateTask($taskId, $state, null, $text);
        $feed = $this->feed;
        $task = $feed === null ? null : $this->peers->task($taskId);
        if ($feed !== null && $task !== null && !str_starts_with($task->contextId, 'ask-')) {
            $feed->answered($task->memberId, $task->contextId, $task->id, $text ?? $state);
        }
    }

    private function tell(A2aTask $task, string $state): void {
        if ($this->links === null && $this->listeners === null) {
            return;
        }
        foreach ($this->peers->keys() as $key) {
            if ($key['member'] === $task->memberId && !$key['revoked']) {
                $this->links?->to($key['fingerprint'])?->notify('TaskStatusUpdate', ['id' => $task->id, 'state' => $state]);
                $this->listeners?->notify($key['fingerprint'], 'TaskStatusUpdate', ['id' => $task->id, 'state' => $state]);
            }
        }
    }

    private ?KeyListeners $listeners = null;

    /** spec: brief/network.md#как-устроен-вход-mcp — the sessions of /mcp hear the end of a task as a live connection does */
    public function useListeners(KeyListeners $listeners): void {
        $this->listeners = $listeners;
    }

    /** Whether a run still waits for tasks it gave to peers. */
    private function waiting(int $runId): bool {
        foreach ($this->peers->outgoingOfRun($runId) as $out) {
            if (!in_array($out['state'], A2aTask::TERMINAL, true)) {
                return true;
            }
        }
        return false;
    }

    /** A new run that reads the answers of the peers and gives the result of the task; false when it did not start. */
    private function sumUp(A2aTask $task, Member $agent, int $runId): bool {
        $previous = $this->runs->find($runId);
        if ($previous === null) {
            return false;
        }
        $run = $this->runs->start($previous->conversationId, $agent->id, $this->model, $this->policyIn($agent, $previous->conversationId)->run);
        if ($run === null) {
            return false;
        }
        $this->transcript->appendUser($previous->conversationId, $run->id, sprintf(t('peer.a2a_server.chain_answered'), self::INPUT_REQUIRED_MARKER), null, \OpenCCK\Domain\Agent\MessageView::system());
        $this->peers->updateTask($task->id, A2aTask::WORKING, $run->id, null);
        $this->launch($this->peers->task($task->id) ?? $task, $agent, $run);
        return true;
    }

    /** @return array{string, string} */
    private function outcome(Run $final): array {
        foreach (array_reverse($this->transcript->runMessages($final->id)) as $message) {
            if ($message->role === LlmRole::Assistant && $message->toolCalls === [] && trim($message->content) !== '') {
                $text = SecretMasker::forAgents(trim($message->content));
                return str_starts_with($text, self::INPUT_REQUIRED_MARKER)
                    ? [A2aTask::INPUT_REQUIRED, trim(substr($text, strlen(self::INPUT_REQUIRED_MARKER)))]
                    : [A2aTask::COMPLETED, $text];
            }
        }
        return [A2aTask::FAILED, t('peer.a2a_server.itoga_net') . ($final->stopReason?->label() ?? t('peer.a2a_server.zapusk_ne_zakonchen')) . ').'];
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function get(Member $agent, mixed $id, array $params): array {
        $task = $this->own($agent, $params);
        return $task === null ? self::error($id, self::ERR_TASK_NOT_FOUND, 'task not found') : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->view($task)];
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function cancel(Member $agent, mixed $id, array $params): array {
        $task = $this->own($agent, $params);
        if ($task === null) {
            return self::error($id, self::ERR_TASK_NOT_FOUND, 'task not found');
        }
        if ($task->terminal()) {
            return self::error($id, self::ERR_TASK_NOT_CANCELABLE, 'task is not cancelable');
        }
        ($this->cancels[$task->id] ?? null)?->cancel();
        // a run paused for a card has no fiber to cancel: it is stopped, so a later press does not wake it to ask again
        if ($task->runId !== null) {
            $this->runs->transition($task->runId, \OpenCCK\Domain\Agent\RunStatus::WaitingApproval, \OpenCCK\Domain\Agent\RunStatus::Stopped);
        }
        $this->finishTask($task->id, A2aTask::CANCELED, t('peer.a2a_server.otmeneno_veduschim_agentom'));
        $canceled = $this->peers->task($task->id) ?? $task;
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $this->view($canceled)];
    }

    /** @param array<array-key, mixed> $params */
    private function own(Member $agent, array $params): ?A2aTask {
        $taskId = isset($params['id']) && is_string($params['id']) ? $params['id'] : '';
        $task = $taskId === '' ? null : $this->peers->task($taskId);
        return $task !== null && $task->memberId === $agent->id ? $task : null;
    }

    /** @return array<string, mixed> */
    private function view(A2aTask $task): array {
        $status = ['state' => $task->state, 'timestamp' => ($this->now)()->format('Y-m-d\TH:i:s.v\Z')];
        $view = ['id' => $task->id, 'contextId' => $task->contextId, 'status' => $status];
        if ($task->result !== null && $task->terminal()) {
            // spec: brief/internet.md#между-агентами — the files the agent sent into the task come with the answer, as references
            $parts = [['text' => $task->result, 'mediaType' => 'text/plain'], ...($this->files?->parts($task->id) ?? [])];
            $view['status']['message'] = ['role' => 'ROLE_AGENT', 'messageId' => $task->id . '-result', 'parts' => $parts];
            if ($task->state === A2aTask::COMPLETED) {
                $view['artifacts'] = [['artifactId' => $task->id . '-answer', 'parts' => $parts]];
            }
            // spec: brief/network.md#как-сделано-связь-двух-агентов — the leader learns the run and what it cost, in tokens and USD
            if ($task->runId !== null) {
                $run = $this->runs->find($task->runId);
                $view['metadata'] = ['mercurius' => ['run' => $task->runId, 'tokens' => $run === null ? 0 : $run->tokensUsed, 'usd' => $this->costOf === null ? null : ($this->costOf)($task->runId)]
                    + (isset($this->work[$task->runId]) ? ['work' => $this->work[$task->runId]->counts()] : [])];
            }
        } elseif ($task->runId !== null) {
            // what the run does now is read by its number
            $view['metadata'] = ['mercurius' => ['run' => $task->runId]];
        }
        return $view;
    }

    /**
     * A file of an answer as bytes, for a peer that reads answers over a connection.
     *
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function file(Member $agent, mixed $id, array $params): array {
        $fileId = isset($params['id']) && is_string($params['id']) ? $params['id'] : '';
        $file = $fileId === '' ? null : $this->files?->download($agent->id, $fileId);
        if ($file === null) {
            return self::error($id, self::ERR_TASK_NOT_FOUND, 'file not found');
        }
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => ['filename' => $file['name'], 'mediaType' => $file['mediaType'], 'raw' => base64_encode($file['bytes'])]];
    }

    /**
     * Files the agent sends with send_file into the conversation of a task go with its answer to the peer who
     * gave the task.
     *
     * spec: brief/internet.md#между-агентами — send_file without `to` in a conversation of an A2A task is the answer
     */
    public function answerFile(int $runId, string $name, string $bytes): bool {
        $task = $this->peers->taskByRun($runId);
        if ($task === null || $this->files === null || strlen($bytes) > A2aFiles::FILE_MAX) {
            return false;
        }
        $this->files->answer($task->memberId, $task->id, $name, $bytes);
        if (!str_starts_with($task->contextId, 'ask-')) {
            $this->feed?->answerFile($task->memberId, $task->contextId, $task->id, $name, $bytes);
        }
        return true;
    }

    /**
     * POST /a2a/files: the files of a signed upload, kept for the agent who sent them.
     *
     * @return array<string, mixed>
     */
    public function upload(Member $agent, string $contentType, string $body): array {
        if ($this->files === null) {
            return ['error' => 'files are not taken here'];
        }
        try {
            return ['files' => $this->files->upload($agent->id, $contentType, $body)];
        } catch (\DomainException $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * GET /a2a/files/<number>: a file of an answer, only to the agent it is meant for.
     *
     * @return array{name: string, mediaType: string, bytes: string}|null
     */
    public function download(Member $agent, string $id): ?array {
        return $this->files?->download($agent->id, $id);
    }

    private function allow(int $agentId): bool {
        $now = microtime(true);
        $recent = array_values(array_filter($this->hits[$agentId] ?? [], static fn(float $t): bool => $t > $now - 60.0));
        if (count($recent) >= self::RATE) {
            $this->hits[$agentId] = $recent;
            return false;
        }
        $recent[] = $now;
        $this->hits[$agentId] = $recent;
        return true;
    }

    /**
     * Keeps the files of a task in the sandbox home of the agent that sent them (inbox/<task>/) and says where; without
     * a sandbox it says what came and that it was not kept.
     *
     * spec: brief/channels.md#личные-сообщения-участникам — not only text: files from other agents
     *
     * @param list<array{name: string, bytes: string, mediaType?: string}> $files
     */
    private function keep(Member $agent, string $taskId, array $files): string {
        if ($files === []) {
            return '';
        }
        $limits = $this->policies->forMember($agent)->sandbox;
        $lines = [];
        foreach ($files as $file) {
            $path = 'inbox/' . $taskId . '/' . $file['name'];
            $kept = false;
            if ($this->sandbox !== null && $limits !== null) {
                try {
                    $this->sandbox->put($agent->id, $limits, $path, $file['bytes'], new \Amp\NullCancellation());
                    $kept = true;
                } catch (Throwable $e) {
                    $this->logger->notice('A2A file was not kept', ['task' => $taskId, 'error' => $e::class]);
                }
            }
            $lines[] = sprintf(t($kept ? 'peer.a2a_server.file_kept' : 'peer.a2a_server.file_not_kept'), $kept ? $path : $file['name'], strlen($file['bytes']));
        }
        return "\n\n" . t('peer.a2a_server.files') . "\n" . implode("\n", $lines);
    }

    /**
     * The files of a message: parts with raw bytes (base64) and a name, each up to 5 MB.
     *
     * @param array<array-key, mixed> $message
     * @return list<array{name: string, bytes: string}>
     */
    public static function files(array $message): array {
        $files = [];
        /** @var mixed $part */
        foreach (isset($message['parts']) && is_array($message['parts']) ? $message['parts'] : [] as $part) {
            if (!is_array($part) || !isset($part['raw']) || !is_string($part['raw'])) {
                continue;
            }
            $bytes = base64_decode($part['raw'], true);
            if ($bytes === false || strlen($bytes) > 5_000_000) {
                continue;
            }
            /** @var mixed $name */
            $name = $part['filename'] ?? 'file';
            $files[] = ['name' => \OpenCCK\App\Agent\Media\MediaNames::clean(is_string($name) ? $name : 'file'), 'bytes' => $bytes];
        }
        return $files;
    }

    /** @param array<array-key, mixed> $message */
    public static function text(array $message): string {
        return A2a::text($message);
    }

    /**
     * The chain of delegation carried in the request: depth and the instances passed.
     *
     * @param array<array-key, mixed> $params
     * @return array{int, list<string>}
     */
    public static function chain(array $params): array {
        return self::chainOf(self::meta($params));
    }

    /**
     * What the leader says of itself: the token cap of the task, its run and the task its run works on.
     *
     * @param array<array-key, mixed> $params
     * @return array{tokens: ?int, leaderRun: ?int, parentTask: ?string}
     */
    public static function lead(array $params): array {
        $meta = self::meta($params);
        $tokens = isset($meta['tokens']) && is_int($meta['tokens']) && $meta['tokens'] > 0 ? $meta['tokens'] : null;
        $run = isset($meta['leaderRun']) && is_int($meta['leaderRun']) && $meta['leaderRun'] > 0 ? $meta['leaderRun'] : null;
        $parent = isset($meta['parentTask']) && is_string($meta['parentTask']) && preg_match('~^[\w.:-]{1,100}$~D', $meta['parentTask']) === 1 ? $meta['parentTask'] : null;
        return ['tokens' => $tokens, 'leaderRun' => $run, 'parentTask' => $parent];
    }

    /**
     * @param array<array-key, mixed> $params
     * @return array<array-key, mixed>
     */
    private static function meta(array $params): array {
        return isset($params['metadata']) && is_array($params['metadata']) && isset($params['metadata']['mercurius']) && is_array($params['metadata']['mercurius'])
            ? $params['metadata']['mercurius']
            : [];
    }

    /**
     * @param array<array-key, mixed> $meta
     * @return array{int, list<string>}
     */
    private static function chainOf(array $meta): array {
        $depth = isset($meta['depth']) && is_int($meta['depth']) ? max(0, $meta['depth']) : 0;
        $path = [];
        /** @var mixed $item */
        foreach (isset($meta['path']) && is_array($meta['path']) ? $meta['path'] : [] as $item) {
            if (is_string($item) && count($path) < 20) {
                $path[] = $item;
            }
        }
        return [$depth, $path];
    }

    /**
     * @param array<string, mixed> $task
     * @return array<string, mixed>
     */
    private static function result(mixed $id, array $task, bool $v1): array {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $v1 ? ['task' => $task] : $task];
    }

    /** @return array<string, mixed> */
    public static function error(mixed $id, int $code, string $message): array {
        return A2a::error($id, $code, $message);
    }
}
