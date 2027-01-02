<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Agent\BackgroundCommand;

/**
 * spec: brief/agent-loop.md#фоновые-команды
 */
interface BackgroundCommandRepository {
    /** The same key again is the same command. */
    public function add(string $context, int $holder, int $memberId, int $conversationId, int $runId, string $callId, string $key, string $commandHash, bool $wakes, int $depth, int $lifeSeconds, int $startedAgo, ?int $machineId = null): BackgroundCommand;

    public function find(int $id): ?BackgroundCommand;

    public function byKey(string $key): ?BackgroundCommand;

    /** @return list<BackgroundCommand> */
    public function running(): array;

    /** @return list<BackgroundCommand> those of a context, the running first, then the latest ended */
    public function of(string $context, int $limit): array;

    /** Closes a running command once; false — it is closed already. */
    public function end(int $id, string $state, string $reason, ?int $exitCode, ?string $resultPath): bool;

    /** @return list<BackgroundCommand> ended commands whose end has not reached the agent */
    public function undelivered(): array;

    /** @param int|null $runId the run its end began; null — it came into a run under way, or nobody is to be told */
    public function delivered(int $id, ?int $runId): void;

    /** How many turns in a row the ends of commands began before this run, with it; 0 — a person began it. */
    public function depthOf(int $runId): int;

    /** Forgets what ended more than $days days ago. */
    public function prune(int $days): void;
}
