<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\PolicyRepository;

final class InMemoryPolicyRepository implements PolicyRepository {
    /** @var array<int, array<string, mixed>> */
    public array $policies = [];

    public function find(int $memberId): ?array {
        return $this->policies[$memberId] ?? null;
    }

    public function save(int $memberId, array $overrides): void {
        $this->policies[$memberId] = $overrides;
    }
}
