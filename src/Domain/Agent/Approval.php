<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * A paused tool call waiting for the owner. The id is short and goes into the button data.
 *
 * spec: brief/agent-loop.md#приостановленный-вызов-и-исход
 */
final class Approval {
    public function __construct(
        public readonly int $id,
        public readonly int $runId,
        public readonly string $callId,
        public readonly int $memberId,
        public readonly string $tool,
        public readonly string $summary,
        public readonly ?string $grantKey,
        public readonly ApprovalStatus $status,
        public readonly ?string $reason = null,
        public readonly ?string $cardChatId = null,
        public readonly ?string $cardMessageId = null,
        /** when the card was asked for; null — not known */
        public readonly ?\DateTimeImmutable $createdAt = null,
        /** a wider key the card offers to allow for good ("every command on this server"); null — none */
        public readonly ?string $wideKey = null,
        /** the status message of the run that waits; null — none, or a stream */
        public readonly ?string $statusMessageId = null,
        /** which way of allowing was pressed, when the card offers a choice of its own; null — the ordinary one */
        public readonly ?string $choice = null,
        /** the grant of the whole project the card offers; null — it offers none */
        public readonly ?string $scopeKey = null,
    ) {}
}
