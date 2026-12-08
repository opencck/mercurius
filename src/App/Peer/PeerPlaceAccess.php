<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

/**
 * A place an agent of the network may write and ask in: a chat or a topic of a messenger, given by a stream of the
 * place or by a project at the level write.
 *
 * spec: brief/network.md#сообщения-агента-в-места
 */
final readonly class PeerPlaceAccess {
    public const VIA_STREAM = 'stream';
    public const VIA_PROJECT = 'project';
    /** spec: brief/network.md#личка-агента-как-место — the agent's own private conversation with this Mercurius */
    public const VIA_OWN = 'own';
    public const PRIVATE = 'private';
    /** the thread of a place that reads every conversation of its chat */
    public const ANY_THREAD = '*';

    public function __construct(
        /** "<chat>" or "<chat>/<topic>" */
        public string $id,
        public string $title,
        public string $messenger,
        public string $chatId,
        public string $threadId,
        /** the project the place is bound to */
        public ?int $project,
        /** where the right comes from: VIA_STREAM or VIA_PROJECT */
        public string $via,
        /** the agent may write here; a place it only reads is false (spec: brief/network.md#чтение-мест-агентами) */
        public bool $write = true,
    ) {}

    public static function idOf(string $chatId, string $threadId): string {
        return (new \OpenCCK\Domain\Messenger\Place('', $chatId, $threadId))->peerId();
    }

    /** @return array{place: string, title: string, channel: string, project: ?int, via: string, write: bool, ask: bool} */
    public function toArray(): array {
        return ['place' => $this->id, 'title' => $this->title, 'channel' => $this->messenger, 'project' => $this->project, 'via' => $this->via, 'write' => $this->write, 'ask' => $this->write && $this->asks()];
    }

    /** The private conversation of the agent: its tasks given by message_send and their answers, every context. */
    public static function privateOf(int $agentId): self {
        return new self(self::PRIVATE, 'private conversation with the agent (message_send)', A2aFeed::MESSENGER, A2aFeed::chatOf($agentId), self::ANY_THREAD, null, self::VIA_OWN, false);
    }

    /**
     * A question starts the agent of the place in its conversation and returns its answer: in the private chat of the
     * owner that answer would come from the owner's own history, so there an agent only writes.
     *
     * spec: brief/network.md#сообщения-агента-в-места
     */
    public function asks(): bool {
        return \OpenCCK\App\Service\PlaceKind::shared($this->chatId);
    }
}
