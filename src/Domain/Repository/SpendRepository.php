<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;

/**
 * What model calls cost: the base of the spend caps.
 *
 * spec: brief/agent-loop.md#лимиты — caps in money over all runs
 */
interface SpendRepository {
    /** USD of all model calls since the moment: runs, subagents, background work, compaction. */
    public function spentSince(DateTimeImmutable $since): float;

    /** USD of the model calls in the conversations of one member since the moment. */
    public function spentBy(int $memberId, DateTimeImmutable $since): float;

    /**
     * USD of the model calls of a conversation: of its runs with the subagents under them, and of the calls it made outside a
     * run; `unknown` — how many calls have no known price.
     *
     * spec: brief/client-app.md#расход-беседы
     *
     * @return array{usd: float, unknown: int}
     */
    public function spentIn(int $conversationId): array;
}
