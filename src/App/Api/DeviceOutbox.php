<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Mercurius\Device\Session;
use OpenCCK\Domain\Machine\Machine;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Revolt\EventLoop;

/**
 * What the server sends a device of the client app: chat events (`chat.event {chat, seq, type, payload}`) and other
 * notifications. Deltas of a stream are joined and sent at most once in 33 ms: the joined delta carries the text of
 * all of them and the number of the last, so the client counts what it has seen by it. Any other event of the chat —
 * a step, a state, the end — pushes the pending delta out before itself, and a delta of another stream of the chat
 * pushes out the one before it; any other notification pushes out everything. A device that does not read is not
 * waited for: past the bound in bytes (the queue of the session and the pending deltas together) the session closes,
 * and the client comes back with `chat.since`.
 *
 * spec: brief/client-app.md#досылка-и-квитанции
 * ref: references/hermes-agent/tui_gateway/ws.py@e96221f:L125-L131 (_STREAMING_EVENT_TYPES, _TOKEN_COALESCE_S) —
 *      deltas buffered on a timer of 33 ms and flushed ahead of any other event; here per chat, and the timer is a
 *      Revolt delay instead of a thread
 */
final class DeviceOutbox {
    /** the notification of a chat event: `chat.event`, beside `chat.frame` of the WebSocket API frames */
    public const EVENT = Machine::TYPE_CHAT . '.event';
    /** a joined delta is sent once it holds this many bytes, so it never nears the limit of a text of the protocol */
    private const JOIN_MAX = 262_144;

    /** @var array<string, array{chat: string, seq: int, type: string, payload: array{stream: string, text: string, from?: int}}> a pending delta by chat;
     *      a joined one names its first number in `from`, so the client drops exactly what a replay already gave */
    private array $pending = [];
    private int $pendingBytes = 0;
    private ?string $timer = null;
    private bool $closed = false;

    public function __construct(
        private readonly Session $session,
        private readonly int $maxBytes = 4_194_304,
        private readonly float $deltaSeconds = 0.033,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    /**
     * A chat event; false when the device is gone or was closed for not reading.
     *
     * @param array<string, mixed> $event
     */
    public function send(array $event): bool {
        if ($this->closed || $this->session->isClosed()) {
            return false;
        }
        /** @var mixed $chat */
        $chat = $event['chat'] ?? null;
        $chat = is_string($chat) ? $chat : '';
        $delta = self::delta($event);
        if ($delta === null) {
            return $this->flush($chat) && $this->push(self::EVENT, $event);
        }
        $pending = $this->pending[$chat] ?? null;
        if ($pending !== null && $pending['payload']['stream'] === $delta['payload']['stream'] && strlen($pending['payload']['text']) < self::JOIN_MAX) {
            $this->pending[$chat]['payload']['from'] ??= $pending['seq'];
            $this->pending[$chat]['payload']['text'] .= $delta['payload']['text'];
            $this->pending[$chat]['seq'] = $delta['seq'];
        } else {
            if (!$this->flush($chat)) {
                return false;
            }
            $this->pending[$chat] = $delta;
        }
        $this->pendingBytes += strlen($delta['payload']['text']);
        if ($this->session->backlog() + $this->pendingBytes > $this->maxBytes) {
            return $this->overflow();
        }
        $this->timer ??= EventLoop::delay($this->deltaSeconds, $this->tick(...));
        return true;
    }

    /** A notification other than a chat event (`chats.changed`): everything pending goes before it. */
    public function notify(string $method, mixed $params): bool {
        if ($this->closed || $this->session->isClosed()) {
            return false;
        }
        foreach (array_keys($this->pending) as $chat) {
            if (!$this->flush($chat)) {
                return false;
            }
        }
        return $this->push($method, $params);
    }

    /** The device left: pending deltas are dropped, nothing more is sent. */
    public function close(): void {
        $this->closed = true;
        $this->pending = [];
        $this->pendingBytes = 0;
        if ($this->timer !== null) {
            EventLoop::cancel($this->timer);
            $this->timer = null;
        }
    }

    private function tick(): void {
        $this->timer = null;
        foreach (array_keys($this->pending) as $chat) {
            if (!$this->flush($chat)) {
                return;
            }
        }
    }

    /** Sends the pending delta of a chat, if any. */
    private function flush(string $chat): bool {
        $pending = $this->pending[$chat] ?? null;
        if ($pending === null) {
            return true;
        }
        unset($this->pending[$chat]);
        $this->pendingBytes = max(0, $this->pendingBytes - strlen($pending['payload']['text']));
        return $this->push(self::EVENT, $pending);
    }

    private function push(string $method, mixed $params): bool {
        if ($this->closed) {
            return false;
        }
        try {
            $bytes = strlen(json_encode($params, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) + 64;
            if ($this->session->backlog() + $this->pendingBytes + $bytes > $this->maxBytes) {
                return $this->overflow();
            }
            $this->session->notify($method, $params);
            return true;
        } catch (\JsonException) {
            $this->logger->warning('App event not encoded', ['method' => $method]);
            return true;
        } catch (\Throwable) {
            // the session is closed, or its queue of messages is full and it closed itself
            $this->close();
            return false;
        }
    }

    private function overflow(): bool {
        $this->logger->notice('Device of the client app closed: it does not read', ['bytes' => $this->session->backlog() + $this->pendingBytes]);
        $this->close();
        $this->session->close();
        return false;
    }

    /**
     * @param array<string, mixed> $event
     * @return array{chat: string, seq: int, type: string, payload: array{stream: string, text: string}}|null
     */
    private static function delta(array $event): ?array {
        /** @var mixed $chat */
        $chat = $event['chat'] ?? null;
        /** @var mixed $seq */
        $seq = $event['seq'] ?? null;
        /** @var mixed $payload */
        $payload = $event['payload'] ?? null;
        /** @var mixed $stream */
        $stream = is_array($payload) ? ($payload['stream'] ?? null) : null;
        /** @var mixed $text */
        $text = is_array($payload) ? ($payload['text'] ?? null) : null;
        if (($event['type'] ?? null) !== 'stream.delta' || !is_string($chat) || !is_int($seq) || !is_string($stream) || !is_string($text)) {
            return null;
        }
        return ['chat' => $chat, 'seq' => $seq, 'type' => 'stream.delta', 'payload' => ['stream' => $stream, 'text' => $text]];
    }
}
