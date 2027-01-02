<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Domain\Repository\RunRepository;

final class InMemoryRunRepository implements RunRepository {
    /** @var array<int, Run> */
    public array $runs = [];
    private int $next = 1;

    public function start(int $conversationId, int $memberId, string $model, RunLimits $limits, ?int $parentRunId = null, ?string $outside = null, ?string $role = null, ?string $reasoningEffort = null, ?string $effortScope = null, array $narrowedBy = []): ?Run {
        if ($this->active($conversationId) !== null) {
            return null;
        }
        $run = new Run($this->next++, $conversationId, $memberId, $parentRunId, $model, RunStatus::Running, null, $limits, outside: $outside, role: $role, reasoningEffort: $reasoningEffort, effortScope: $effortScope, narrowedBy: $narrowedBy);
        return $this->runs[$run->id] = $run;
    }

    public function find(int $id): ?Run {
        return $this->runs[$id] ?? null;
    }

    public function setPartRights(int $runId, array $tools, string $mode, string $memory): void {
        $this->runs[$runId] = $this->with($this->runs[$runId], partRights: ['tools' => $tools, 'mode' => $mode, 'memory' => $memory]);
    }

    public function runsIn(int $conversationId): int {
        return count(array_filter($this->runs, static fn(Run $r): bool => $r->conversationId === $conversationId));
    }

    public function active(int $conversationId): ?Run {
        foreach ($this->runs as $run) {
            if ($run->conversationId === $conversationId && $run->status->isActive()) {
                return $run;
            }
        }
        return null;
    }

    public function beganAt(int $runId): ?\DateTimeImmutable {
        return $this->find($runId) === null ? null : new \DateTimeImmutable('2026-12-31T00:00:00Z');
    }

    public function spans(array $runIds): array {
        $found = [];
        foreach ($runIds as $id) {
            $run = $this->find($id);
            if ($run !== null) {
                $found[$id] = ['began' => '2026-12-31T00:00:00Z', 'ended' => $run->status->isActive() ? null : '2026-12-31T00:52:00Z'];
            }
        }
        return $found;
    }

    public function startedAt(int $conversationId): ?\DateTimeImmutable {
        return $this->active($conversationId) === null ? null : new \DateTimeImmutable('2026-12-31T00:00:00Z');
    }

    public function unfinished(): array {
        return array_values(array_filter($this->runs, static fn(Run $r): bool => $r->status === RunStatus::Running));
    }

    public function reserve(int $runId, int $tokens): bool {
        $run = $this->runs[$runId];
        if ($run->tokensUsed + $run->tokensReserved + $tokens > $run->limits->tokenBudget) {
            return false;
        }
        $this->runs[$runId] = $this->with($run, tokensReserved: $run->tokensReserved + $tokens);
        return true;
    }

    public function settle(int $runId, int $reserved, int $actual, ?int $promptAnchor = null, ?int $anchorMessages = null): void {
        $run = $this->runs[$runId];
        $this->runs[$runId] = $this->with(
            $run,
            tokensReserved: max(0, $run->tokensReserved - $reserved),
            tokensUsed: $run->tokensUsed + $actual,
            turns: $run->turns + 1,
            anchor: $promptAnchor === null ? null : [$promptAnchor, $anchorMessages],
        );
    }

    public function keepResponseLimit(int $runId, int $limit): void {
        $this->runs[$runId] = $this->with($this->runs[$runId], responseLimit: $limit);
    }

    public function settleAuxiliary(int $runId, int $reserved, int $actual): void {
        $run = $this->runs[$runId];
        $this->runs[$runId] = $this->with(
            $run,
            tokensReserved: max(0, $run->tokensReserved - $reserved),
            tokensUsed: $run->tokensUsed + $actual,
        );
    }

    public function capReserve(int $runId, int $held): void {
        $this->runs[$runId] = $this->with($this->runs[$runId], tokensReserved: min($this->runs[$runId]->tokensReserved, max(0, $held)));
    }

