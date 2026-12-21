<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\MachineSkillRepository;

final class InMemoryMachineSkillRepository implements MachineSkillRepository {
    /** @var array<int, array<string, list<array{folder: string, name: string, description: string, hint: string, sha256: string, size: int, files: int, state: string, reason: string}>>> */
    private array $rows = [];

    public function of(int $machineId): array {
        $out = [];
        $folders = $this->rows[$machineId] ?? [];
        ksort($folders);
        foreach ($folders as $rows) {
            foreach ($rows as $r) {
                $out[] = $r;
            }
        }
        return $out;
    }

    /** @param list<array{folder: string, name: string, description: string, hint: string, sha256: string, size: int, files: int, state: string, reason: string}> $rows */
    public function replace(int $machineId, string $folder, array $rows): void {
        usort($rows, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
        $this->rows[$machineId][$folder] = array_map(static fn(array $r): array => ['folder' => $folder] + $r, $rows);
    }

    public function keep(int $machineId, array $folders): void {
        $this->rows[$machineId] = array_intersect_key($this->rows[$machineId] ?? [], array_flip($folders));
    }

    public function forget(int $machineId): void {
        unset($this->rows[$machineId]);
    }
}
