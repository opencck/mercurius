<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\AppSidebarNodeRepository;

final class InMemoryAppSidebarNodeRepository implements AppSidebarNodeRepository {
    /** @var array<int, array{nodes: string, version: int}> */
    private array $rows = [];

    public function get(int $memberId): ?array {
        return $this->rows[$memberId] ?? null;
    }

    public function put(int $memberId, string $nodes): int {
        $version = ($this->rows[$memberId]['version'] ?? 0) + 1;
        $this->rows[$memberId] = ['nodes' => $nodes, 'version' => $version];
        return $version;
    }
}
