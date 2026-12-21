<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Agent\BackgroundDelegation;
use OpenCCK\Domain\Agent\BackgroundPart;
use OpenCCK\Domain\Repository\DelegationRepository;

final class InMemoryDelegationRepository implements DelegationRepository {
    /** @var array<int, BackgroundDelegation> */
    public array $delegations = [];
    /** @var array<int, array<int, BackgroundPart>> delegation id => position => part */
    public array $parts = [];
    private int $nextId = 1;
    /** finishTask throws: a store that fails in the middle of a delegation */
    public bool $failFinishTask = false;
    /** @var array<int, int> delegation id => deadline, unix seconds */
    private array $deadlines = [];
    /** @var array<int, true> */
    private array $stops = [];
    /** @var array<int, int> delegation id => run the report started */
    private array $deliveredRuns = [];

    public function create(int $conversationId, int $runId, int $memberId, string $callId, int $reserved, array $parts, int $seconds = 1800): BackgroundDelegation {
        $id = $this->nextId++;
        $this->deadlines[$id] = time() + $seconds;
        $this->delegations[$id] = new BackgroundDelegation($id, $conversationId, $runId, $memberId, $callId, $reserved, BackgroundDelegation::RUNNING);
        $this->parts[$id] = [];
        foreach ($parts as $i => $part) {
            $this->parts[$id][$i + 1] = new BackgroundPart($id, $i + 1, $part['part'], $part['share']);
        }
        return $this->view($this->delegations[$id]);
    }

    /** Moves the deadline, as if time passed. */
    public function expire(int $id): void {
        $this->deadlines[$id] = time() - 1;
    }

    private function view(BackgroundDelegation $d): BackgroundDelegation {
        return new BackgroundDelegation(
            $d->id,
            $d->conversationId,
            $d->runId,
            $d->memberId,
            $d->callId,
            $d->reserved,
            $d->status,
            $d->report,
            isset($this->deliveredRuns[$d->id]),
            ($this->deadlines[$d->id] ?? 0) - time(),
            isset($this->stops[$d->id]),
        );
    }

    public function find(int $id): ?BackgroundDelegation {
        return isset($this->delegations[$id]) ? $this->view($this->delegations[$id]) : null;
    }

    public function parts(int $delegationId): array {
        $parts = $this->parts[$delegationId] ?? [];
        ksort($parts);
        return array_values($parts);
    }

    /** @var (\Closure(int): ?string)|null the context of a conversation; null — none, its member's own */
    public ?\Closure $contextOf = null;

    public function inContext(string $context, int $limit): array {
        $found = array_filter($this->delegations, fn(BackgroundDelegation $d): bool => (($this->contextOf === null ? null : ($this->contextOf)($d->conversationId)) ?? 'member:' . $d->memberId) === $context);
        krsort($found);
        return array_slice(array_values(array_map($this->view(...), $found)), 0, $limit);
    }

    public function runningCount(int $memberId): int {
        return count(array_filter($this->running(), static fn(BackgroundDelegation $d): bool => $d->memberId === $memberId));
    }

    public function running(?int $conversationId = null): array {
        return array_values(array_map($this->view(...), array_filter(
            $this->delegations,
            static fn(BackgroundDelegation $d): bool => $d->status === BackgroundDelegation::RUNNING && ($conversationId === null || $d->conversationId === $conversationId),
        )));
    }

    public function undelivered(): array {
        return array_values(array_map($this->view(...), array_filter(
            $this->delegations,
            fn(BackgroundDelegation $d): bool => $d->status === BackgroundDelegation::DONE && !isset($this->deliveredRuns[$d->id]),
        )));
    }

    public function setPartRun(int $delegationId, int $position, int $attempt, int $runId): void {
        $t = $this->parts[$delegationId][$position] ?? null;
        if ($t === null) {
            return;
        }
        $this->parts[$delegationId][$position] = new BackgroundPart(
            $t->delegationId,
            $t->position,
            $t->part,
            $t->share,
            $attempt === 1 ? $runId : $t->runId,
            $attempt === 2 ? $runId : $t->retryRunId,
            $t->report,
            $attempt === 3 ? $runId : $t->reviewRunId,
        );
    }

    public function finishPart(int $delegationId, int $position, array $report): void {
        if ($this->failFinishTask) {
            throw new \RuntimeException('store is down');
        }
        $t = $this->parts[$delegationId][$position] ?? null;
        if ($t === null) {
            return;
        }
        $this->parts[$delegationId][$position] = new BackgroundPart($t->delegationId, $t->position, $t->part, $t->share, $t->runId, $t->retryRunId, $report, $t->reviewRunId);
    }

    public function finish(int $id, string $status, ?string $report): bool {
        $d = $this->delegations[$id] ?? null;
        if ($d === null || $d->status !== BackgroundDelegation::RUNNING) {
            return false;
        }
        $this->delegations[$id] = new BackgroundDelegation($d->id, $d->conversationId, $d->runId, $d->memberId, $d->callId, $d->reserved, $status, $report);
        return true;
    }

    public function requestStop(int $id): void {
        $this->stops[$id] = true;
    }

    public function markDelivered(int $id, int $runId): void {
        $this->deliveredRuns[$id] ??= $runId;
    }

    public function deliveredInto(int $runId): bool {
        return in_array($runId, $this->deliveredRuns, true);
    }

    public function ownsRun(int $runId): bool {
        foreach ($this->parts as $parts) {
            foreach ($parts as $part) {
                if ($part->runId === $runId || $part->retryRunId === $runId || $part->reviewRunId === $runId) {
                    return true;
                }
            }
        }
        return false;
    }
}
