<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Relay;

/**
 * A personal message the agent sent on someone's request, waiting for its answer: the recipient's next message in
 * their private chat goes back to the conversation that asked.
 *
 * spec: brief/channels.md#личные-сообщения-участникам
 */
final class MessageRelay {
    public function __construct(
        public readonly int $id,
        public readonly string $messenger,
        /** the recipient's private chat */
        public readonly string $recipientChatId,
        public readonly int $recipientMemberId,
        /** the conversation that asked, and who asked */
        public readonly int $originConversationId,
        public readonly int $originMemberId,
        public readonly ?int $originRunId,
        /** what the agent wrote */
        public readonly string $question,
        /** the number of the message in the messenger; null — of before the numbers were kept */
        public readonly ?string $messageId = null,
        /** an owner of the agent asked for it in a run without outside data */
        public readonly bool $trusted = false,
        public readonly ?\DateTimeImmutable $createdAt = null,
    ) {}
}
