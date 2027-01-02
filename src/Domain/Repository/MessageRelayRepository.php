<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use OpenCCK\Domain\Relay\MessageRelay;

/**
 * Personal messages waiting for an answer.
 *
 * spec: brief/channels.md#личные-сообщения-участникам
 */
interface MessageRelayRepository {
    /**
     * A message passed to a person. One that waits for an answer replaces the open question to the same person from the same
     * conversation; one that does not is closed from the start.
     */
    public function create(string $messenger, string $recipientChatId, int $recipientMemberId, int $originConversationId, int $originMemberId, ?int $originRunId, string $question, ?string $messageId = null, bool $expectsReply = true, bool $trusted = false): int;

    /**
     * Takes a question still waiting in this private chat since $since, once: it is answered now. The one quoted, else the
     * oldest; a quotation of another message answers none.
     */
    public function takeOpen(string $messenger, string $recipientChatId, DateTimeImmutable $since, ?string $quoted = null): ?MessageRelay;

    /**
     * The messages of this chat that waited for no answer and the agent has not been told of: marked as told, all of them.
     *
     * @return list<MessageRelay> the last $limit not older than $since, in the order they were sent
     */
    public function takeUntold(string $messenger, string $recipientChatId, int $recipientMemberId, DateTimeImmutable $since, int $limit): array;

    /** The person quoted this message: the agent sees it as it is. False — no message passed has this number. */
    public function tell(string $messenger, string $recipientChatId, string $messageId): bool;

    /** Forgets what is older than $days days. */
    public function prune(int $days): void;
}
