<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Agent\EffortScope;
use OpenCCK\Domain\Repository\ReasoningEffortRepository;

final class InMemoryReasoningEffortRepository implements ReasoningEffortRepository {
    /** @var array<string, array<string, string>> by scope, then by role */
    public array $efforts = [];

    public function get(EffortScope $scope): array {
        return $this->efforts[$scope->toString()] ?? [];
    }

    public function set(EffortScope $scope, string $role, ?string $effort): void {
        if ($effort === null) {
            unset($this->efforts[$scope->toString()][$role]);
            return;
        }
        $this->efforts[$scope->toString()][$role] = $effort;
    }
}
