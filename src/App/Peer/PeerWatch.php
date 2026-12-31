<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use Closure;
use Mercurius\Messenger\Websocket\Connection;
use OpenCCK\Domain\Entity\Member;

/**
 * What changes here reaches a peer that uses `Control`, as it reaches a device of the client app: the notification
 * `ControlEvent {event, params}` over its live connection and into the events of its sessions of MCP. Its own chat —
 * the confirmation cards it decides — goes at once; tabs, daemons, subagents, jobs and the turns of chats go for the
 * contexts it subscribed to. The rights are asked again at each event, so a lost access or a revoked key ends them.
 *
 * The subscription lives in memory: after a restart of this agent a peer subscribes again.
 *
 * spec: brief/network.md#управление-по-a2a
 * ref: references/hermes-agent/plugins/platforms/a2a/adapter.py@e96221fa:L658-L671 — hermes tells a peer only the end of
 *      its task
 */
final class PeerWatch {
    public const METHOD = \Mercurius\Peer\A2a::CONTROL_EVENT;
    public const CONTEXTS_MAX = 50;
    /** frames nobody acts on: pieces of a text being written and signs of typing; the whole text comes after them */
    private const SKIPPED = ['stream', 'typing', 'ack'];
    /** events of the look of the app */
    private const LOOK = ['layout.changed', 'windows.changed', 'sidebar.changed'];

    /** @var array<int, array{chat: int, protocol: int}> what is attached for each peer */
    private array $open = [];
    /** @var array<int, array<string, true>> the contexts each peer listens to */
    private array $contexts = [];

    /**
     * @param Closure(int, string, array<string, mixed>): bool $push a notification to a peer; false — nobody hears it
     * @param Closure(Member, string): bool $sees whether a member sees a context
     * @param Closure(string): ?string $contextOf the context of a chat
     * @param Closure(int, Connection): int $listenChat hears the frames of the member's chats
     * @param Closure(int, Closure(string, mixed): bool): int $listenProtocol hears the events of the protocol
     * @param Closure(int, int, int): void $forget the member, the key of the chats and the key of the protocol
     * @param Closure(Member): void $bind gives the member its account of the app, so cards find it
     */
    public function __construct(
        private readonly Closure $push,
        private readonly Closure $sees,
        private readonly Closure $contextOf,
        private readonly Closure $listenChat,
        private readonly Closure $listenProtocol,
        private readonly Closure $forget,
        private readonly Closure $bind,
    ) {}

    /** A peer called a method: from now on it hears its own chat. */
    public function met(Member $agent): void {
        if (isset($this->open[$agent->id])) {
            return;
        }
        ($this->bind)($agent);
        $id = $agent->id;
        $protocol = ($this->listenProtocol)($id, fn(string $event, mixed $params): bool => $this->changed($id, $event, $params));
        $this->open[$id] = ['chat' => 0, 'protocol' => $protocol];
        $chat = ($this->listenChat)($id, new class(fn(string $frame): bool => $this->framed($id, $frame)) implements Connection {
            /** @param Closure(string): bool $heard */
            public function __construct(private readonly Closure $heard) {}

            public function send(string $frame): bool {
                return ($this->heard)($frame);
            }
        });
        // what waited for the peer is sent while it is attached: it may be gone already
        isset($this->open[$id]) ? $this->open[$id]['chat'] = $chat : ($this->forget)($id, $chat, $protocol);
    }

    /**
     * Listens to these contexts, `project:<n>`, `member:<n>` or `global`; the ones named before are forgotten.
     *
     * @param array<array-key, mixed> $contexts
     * @return list<string> what it listens to
     * @throws PeerControlRefused
     */
    public function subscribe(Member $agent, array $contexts): array {
        $wanted = [];
        /** @var mixed $context */
        foreach ($contexts as $context) {
            if (!is_string($context) || preg_match('/^(member:\d{1,10}|project:\d{1,10}|global)$/D', $context) !== 1 || !($this->sees)($agent, $context)) {
                throw new PeerControlRefused(-32004, 'not_found');
            }
            $wanted[$context] = true;
        }
        if (count($wanted) > self::CONTEXTS_MAX) {
            throw new PeerControlRefused(PeerControl::ERR_PARAMS, 'at most ' . self::CONTEXTS_MAX . ' contexts');
        }
        $this->contexts[$agent->id] = $wanted;
        return array_keys($wanted);
    }

    /** A key of the peer was taken back or it left: nothing more goes to it. */
    public function forget(int $agentId): void {
        unset($this->contexts[$agentId]);
        $this->close($agentId);
    }

    /** An event of the protocol; a member no longer there or not subscribed hears nothing. */
    private function changed(int $agentId, string $event, mixed $params): bool {
        $given = $params instanceof \stdClass ? get_object_vars($params) : (is_array($params) ? $params : []);
        if (in_array($event, self::LOOK, true) || !$this->listens($agentId, $given)) {
            return true;
        }
        return $this->tell($agentId, $event, $given);
    }

    /** @param array<array-key, mixed> $params */
    private function listens(int $agentId, array $params): bool {
        $contexts = $this->contexts[$agentId] ?? [];
        /** @var mixed $context */
        $context = $params['context'] ?? null;
        if (is_string($context)) {
            return isset($contexts[$context]);
        }
        /** @var mixed $project */
        $project = $params['project'] ?? null;
        return is_int($project) ? isset($contexts['project:' . $project]) : $contexts !== [];
    }

    private function framed(int $agentId, string $frame): bool {
        /** @var mixed $data */
        $data = json_decode($frame, true, 64);
        if (!is_array($data) || !is_string($data['type'] ?? null) || in_array($data['type'], self::SKIPPED, true)) {
            return true;
        }
        /** @var mixed $given */
        $given = $data['chat'] ?? null;
        $chat = is_string($given) ? $given : '';
        if ($chat !== 'ws:p' . $agentId) {
            $context = ($this->contextOf)($chat);
            if ($context === null || !isset($this->contexts[$agentId][$context])) {
                return true;
            }
            $data['context'] = $context;
        }
        // a file goes by files.get, not inside an event
        unset($data['content_base64']);
        return $this->tell($agentId, 'chat.event', $data);
    }

    /** @param array<array-key, mixed> $params */
    private function tell(int $agentId, string $event, array $params): bool {
        if (($this->push)($agentId, self::METHOD, ['event' => $event, 'params' => PeerControl::masked($params)])) {
            return true;
        }
        $this->close($agentId);
        return false;
    }

    private function close(int $agentId): void {
        $open = $this->open[$agentId] ?? null;
        unset($this->open[$agentId]);
        if ($open !== null) {
            ($this->forget)($agentId, $open['chat'], $open['protocol']);
        }
    }
}
