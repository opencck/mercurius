<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Closure;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

/**
 * Machines of other members that serve a project: connected in the member's own context, with a folder chosen for the
 * project by the person at the machine. The client names the numbers of projects itself, so a folder counts only when
 * the holder writes in the project; it is shared with those who write there. Only the explorer, commands, files and the
 * screen know of them — skills, MCP, the network and the sound of such a machine stay its holder's.
 *
 * spec: brief/connections.md#машина-участника-для-проекта
 */
final class MachineShares {
    /** @param Closure(int, int): bool $writes whether a member, an active one, writes in a project */
    public function __construct(
        private readonly MachineRepository $machines,
        private readonly Closure $writes,
    ) {}

    /** @return list<Machine> */
    public function of(int $memberId, ?int $projectId): array {
        if ($projectId === null || !($this->writes)($memberId, $projectId)) {
            return [];
        }
        return array_values(array_filter($this->others($memberId), fn(Machine $m): bool => isset($m->projectFolders[$projectId]) && ($this->writes)($m->memberId, $projectId)));
    }

    /** @return list<Machine> the machines of other members in their own contexts, for the owner of the agent */
    public function others(int $memberId): array {
        return array_values(array_filter($this->machines->live(), static fn(Machine $m): bool => $m->type === Machine::TYPE_MACHINE && $m->projectId === null && $m->memberId !== $memberId));
    }
}
