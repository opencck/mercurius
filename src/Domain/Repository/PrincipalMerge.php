<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;

/**
 * Two participants become one: everything the first holds passes to the second, the first is gone. All at once or
 * nothing; a record that would clash is renamed (a project, a key) or yields to the one the second already has.
 *
 * spec: brief/participants.md#связь-учётных-записей
 */
interface PrincipalMerge {
    /**
     * @param Role $role the role of the participant who stays: the higher of the two
     * @param MemberStatus $status active when either was
     * @return array{renamed: list<string>} what was renamed so nothing is lost: projects and keys, by their new names
     * @throws \InvalidArgumentException a participant is an agent, missing, or both are one
     */
    public function merge(int $from, int $into, Role $role, MemberStatus $status): array;
}
