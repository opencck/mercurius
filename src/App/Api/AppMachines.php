<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use OpenCCK\App\Machine\MachineSkills;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MachineSkillRepository;

/**
 * The machines of a context for the client app: the member's own (a private context), those of a project and the
 * member's own with a folder of that project (a project), or every machine outside projects (the global context, for
 * the owner of the agent). A row says whether the machine is on the line, what is shared, its default folder (only
 * to its holder: it is a path on their computer) and how many of its skills are given and how many wait. Who sees a
 * context is the rule of jobs; the panel only reads — machines are connected and revoked where they always were.
 *
 * spec: brief/client-app.md#задания-и-службы-в-приложении
 */
final class AppMachines {
    private const ROWS_MAX = 50;
    private const FOLDER_MAX = 300;

    /**
     * @param Closure(int): bool $online whether a machine is on the line
     * @param Closure(Member, string): bool $sees whether a member sees a context
     * @param Closure(int): string $holder the name of a member, as lists show it
     * @param (Closure(Member, int): bool)|null $writes whether a member has the write level in a project; null — everyone who sees it
     */
    public function __construct(
        private readonly MachineRepository $machines,
        private readonly ?MachineSkillRepository $skills,
        private readonly Closure $online,
        private readonly Closure $sees,
        private readonly Closure $holder,
        private readonly ?Closure $writes = null,
    ) {}

    /**
     * @return list<array<string, mixed>>
     * @throws AppChatError not_found — a context the member does not see
     */
    public function list(Member $m, string $context): array {
        if (preg_match('/^(member:(\d{1,10})|project:(\d{1,10})|global)$/D', $context, $x) !== 1 || !($this->sees)($m, $context)) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $project = ($x[3] ?? '') !== '' ? (int) $x[3] : null;
        $list = match (true) {
            $context === 'global' => array_values(array_filter($this->machines->live(), static fn(Machine $machine): bool => $machine->type === Machine::TYPE_MACHINE && $machine->projectId === null)),
            $project !== null => $this->machines->inContext($m->id, $project),
            default => $this->machines->inContext((int) ($x[2] ?? 0), null),
        };
        if ($project !== null && $this->writes !== null && !($this->writes)($m, $project)) {
            // spec: brief/connections.md#права-и-принадлежность — a reader of a project reaches only a machine of their own
            $list = array_values(array_filter($list, static fn(Machine $machine): bool => $machine->memberId === $m->id));
        }
        $rows = [];
        foreach (array_slice($list, 0, self::ROWS_MAX) as $machine) {
            $rows[] = $this->row($m, $machine, $project);
        }
        return $rows;
    }

    /** @return array<string, mixed> */
    private function row(Member $m, Machine $machine, ?int $project): array {
        $own = $machine->memberId === $m->id;
        $folder = $own ? $machine->defaultFolder($project) : null;
        return [
            'id' => $machine->id,
            'name' => mb_substr($machine->name, 0, 64),
            'os' => preg_replace('/[^a-z0-9]/', '', strtolower($machine->info['os'])) ?? '',
            'status' => $machine->status,
            'online' => ($this->online)($machine->id),
            'holder' => $own ? '' : mb_substr(($this->holder)($machine->memberId), 0, 100),
            // spec: brief/connections.md#рабочий-каталог-машины — a path of a member's computer is shown to them only
            'folder' => $folder === null ? '' : mb_substr((string) preg_replace('/[\p{C}]/u', '', $folder), 0, self::FOLDER_MAX),
            'shares' => array_values(array_intersect(['screen', 'audio', 'net', 'skills'], $machine->capabilities)),
            'lastSeen' => $machine->lastSeenAt,
        ] + $this->skillCounts($machine, $project);
    }

    /**
     * How many skills of the machine a run here gets and how many wait (quarantine, not read, no consent).
     *
     * spec: brief/skills-mcp.md#согласие-и-проверка
     *
     * @return array{skills: int, skillsWaiting: int}
     */
    private function skillCounts(Machine $machine, ?int $project): array {
        if ($this->skills === null) {
            return ['skills' => 0, 'skillsWaiting' => 0];
        }
        $folders = MachineSkills::folders($machine);
        $here = [MachineSkills::WORK, ...($project === null ? [] : [MachineSkills::projectFolder($project)])];
        $given = 0;
        $waiting = 0;
        $consent = [];
        foreach ($this->skills->of($machine->id) as $row) {
            if (!isset($folders[$row['folder']]) || !in_array($row['folder'], $here, true)) {
                continue;
            }
            $consent[$row['folder']] ??= $this->skills->consent($machine->id, $row['folder'], MachineSkills::print($machine, $folders[$row['folder']]));
            if ($row['state'] === MachineSkills::OK && $consent[$row['folder']] === MachineSkills::YES) {
                $given++;
            } else {
                $waiting++;
            }
        }
        return ['skills' => $given, 'skillsWaiting' => $waiting];
    }
}
