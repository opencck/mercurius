<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

use DateTimeImmutable;

/**
 * A command of the sandbox that goes on after its call.
 *
 * spec: brief/agent-loop.md#фоновые-команды
 */
final class BackgroundCommand {
    public const RUNNING = 'running';
    public const ENDED = 'ended';
    /** by the agent, by /stop, or because its member may not work there any more */
    public const STOPPED = 'stopped';
    /** the sandbox was restarted */
    public const LOST = 'lost';

    public function __construct(
        public readonly int $id,
        public readonly string $context,
        public readonly int $holder,
        /** the author: the member of the run that began it */
        public readonly int $memberId,
        public readonly int $conversationId,
        public readonly ?int $runId,
        public readonly string $callId,
        public readonly string $key,
        public readonly string $commandHash,
        /** its end gives the agent a turn; false — it ends with its run */
        public readonly bool $wakes,
        public readonly int $depth,
        public readonly string $state,
        public readonly string $reason,
        public readonly ?int $exitCode,
        public readonly int $lifeSeconds,
        public readonly DateTimeImmutable $startedAt,
        public readonly ?DateTimeImmutable $endedAt,
        public readonly ?string $resultPath,
        public readonly bool $delivered,
        /** the machine it runs on, $holder is then its holder; null — the sandbox */
        public readonly ?int $machineId = null,
    ) {}

    public function seconds(): int {
        return max(0, ($this->endedAt?->getTimestamp() ?? time()) - $this->startedAt->getTimestamp());
    }
}