    public function resetAnchor(int $runId): void {
        $this->runs[$runId] = $this->with($this->runs[$runId], anchor: [0, null]);
    }

    public function addActiveTime(int $runId, int $ms): void {
        $this->runs[$runId] = $this->with($this->runs[$runId], activeMs: $this->runs[$runId]->activeMs + $ms);
    }

    public function markOutside(int $runId, string $source): void {
        $outside = $this->runs[$runId]->outside;
        if ($outside === null || !in_array($source, explode(', ', $outside), true)) {
            $this->runs[$runId] = $this->with($this->runs[$runId], outside: $outside === null ? $source : $outside . ', ' . $source);
        }
    }

    public function narrow(int $runId, int $memberId): void {
        $narrowed = $this->runs[$runId]->narrowedBy;
        if (!in_array($memberId, $narrowed, true)) {
            $this->runs[$runId] = $this->with($this->runs[$runId], narrowedBy: [...$narrowed, $memberId]);
        }
    }

    public function switchModel(int $runId, string $model): void {
        $this->runs[$runId] = $this->with($this->runs[$runId], fallbackModel: $model);
    }

    public function saveLoopHistory(int $runId, array $history): void {
        $this->runs[$runId] = $this->with($this->runs[$runId], loopHistory: $history);
    }

    public function markWarned(int $runId): void {
        $this->runs[$runId] = $this->with($this->runs[$runId], warned: true);
    }

    public function finish(int $runId, RunStatus $status, ?StopReason $reason): void {
        $this->runs[$runId] = $this->with($this->runs[$runId], status: $status, stopReason: $reason);
    }

    public function setStatus(int $runId, RunStatus $status): void {
        $this->runs[$runId] = $this->with($this->runs[$runId], status: $status);
    }

    public function transition(int $runId, RunStatus $from, RunStatus $to): ?Run {
        $run = $this->runs[$runId] ?? null;
        if ($run === null || $run->status !== $from) {
            return null;
        }
        return $this->runs[$runId] = $this->with($run, status: $to);
    }

    public function childCount(int $parentRunId): int {
        return count(array_filter($this->runs, static fn(Run $r): bool => $r->parentRunId === $parentRunId));
    }

    public function waitingApproval(): array {
        return array_values(array_filter($this->runs, static fn(Run $r): bool => $r->status === RunStatus::WaitingApproval));
    }

    /**
     * @param list<string>|null $loopHistory
     * @param list<int>|null $narrowedBy
     * @param array{int, ?int}|null $anchor
     * @param array{tools: list<string>, mode: string, memory: string}|null $partRights
     */
    private function with(
        Run $run,
        ?RunStatus $status = null,
        ?StopReason $stopReason = null,
        ?int $turns = null,
        ?int $tokensUsed = null,
        ?int $tokensReserved = null,
        ?int $activeMs = null,
        ?array $anchor = null,
        ?bool $warned = null,
        ?string $outside = null,
        ?string $fallbackModel = null,
        ?array $loopHistory = null,
        ?array $narrowedBy = null,
        ?int $responseLimit = null,
        ?array $partRights = null,
    ): Run {
        return new Run(
            $run->id,
            $run->conversationId,
            $run->memberId,
            $run->parentRunId,
            $run->model,
            $status ?? $run->status,
            $stopReason ?? $run->stopReason,
            $run->limits,
            $turns ?? $run->turns,
            $tokensUsed ?? $run->tokensUsed,
            $tokensReserved ?? $run->tokensReserved,
            $activeMs ?? $run->activeMs,
            $anchor[0] ?? $run->promptAnchor,
            $warned ?? $run->warned,
            $outside ?? $run->outside,
            $fallbackModel ?? $run->fallbackModel,
            $loopHistory ?? $run->loopHistory,
            $run->role,
            $run->reasoningEffort,
            $run->effortScope,
            $narrowedBy ?? $run->narrowedBy,
            $anchor === null ? $run->anchorMessages : $anchor[1],
            $responseLimit === null ? $run->responseLimit : max(1, $responseLimit),
            $partRights ?? $run->partRights,
        );
    }
}
