<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

/**
 * What stands between a run in a project and a machine of its member: the machine is on the line, but the person has not
 * chosen a folder of this project on it. Without this the agent said there was no machine and sent a command to connect
 * the one connected already.
 *
 * spec: brief/connections.md#подсказка-о-папке-проекта
 */
final class MachineHints {
    /** @return list<Machine> the member's machines on the line without a folder of the project; outside a project — none */
    public static function withoutFolder(Member $member, ?int $projectId, MachineRepository $machines, MachineHub $hub): array {
        if ($projectId === null) {
            return [];
        }
        $here = array_map(static fn(Machine $m): int => $m->id, $machines->inContext($member->id, $projectId));
        return array_values(array_filter($machines->live(), static fn(Machine $m): bool => $m->memberId === $member->id && $m->type === Machine::TYPE_MACHINE
            && $m->status === Machine::ACTIVE && $hub->reachable($m->id) && !in_array($m->id, $here, true) && !isset($m->projectFolders[$projectId])));
    }
}
