<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\MachineWatcherRepository;

final class InMemoryMachineWatcherRepository implements MachineWatcherRepository {
    /** @var array<string, array{machine: int, member: int, kind: string, decision: 'always'|'never'}> */
    private array $rows = [];

    public function decision(int $machineId, int $memberId, string $kind): ?string {
        return $this->rows[$machineId . ':' . $memberId . ':' . $kind]['decision'] ?? null;
    }

    public function decide(int $machineId, int $memberId, string $kind, string $decision): void {
        $this->rows[$machineId . ':' . $memberId . ':' . $kind] = ['machine' => $machineId, 'member' => $memberId, 'kind' => $kind, 'decision' => $decision];
    }

    public function forget(int $machineId, int $memberId, string $kind): bool {
        $key = $machineId . ':' . $memberId . ':' . $kind;
        $had = isset($this->rows[$key]);
        unset($this->rows[$key]);
        return $had;
    }

    public function of(int $machineId): array {
        $out = [];
        foreach ($this->rows as $r) {
            if ($r['machine'] === $machineId) {
                $out[] = ['member' => $r['member'], 'kind' => $r['kind'], 'decision' => $r['decision']];
            }
        }
        return $out;
    }
}
