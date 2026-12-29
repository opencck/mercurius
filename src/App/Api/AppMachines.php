<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use OpenCCK\App\Machine\MachineControl;
use OpenCCK\App\Machine\MachineSkills;
use OpenCCK\App\Machine\MachineWatch;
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
     * @param (Closure(int): ?Member)|null $memberOf
     */
    public function __construct(
        private readonly MachineRepository $machines,
        private readonly ?MachineSkillRepository $skills,
        private readonly Closure $online,
        private readonly Closure $sees,
        private readonly Closure $holder,
        private readonly ?Closure $writes = null,
        private readonly ?MachineControl $control = null,
        private readonly ?Closure $memberOf = null,
        private readonly ?MachineWatch $watch = null,
    ) {}

    /**
     * The contexts a machine has a folder in: where it was connected and the projects a folder was chosen for.
     *
     * @return list<string>
     */
    public static function contextsOf(Machine $m): array {
        return array_values(array_unique([
            $m->projectId === null ? 'member:' . $m->memberId : 'project:' . $m->projectId,
            ...array_map(static fn(int $id): string => 'project:' . $id, array_keys($m->projectFolders)),
        ]));
    }

    /**
     * @return list<array<string, mixed>>
     * @throws AppChatError not_found — a context the member does not see
     */
    public function list(Member $m, string $context): array {
        if (preg_match('/^(member:(\d{1,10})|project:(\d{1,10})|global)$/D', $context, $x) !== 1 || !($this->sees)($m, $context)) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $project = ($x[3] ?? '') !== '' ? (int) $x[3] : null;
        $member = (int) ($x[2] ?? 0);
        // spec: brief/connections.md#список-машин-и-отзыв — every machine the context remembers, disconnected ones too
        $list = array_values(array_filter($this->machines->remembered(), fn(Machine $machine): bool => match (true) {
            $context === 'global' => $machine->projectId === null,
            $project !== null => $this->inProject($machine, $project),
            default => $machine->projectId === null && $machine->memberId === $member,
        }));
        if ($project !== null && $this->writes !== null && !($this->writes)($m, $project)) {
            // spec: brief/connections.md#права-и-принадлежность — a reader of a project reaches only a machine of their own
            $list = array_values(array_filter($list, static fn(Machine $machine): bool => $machine->memberId === $m->id));
        }
        // the newest of the disconnected ones are not lost behind the bound of the list: those on the line come first
        usort($list, fn(Machine $a, Machine $b): int => [$this->rank($a), $a->id] <=> [$this->rank($b), $b->id]);
        $rows = [];
        foreach (array_slice($list, 0, self::ROWS_MAX) as $machine) {
            $rows[] = $this->row($m, $machine, $project);
        }
        return $rows;
    }

    /** Whether a project remembers a machine: connected in it, or with its folder and a holder who writes in it. */
    private function inProject(Machine $machine, int $project): bool {
        if ($machine->projectId !== null) {
            return $machine->projectId === $project;
        }
        if (!isset($machine->projectFolders[$project]) && !in_array($project, $machine->blockedProjects, true)) {
            return false;
        }
        if ($this->writes === null || $this->memberOf === null) {
            return true;
        }
        // the client names the numbers of projects itself: a folder of one its holder does not write in counts for nothing
        $holder = ($this->memberOf)($machine->memberId);
        return $holder !== null && ($this->writes)($holder, $project);
    }

    private function rank(Machine $machine): int {
        return $machine->status === Machine::REVOKED ? 2 : (($this->online)($machine->id) ? 0 : 1);
    }

    /**
     * What a member does with a machine from the panel.
     *
     * spec: brief/connections.md#список-машин-и-отзыв
     *
     * @return array{ok: true}
     * @throws AppChatError not_found — the context or the machine is not the member's to act on
     */
    public function act(Member $m, string $context, int $id, string $action): array {
        $project = preg_match('/^project:(\d{1,10})$/D', $context, $x) === 1 ? (int) $x[1] : null;
        if ($this->control === null || !in_array($id, array_column($this->list($m, $context), 'id'), true) || $this->control->act($m, $id, $action, $project) === null) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        return ['ok' => true];
    }

    /** @throws AppChatError */
    private function watching(): MachineWatch {
        return $this->watch ?? throw new AppChatError(AppChatError::NOT_FOUND);
    }

    /** The project of a context the member sees, or null for one without; the right to look is checked by the view. */
    private function projectOf(Member $m, string $context): ?int {
        if (!($this->sees)($m, $context)) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        return preg_match('/^project:(\d{1,10})$/D', $context, $x) === 1 ? (int) $x[1] : null;
    }

    /**
     * The live screen and sound of a machine: what there is, a view opened, its next picture or sound, its end.
     *
     * spec: brief/connections.md#живой-экран-и-звук
     *
     * @return array<string, mixed>
     * @throws AppChatError
     */
    public function displays(Member $m, string $context, int $id): array {
        return $this->watching()->displays($m, $id, $this->projectOf($m, $context));
    }

    /**
     * @return array<string, mixed>
     * @throws AppChatError
     */
    public function open(Member $m, int $device, string $context, int $id, string $kind, string $target): array {
        return $this->watching()->open($m, $device, $id, $this->projectOf($m, $context), $kind, $target);
    }

    /**
     * @return array<string, mixed>
     * @throws AppChatError
     */
    public function next(Member $m, int $device, string $watch, int $after): array {
        return $this->watching()->next($m, $device, $watch, $after);
    }

    /** @return array{ok: true} */
    public function close(Member $m, int $device, string $watch): array {
        $this->watching()->close($m, $device, $watch);
        return ['ok' => true];
    }

    /**
     * @return array{ok: true}
     * @throws AppChatError
     */
    public function forgetWatcher(Member $m, int $id, int $member, string $kind): array {
        return $this->watching()->forget($m, $id, $member, $kind) ? ['ok' => true] : throw new AppChatError(AppChatError::NOT_FOUND);
    }

    /**
     * What of a machine this member may look at live, and for its holder — whom they let or refused for good.
     *
     * @return array{live: list<string>, asks: bool, watchers: list<array{member: int, name: string, kind: string, decision: string}>}
     */
    private function live(Member $m, Machine $machine, ?int $project): array {
        $way = $this->watch?->way($m, $machine, $project);
        $watchers = [];
        if ($this->watch !== null && $machine->memberId === $m->id) {
            foreach ($this->watch->watchers($machine) as $w) {
                $watchers[] = ['member' => $w['member'], 'name' => mb_substr(($this->holder)($w['member']), 0, 100), 'kind' => $w['kind'], 'decision' => $w['decision']];
            }
        }
        return ['live' => $way === null || !($this->online)($machine->id) ? [] : MachineWatch::offers($machine), 'asks' => $way === 'ask', 'watchers' => $watchers];
    }

    /** @return array<string, mixed> */
    private function row(Member $m, Machine $machine, ?int $project): array {
        $own = $machine->memberId === $m->id;
        $can = $this->control?->may($m, $machine, $project) ?? [];
        if ($machine->status === Machine::REVOKED && !$own && !$m->isAgentOwner()) {
            // of a disconnected machine of another member a project learns the number and the name, nothing more
            return ['id' => $machine->id, 'name' => mb_substr($machine->name, 0, 64), 'os' => '', 'status' => $machine->status, 'online' => false, 'holder' => mb_substr(($this->holder)($machine->memberId), 0, 100),
                'folder' => '', 'shares' => [], 'lastSeen' => null, 'can' => $can, 'blocked' => false, 'live' => [], 'asks' => false, 'watchers' => [], 'skills' => 0, 'skillsWaiting' => 0];
        }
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
            'shares' => $machine->status === Machine::REVOKED ? [] : array_values(array_intersect(['screen', 'audio', 'net', 'skills', 'mcp'], $machine->capabilities)),
            'lastSeen' => $machine->lastSeenAt,
            'can' => $can,
            'blocked' => $project !== null && in_array($project, $machine->blockedProjects, true),
        ] + $this->live($m, $machine, $project) + $this->skillCounts($machine, $project);
    }

    /**
     * How many skills of the machine a run here gets and how many wait (quarantine, not read, a client without the
     * switch of the skills).
     *
     * spec: brief/skills-mcp.md#согласие-и-проверка
     *
     * @return array{skills: int, skillsWaiting: int}
     */
    public function skillCounts(Machine $machine, ?int $project): array {
        if ($this->skills === null) {
            return ['skills' => 0, 'skillsWaiting' => 0];
        }
        $folders = MachineSkills::folders($machine);
        $here = [MachineSkills::WORK, ...($project === null ? [] : [MachineSkills::projectFolder($project)])];
        $given = 0;
        $waiting = 0;
        $shares = MachineSkills::shares($machine);
        foreach ($this->skills->of($machine->id) as $row) {
            if (!isset($folders[$row['folder']]) || !in_array($row['folder'], $here, true)) {
                continue;
            }
            if ($row['state'] === MachineSkills::OK && $shares) {
                $given++;
            } else {
                $waiting++;
            }
        }
        return ['skills' => $given, 'skillsWaiting' => $waiting];
    }
}
