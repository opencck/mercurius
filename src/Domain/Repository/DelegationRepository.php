<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Agent\BackgroundDelegation;
use OpenCCK\Domain\Agent\BackgroundPart;

/**
 * Background delegations and their parts.
 *
 * spec: brief/orchestration.md#часть-3--фоновое-делегирование
 */
interface DelegationRepository {
    /**
     * A new running delegation with its parts, in one transaction.
     *
     * @param list<array{part: array<string, mixed>, share: int}> $parts positions are 1, 2, …
     * @param positive-int $seconds time for the whole delegation
     */
    public function create(int $conversationId, int $runId, int $memberId, string $callId, int $reserved, array $parts, int $seconds): BackgroundDelegation;

    public function find(int $id): ?BackgroundDelegation;

    /** @return list<BackgroundPart> by position */
    public function parts(int $delegationId): array;

    /** Running delegations of a member, in every conversation. */
    public function runningCount(int $memberId): int;

    /** @return list<BackgroundDelegation> running ones, oldest first */
    public function running(?int $conversationId = null): array;

    /**
     * The delegations of the conversations of a context (`member:5`, `project:3`, `global`), the running ones and those
     * of the last week, newest first. A conversation without a context is its member's own.
     *
     * spec: brief/client-app.md#задания-и-службы-в-приложении
     * @return list<BackgroundDelegation>
     */
    public function inContext(string $context, int $limit): array;

    /** @return list<BackgroundDelegation> done but not delivered, oldest first */
    public function undelivered(): array;

    /** Records a run of a part: attempt 1 is the first try, 2 — the cascade's retry, 3 — the reviewer. */
    public function setPartRun(int $delegationId, int $position, int $attempt, int $runId): void;

    /** @param array<string, mixed> $report */
    public function finishPart(int $delegationId, int $position, array $report): void;

    /** Closes a running delegation; false when it was not running (another fiber closed it first). */
    public function finish(int $id, string $status, ?string $report): bool;

    /** /stop: kept so that a restart closes the delegation instead of continuing it. */
    public function requestStop(int $id): void;

    /** The report became the first message of this run. */
    public function markDelivered(int $id, int $runId): void;

    /** Whether the run began with a delegation's report. */
    public function deliveredInto(int $runId): bool;

    /** Whether the run is a subagent of a background delegation. */
    public function ownsRun(int $runId): bool;
}
