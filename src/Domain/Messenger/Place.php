<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Messenger;

use InvalidArgumentException;
use Stringable;

/**
 * A place: the address of a talk — the messenger, the chat and, when there is one, the thread (a topic of a forum, a
 * thread of Slack). One string form inside the core, "<messenger>:<chat>" or "<messenger>:<chat>#<thread>"; the forms
 * that leave it (the folder of a place, the id of a place for a peer, the id of the WebSocket API) stay as they were and
 * are made here.
 *
 * spec: brief/channels.md#место-и-вид-чата
 * ref: references/hermes-agent/gateway/session.py@e96221fa:L69-L78 (SessionSource) — a platform, a chat id and a thread
 *      id make where a message came from; hermes keeps the rest of the message there too, here a place is the address only
 */
final class Place implements Stringable {
    public function __construct(
        public readonly string $messenger,
        public readonly string $chatId,
        /** '' — the chat itself */
        public readonly string $threadId = '',
    ) {}

    /** The string form back into a place; a chat id may hold ":" (ws:anna, slack:C1), a thread is after the last "#". */
    public static function parse(string $text): self {
        $colon = strpos($text, ':');
        if ($colon === false || $colon === 0 || $colon === strlen($text) - 1) {
            throw new InvalidArgumentException('a place is <messenger>:<chat>[#<thread>]');
        }
        $messenger = substr($text, 0, $colon);
        $rest = substr($text, $colon + 1);
        $hash = strrpos($rest, '#');
        if ($hash === false) {
            return new self($messenger, $rest);
        }
        if ($hash === 0 || $hash === strlen($rest) - 1) {
            throw new InvalidArgumentException('a place is <messenger>:<chat>[#<thread>]');
        }
        return new self($messenger, substr($rest, 0, $hash), substr($rest, $hash + 1));
    }

    public function __toString(): string {
        return $this->messenger . ':' . $this->chatId . ($this->threadId === '' ? '' : '#' . $this->threadId);
    }

    public function hasThread(): bool {
        return $this->threadId !== '';
    }

    /** The chat the place is in: the place without its thread. */
    public function chat(): self {
        return new self($this->messenger, $this->chatId);
    }

    public function equals(self $other): bool {
        return (string) $this === (string) $other;
    }

    /** The folder of the place in the memory of the agent: letters a path may hold. */
    public function folder(): string {
        $key = $this->messenger . '_' . $this->chatId . ($this->threadId === '' ? '' : '_' . $this->threadId);
        return (string) preg_replace('~[^A-Za-z0-9_-]~', '_', $key);
    }

    /** The id of the place a peer sees in its list of places: the chat, and the thread after "/". */
    public function peerId(): string {
        return $this->threadId === '' ? $this->chatId : $this->chatId . '/' . $this->threadId;
    }

    /** The id of the place in the lists of the WebSocket API: the messenger, the chat and the thread after ":". */
    public function apiId(): string {
        return $this->messenger . ':' . $this->chatId . ($this->threadId === '' ? '' : ':' . $this->threadId);
    }
}
