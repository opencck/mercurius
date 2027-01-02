<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Agent\BackgroundCommand;
use OpenCCK\Domain\Repository\BackgroundCommandRepository;

final class InMemoryBackgroundCommandRepository implements BackgroundCommandRepository {
    /** @var array<int, BackgroundCommand> */
    public array $rows = [];
    /** @var array<int, ?int> */
    public array $deliveredInto = [];

    public function add(string $context, int $holder, int $memberId, int $conversationId, int $runId, string $callId, string $key, string $commandHash, bool $wakes, int $depth, int $lifeSeconds, int $startedAgo, ?int $machineId = null): BackgroundCommand {
        $known = $this->byKey($key);
        if ($known !== null) {
            return $known;
        }
        $id = count($this->rows) + 1;
        return $this->rows[$id] = new BackgroundCommand($id, $context, $holder, $memberId, $conversationId, $runId, $callId, $key, $commandHash, $wakes, $depth, BackgroundCommand::RUNNING, '', null, $lifeSeconds, new DateTimeImmutable('-' . $startedAgo . ' seconds'), null, null, false, $machineId);
    }

    public function find(int $id): ?BackgroundCommand {
        return $this->rows[$id] ?? null;
    }

    public function byKey(string $key): ?BackgroundCommand {
        return array_values(array_filter($this->rows, static fn(BackgroundCommand $c): bool => $c->key === $key))[0] ?? null;
    }

    public function running(): array {
        return array_values(array_filter($this->rows, static fn(BackgroundCommand $c): bool => $c->state === BackgroundCommand::RUNNING));
    }

    public function of(string $context, int $limit): array {
        return array_slice(array_reverse(array_values(array_filter($this->rows, static fn(BackgroundCommand $c): bool => $c->context === $context))), 0, $limit);
    }

    public function end(int $id, string $state, string $reason, ?int $exitCode, ?string $resultPath): bool {
        $c = $this->rows[$id] ?? null;
        if ($c === null || $c->state !== BackgroundCommand::RUNNING) {
            return false;
        }
        $this->rows[$id] = self::with($c, $state, $reason, $exitCode, $resultPath, false);
        return true;
    }

    public function undelivered(): array {
        return array_values(array_filter($this->rows, static fn(BackgroundCommand $c): bool => !$c->delivered && $c->state !== BackgroundCommand::RUNNING));
    }

    public function delivered(int $id, ?int $runId): void {
        $c = $this->rows[$id];
        if (!$c->delivered) {
            $this->rows[$id] = self::with($c, $c->state, $c->reason, $c->exitCode, $c->resultPath, true);
            $this->deliveredInto[$id] = $runId;
        }
    }

    public function depthOf(int $runId): int {
        $depth = 0;
        foreach ($this->deliveredInto as $id => $run) {
            $depth = $run === $runId ? max($depth, $this->rows[$id]->depth + 1) : $depth;
        }
        return $depth;
    }

    public function prune(int $days): void {}

    private static function with(BackgroundCommand $c, string $state, string $reason, ?int $exitCode, ?string $path, bool $delivered): BackgroundCommand {
        return new BackgroundCommand($c->id, $c->context, $c->holder, $c->memberId, $c->conversationId, $c->runId, $c->callId, $c->key, $c->commandHash, $c->wakes, $c->depth, $state, $reason, $exitCode, $c->lifeSeconds, $c->startedAt, $c->endedAt ?? new DateTimeImmutable(), $path, $delivered, $c->machineId);
    }
}
