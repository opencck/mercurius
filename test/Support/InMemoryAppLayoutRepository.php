<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\AppLayoutRepository;

final class InMemoryAppLayoutRepository implements AppLayoutRepository {
    /** @var array<string, array{layout: string, schema: int, version: int}> */
    private array $rows = [];

    public function get(int $memberId, int $projectKey): ?array {
        return $this->rows[$memberId . ':' . $projectKey] ?? null;
    }

    public function put(int $memberId, int $projectKey, string $layout, int $schema): int {
        $key = $memberId . ':' . $projectKey;
        $version = ($this->rows[$key]['version'] ?? 0) + 1;
        $this->rows[$key] = ['layout' => $layout, 'schema' => $schema, 'version' => $version];
        return $version;
    }
}
