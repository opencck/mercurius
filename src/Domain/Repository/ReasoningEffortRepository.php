<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Agent\EffortScope;

/**
 * The efforts of thinking the owner set for the roles in a context, over the settings of the roles.
 *
 * spec: brief/models.md#усилие-мышления
 */
interface ReasoningEffortRepository {
    /** @return array<string, string> the effort by role */
    public function get(EffortScope $scope): array;

    /** null — the override of the role is lifted */
    public function set(EffortScope $scope, string $role, ?string $effort): void;
}
