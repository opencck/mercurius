<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Agent\RunStep;
use OpenCCK\Domain\Repository\RunStepRepository;

/**
 * spec: brief/client-app.md#подробности-шага
 */
final class InMemoryRunStepRepository implements RunStepRepository {
    /** @var array<int, array{step: RunStep, stream: string}> */
    private array $rows = [];
    private int $last = 0;

    public function add(int $runId, string $callId, string $chatId, string $streamId, bool $failed, array $info, ?string $scope, ?array $detail): ?int {
        if (count(array_filter($this->rows, static fn(array $r): bool => $r['step']->runId === $runId)) >= self::OF_RUN_MAX) {
            return null;
        }
        $id = ++$this->last;
        $this->rows[$id] = ['step' => new RunStep($id, $runId, $chatId, $failed, $info, $scope, $detail), 'stream' => $streamId];
        return $id;
    }

    public function answered(string $chatId, string $streamId, string $messageId): void {
        $runs = [];
        foreach ($this->rows as $row) {
            if ($row['step']->chatId === $chatId && $row['stream'] === $streamId) {
                $runs[$row['step']->runId] = true;
            }
        }
        foreach ($this->rows as $id => $row) {
            $s = $row['step'];
            if ($s->chatId === $chatId && $s->messageId === null && isset($runs[$s->runId])) {
                $this->rows[$id]['step'] = new RunStep($s->id, $s->runId, $s->chatId, $s->failed, $s->info, $s->scope, $s->detail, $messageId);
            }
        }
    }

    public function find(string $chatId, int $id): ?RunStep {
        $step = $this->rows[$id]['step'] ?? null;
        return $step?->chatId === $chatId ? $step : null;
    }

    public function ofMessages(string $chatId, array $messageIds): array {
        $out = [];
        foreach ($this->rows as ['step' => $s]) {
            if ($s->chatId === $chatId && $s->messageId !== null && in_array($s->messageId, $messageIds, true)) {
                $out[$s->messageId][] = new RunStep($s->id, $s->runId, $s->chatId, $s->failed, ['detail' => $s->detail === null ? null : $s->id] + $s->info, $s->scope, null, $s->messageId);
            }
        }
        return $out;
    }

    public function ofRun(int $runId): array {
        $out = [];
        foreach ($this->rows as ['step' => $s]) {
            if ($s->runId === $runId) {
                $out[] = new RunStep($s->id, $s->runId, $s->chatId, $s->failed, ['detail' => $s->detail === null ? null : $s->id] + $s->info, $s->scope, null, $s->messageId);
            }
        }
        return $out;
    }

    public function findOfRun(int $runId, int $id): ?RunStep {
        $step = $this->rows[$id]['step'] ?? null;
        return $step?->runId === $runId ? $step : null;
    }

    public function changedOfRun(int $runId, int $limit): array {
        $steps = array_column($this->rows, 'step');
        return array_slice(array_values(array_filter($steps, static fn(RunStep $s): bool => $s->runId === $runId && ($s->detail['files'] ?? []) !== [])), 0, $limit);
    }

    public function lastChanged(string $chatId): ?int {
        $run = null;
        foreach ($this->rows as ['step' => $s]) {
            $run = $s->chatId === $chatId && ($s->detail['files'] ?? []) !== [] ? $s->runId : $run;
        }
        return $run;
    }

    public function forget(string $chatId): void {
        $this->rows = array_filter($this->rows, static fn(array $r): bool => $r['step']->chatId !== $chatId);
    }

    public function forgetMessage(string $chatId, string $messageId): void {
        $this->rows = array_filter($this->rows, static fn(array $r): bool => $r['step']->chatId !== $chatId || $r['step']->messageId !== $messageId);
    }

    public function prune(int $days): int {
        return 0;
    }
}
