<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Peer;

/**
 * A stream of a place given to an agent of the network: a chat, or one topic of it. The agent hears it only while
 * subscribed.
 *
 * spec: brief/network.md#потоки-мест-для-агентов
 */
final class PlaceStream {
    public function __construct(
        public readonly int $id,
        public readonly int $memberId,
        public readonly string $messenger,
        public readonly string $chatId,
        /** '' — the whole chat, its topics too */
        public readonly string $threadId,
        public readonly string $title,
        public readonly bool $subscribed,
        /** the agent may write and ask in the place: spec: brief/network.md#сообщения-агента-в-места */
        public readonly bool $write = true,
    ) {}

    /** Whether something said in this place falls into the stream. */
    public function covers(string $messenger, string $chatId, string $threadId): bool {
        return $this->messenger === $messenger && $this->chatId === $chatId && ($this->threadId === '' || $this->threadId === $threadId);
    }

    /** @return array{stream: int, place: string, channel: string, chat: string, thread: string, subscribed: bool, write: bool} */
    public function toArray(): array {
        return ['stream' => $this->id, 'place' => $this->title, 'channel' => $this->messenger, 'chat' => $this->chatId, 'thread' => $this->threadId, 'subscribed' => $this->subscribed, 'write' => $this->write];
    }
}
