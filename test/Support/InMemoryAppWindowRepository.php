<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\AppWindowRepository;

final class InMemoryAppWindowRepository implements AppWindowRepository {
    /** @var array<int, array<string, array{data: string, sort: int}>> */
    private array $rows = [];

    public function list(int $memberId): array {
        $rows = $this->rows[$memberId] ?? [];
        uksort($rows, static fn(string $a, string $b): int => [$rows[$a]['sort'], $a] <=> [$rows[$b]['sort'], $b]);
        $out = [];
        foreach ($rows as $id => $row) {
            $out[] = ['id' => $id, 'data' => $row['data']];
        }
        return $out;
    }

    public function put(int $memberId, string $id, string $data, int $sort): void {
        $this->rows[$memberId][$id] = ['data' => $data, 'sort' => $sort];
    }

    public function remove(int $memberId, string $id): bool {
        $was = isset($this->rows[$memberId][$id]);
        unset($this->rows[$memberId][$id]);
        return $was;
    }
}
