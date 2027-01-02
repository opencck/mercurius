<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Agent\StopReason;

/**
 * spec: brief/agent-loop.md#запуск-и-цикл, BRIEF.md#лимиты, BRIEF.md#устойчивость
 */
interface RunRepository {
    /** A new running run; null when the conversation already has an active one. */
    /**
     * @param ?string $outside outside data the run starts with (a group chat); null — none
     * @param ?string $role the role the run answers in, $reasoningEffort the effort of a subagent's part, $effortScope the
     *        context whose overrides of the effort apply (spec: brief/models.md#усилие-мышления)
     * @param list<int> $narrowedBy members whose words the run starts with besides its own member's; 0 — no member
     */
    public function start(int $conversationId, int $memberId, string $model, RunLimits $limits, ?int $parentRunId = null, ?string $outside = null, ?string $role = null, ?string $reasoningEffort = null, ?string $effortScope = null, array $narrowedBy = []): ?Run;

    /** Notes that outside data came into the run from $source; each source is kept once. */
    public function markOutside(int $runId, string $source): void;

    /** Notes that someone joined the run and narrows its rights (0 — no member); each is kept once. */
    public function narrow(int $runId, int $memberId): void;

    public function find(int $id): ?Run;

    /**
     * spec: brief/orchestration.md#продолжение-части
     *
     * @param list<string> $tools
     */
    public function setPartRights(int $runId, array $tools, string $mode, string $memory): void;

    /** How many runs a conversation has had. */
    public function runsIn(int $conversationId): int;

    public function active(int $conversationId): ?Run;

    /** When a run began, whatever it waited for since; null — no such run. */
    public function beganAt(int $runId): ?\DateTimeImmutable;

    /**
     * When runs began and ended, ISO 8601 in UTC; ended null — it goes on or waits.
     *
     * @param list<int> $runIds
     * @return array<int, array{began: string, ended: ?string}>
     */
    public function spans(array $runIds): array;

    /** When the active run of a conversation began; null — nothing runs. */
    public function startedAt(int $conversationId): ?\DateTimeImmutable;

    /** @return list<Run> runs left in the running status, oldest first */
    public function unfinished(): array;

    /** Reserves tokens atomically; false when the budget would be exceeded. */
    public function reserve(int $runId, int $tokens): bool;

    /**
     * Replaces a reservation with the actual spend and counts one turn. The anchor is the prompt the provider counted and
     * the messages of the run in it; null — the call told no size (it failed), the anchor there was stays.
     *
     * spec: brief/agent-loop.md#опорный-замер
     */
    public function settle(int $runId, int $reserved, int $actual, ?int $promptAnchor = null, ?int $anchorMessages = null): void;

    /** Spend of an auxiliary call (a summary, a search, subagents): tokens count, the turn does not; the anchor stays. */
    public function settleAuxiliary(int $runId, int $reserved, int $actual): void;

    /** Drops what is reserved above $held: a process that died in a call left its reservation. Never raises it. */
    public function capReserve(int $runId, int $held): void;

    /** The request was rewritten (old results cut, a summary, another model): the next estimate goes by characters. */
    public function resetAnchor(int $runId): void;

    /**
     * The raised response limit holds until the run ends.
     *
     * spec: brief/agent-loop.md#обрыв-ответа-по-пределу
     *
     * @param positive-int $limit
     */
    public function keepResponseLimit(int $runId, int $limit): void;

    public function addActiveTime(int $runId, int $ms): void;

    public function markWarned(int $runId): void;

    /** The run goes on with another model: kept, so a resumed run does not switch back or twice. */
    public function switchModel(int $runId, string $model): void;

    /** @param list<string> $history the signatures the loop guard saw: a resumed run goes on counting from them */
    public function saveLoopHistory(int $runId, array $history): void;

    public function finish(int $runId, RunStatus $status, ?StopReason $reason): void;

    /** Pauses a run for an approval or puts it back to running; the stop reason is untouched. */
    public function setStatus(int $runId, RunStatus $status): void;

    /** Moves the run from one status to another atomically; null when it was not in the expected status. */
    public function transition(int $runId, RunStatus $from, RunStatus $to): ?Run;

    /** Runs started under the run: subagents, cascade retries, reviewers. */
    public function childCount(int $parentRunId): int;

    /** @return list<Run> runs paused for the owner's decision */
    public function waitingApproval(): array;
}
