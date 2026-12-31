<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Agent\RunStep;
use OpenCCK\Domain\Repository\RunStepRepository;

/**
 * spec: brief/client-app.md#подробности-шага
 */
final class InMemoryRunStepRepository implements RunStepRepository {
    /** @var array<int, RunStep> */
    private array $rows = [];
    private int $last = 0;
    /** @var list<array{int, string}> the calls whose subagents' steps were dropped */
    public array $forgotten = [];

    /** @var array<int, string> run => the context of its conversation */
    public array $contexts = [];

    /** @param InMemoryAppMessageRepository $messages whose sequence gives the places */
    public function __construct(private readonly InMemoryAppMessageRepository $messages = new InMemoryAppMessageRepository()) {}

    public function add(int $runId, string $callId, string $chatId, string $streamId, bool $failed, array $info, ?string $scope, ?array $detail, bool $inFeed = true): ?int {
        $id = $this->last + 1;
        $step = new RunStep($id, $runId, $chatId, $failed, $info, $scope, $detail, $callId, $inFeed ? $this->messages->next + 1 : null);
        if (count(array_filter($this->rows, static fn(RunStep $s): bool => $s->runId === $runId && $s->isWords() === $step->isWords())) >= self::OF_RUN_MAX) {
            return null;
        }
        $this->messages->next += $inFeed ? 1 : 0;
        $this->rows[$this->last = $id] = $step;
        return $id;
    }

    public function find(string $chatId, int $id): ?RunStep {
        $step = $this->rows[$id] ?? null;
        return $step?->chatId === $chatId ? $step : null;
    }

    public function between(string $chatId, int $after, ?int $before): array {
        return $this->lines(static fn(RunStep $s): bool => $s->chatId === $chatId && $s->pos !== null && $s->pos >= $after && ($before === null || $s->pos < $before));
    }

    public function ofRun(int $runId): array {
        return $this->lines(static fn(RunStep $s): bool => $s->runId === $runId);
    }

    public function givenInContext(string $context, int $limit): array {
        return array_slice(array_reverse($this->lines(fn(RunStep $s): bool => ($s->info['parts'] ?? []) !== [] && ($this->contexts[$s->runId] ?? '') === $context)), 0, $limit);
    }

    /**
     * @param \Closure(RunStep): bool $which
     * @return list<RunStep>
     */
    private function lines(\Closure $which): array {
        return array_map(
            static fn(RunStep $s): RunStep => new RunStep($s->id, $s->runId, $s->chatId, $s->failed, ['detail' => $s->detail === null ? null : $s->id] + $s->info, $s->scope, null, $s->callId, $s->pos),
            array_values(array_filter($this->rows, $which)),
        );
    }

    public function findOfRun(int $runId, int $id): ?RunStep {
        $step = $this->rows[$id] ?? null;
        return $step?->runId === $runId ? $step : null;
    }

    public function changedOfRun(int $runId, int $limit): array {
        $steps = $this->rows;
        return array_slice(array_values(array_filter($steps, static fn(RunStep $s): bool => $s->runId === $runId && ($s->detail['files'] ?? []) !== [])), 0, $limit);
    }

    public function lastChanged(string $chatId): ?int {
        $run = null;
        foreach ($this->rows as $s) {
            $run = $s->chatId === $chatId && $s->pos !== null && ($s->detail['files'] ?? []) !== [] ? $s->runId : $run;
        }
        return $run;
    }

    public function forget(string $chatId): void {
        $this->rows = array_filter($this->rows, static fn(RunStep $s): bool => $s->chatId !== $chatId);
    }

    public function setParts(int $runId, string $callId, array $parts): bool {
        $known = false;
        foreach ($this->rows as $id => $s) {
            if ($s->runId === $runId && $s->callId === $callId) {
                $known = true;
                $this->rows[$id] = new RunStep($s->id, $s->runId, $s->chatId, $s->failed, ['parts' => $parts] + $s->info, $s->scope, $s->detail, $s->callId, $s->pos);
            }
        }
        return $known;
    }

    /** Without the runs it cannot tell whose the steps are: the calls are told to the test. */
    public function forgetParts(int $runId, string $callId): void {
        $this->forgotten[] = [$runId, $callId];
    }

    public function forgetBetween(string $chatId, int $after, int $before): void {
        $runs = [];
        foreach ($this->between($chatId, $after, $before) as $s) {
            /** @var list<array{run: ?int}> $parts */
            $parts = $s->info['parts'] ?? [];
            $runs = [...$runs, ...array_column($parts, 'run')];
        }
        $this->rows = array_filter($this->rows, static fn(RunStep $s): bool => $s->pos !== null || !in_array($s->runId, $runs, true));
        $this->rows = array_filter($this->rows, static fn(RunStep $s): bool => $s->chatId !== $chatId || $s->pos === null || $s->pos < $after || $s->pos >= $before);
    }

    public function prune(int $days): int {
        return 0;
    }
}
