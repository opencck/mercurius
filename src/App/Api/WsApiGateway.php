<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use InvalidArgumentException;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Websocket\DuplicateMessage;
use Mercurius\Messenger\Websocket\Connection;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\Domain\Entity\Member;

/**
 * The WebSocket API — the entrance for clients without a messenger — between a connection and the agent: a member who
 * came with a key gets their own private chat (`ws:p<id>`) and an account in the messenger, so the agent sees the same
 * member with the same rights as in Telegram; their frames go to the same queues as messages and presses of Telegram.
 *
 * spec: brief/operations.md#второй-мессенджер-websocket-api
 */
final class WsApiGateway {
    /**
     * @param Closure(IncomingMessage): mixed $messages
     * @param Closure(IncomingCallback): mixed $presses
     */
    /** @var array<int, WsApiSession> open connections by their number */
    private array $sessions = [];
    private int $next = 1;

    public function __construct(
        private readonly WebsocketMessenger $messenger,
        public readonly WsApiKeys $keys,
        private readonly Closure $messages,
        private readonly Closure $presses,
        /** @var (Closure(Member, string): ?list<array<string, mixed>>)|null the lists a client may ask for (projects, chats) */
        private readonly ?Closure $lists = null,
    ) {
        $keys->onRevoke($this->closeKey(...));
    }

    /**
     * @param int $apiKey the number of the key the connection came with: a revoke of that key closes it
     * @param (Closure(): void)|null $close closes the connection
     */
    public function open(Member $member, Connection $connection, int $apiKey = 0, ?Closure $close = null): WsApiSession {
        $userId = 'p' . $member->id;
        $this->keys->members()->bindMessengerAccount($member->id, WebsocketMessenger::NAME, $userId);
        $chatId = WebsocketMessenger::PREFIX . $userId;
        $session = new WsApiSession($member, $chatId, $userId, $this->messenger->attach($chatId, $connection), $connection, $apiKey, $close);
        $this->sessions[$this->next++] = $session;
        return $session;
    }

    /** One frame of the client; a frame that is not a message or a press gets an error frame back. */
    public function frame(WsApiSession $session, string $frame): void {
        // spec: brief/operations.md#второй-мессенджер-websocket-api — the key and the member are checked on every frame:
        //       a revoked key or a member who is no longer active is not heard, the connection closes
        if ($session->apiKey !== 0 && !$this->keys->alive($session->apiKey, $session->member->id)) {
            $this->end($session);
            return;
        }
        // spec: brief/operations.md#второй-мессенджер-websocket-api — a list of the member's projects or chats
        $lists = $this->lists;
        $list = $lists === null ? null : self::listAsked($frame);
        if ($lists !== null && $list !== null) {
            /** @var mixed $items */
            $items = $lists($session->member, $list);
            if (is_array($items)) {
                $session->connection->send(json_encode(['type' => $list, 'items' => $items], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
                return;
            }
        }
        // spec: brief/client-app.md#устройство-протокола — this entrance writes only into the member's own
        //       chat; whether a member may write into an app chat is checked where those chats are served
        if (self::namesAnotherChat($frame, $session->chatId)) {
            $session->connection->send(json_encode(['type' => 'error', 'message' => 'chat: not allowed'], JSON_THROW_ON_ERROR));
            return;
        }
        try {
            $incoming = $this->messenger->receive($session->chatId, $session->userId, $session->member->displayName, $frame);
        } catch (InvalidArgumentException $e) {
            $session->connection->send(json_encode(['type' => 'error', 'message' => $e->getMessage()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            return;
        }
        if ($incoming instanceof DuplicateMessage) {
            return; // the adapter has sent the receipt again; the message is not passed on twice
        }
        $incoming instanceof IncomingMessage ? ($this->messages)($incoming) : ($this->presses)($incoming);
    }

    /**
     * Whether a frame has a `chat` other than the given one; a frame that is not a JSON object is left to `receive()`.
     * The decoded key is checked, not the raw text: JSON may spell a key with Unicode escapes. The depth is the one
     * `receive()` decodes with, so both see the same frame.
     */
    private static function namesAnotherChat(string $frame, string $own): bool {
        try {
            /** @var mixed $data */
            $data = json_decode($frame, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        return is_array($data) && array_key_exists('chat', $data) && $data['chat'] !== $own;
    }

    /** The list a frame asks for: `{"type":"projects"}` or `{"type":"chats"}`; null — another frame. */
    private static function listAsked(string $frame): ?string {
        if (strlen($frame) > 200 || !str_contains($frame, '"type"')) {
            return null;
        }
        try {
            /** @var mixed $data */
            $data = json_decode($frame, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        /** @var mixed $type */
        $type = is_array($data) ? ($data['type'] ?? null) : null;
        return $type === 'projects' || $type === 'chats' ? $type : null;
    }

    /** Whether a member has a connection open now: a client or the web app that would show a card. */
    public function online(int $memberId): bool {
        foreach ($this->sessions as $session) {
            if ($session->member->id === $memberId) {
                return true;
            }
        }
        return false;
    }

    public function close(WsApiSession $session): void {
        $this->messenger->detach($session->chatId, $session->key);
        foreach ($this->sessions as $id => $open) {
            if ($open === $session) {
                unset($this->sessions[$id]);
            }
        }
    }

    /** Closes every connection of a member (no longer active). */
    public function closeMember(int $memberId): void {
        foreach ($this->sessions as $session) {
            if ($session->member->id === $memberId) {
                $this->end($session);
            }
        }
    }

    /** Closes the connections that came with this key. */
    private function closeKey(int $apiKey): void {
        foreach ($this->sessions as $session) {
            if ($session->apiKey === $apiKey) {
                $this->end($session);
            }
        }
    }

    private function end(WsApiSession $session): void {
        if (!in_array($session, $this->sessions, true)) {
            return;
        }
        $this->close($session);
        if ($session->close !== null) {
            ($session->close)();
        }
    }
}
