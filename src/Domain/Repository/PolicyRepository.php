<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * Stored overrides of member policies.
 *
 * spec: brief/agent-loop.md#политика-участника
 */
interface PolicyRepository {
    /** @return array<string, mixed>|null overrides, or null when the member has none */
    public function find(int $memberId): ?array;

    /** @param array<string, mixed> $overrides */
    public function save(int $memberId, array $overrides): void;
}
