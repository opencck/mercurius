<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

use function Mercurius\I18n\t;

/**
 * What a run knows of the machines it can work on: one line per machine of its context that is on the line and that
 * the member reaches now — its name, system and default folder. Without it the agent does not know that "here" in
 * "make a game here" is a folder on a machine. The folders are the machine's own words, so the lines come as data.
 *
 * spec: brief/connections.md#рабочий-каталог-машины — the agent knows of the machine from the context of the run
 * ref: references/hermes-agent/gateway/session.py@e96221fa:L310-L387 (_PLATFORM_NOTES) — the session tells the model
 *      where it runs; here the places are machines of the member and they change between runs, so they come with the
 *      message of a run, not in the system prompt
 */
final class MachineRunContext {
    /** the longest folder a line shows: a path of the client may be 1024 bytes */
    private const FOLDER_SHOWN = 300;

    /** skills of one machine named in its line; more are counted */
    private const SKILLS_SHOWN = 15;
    /** the longest description of a skill a line shows */
    private const SKILL_DESCRIPTION = 80;

    /** @var (\Closure(Member, ?int): array<int, list<array{name: string, description: string}>>)|null */
    private ?\Closure $skillsOf = null;
    private ?MachineShares $shares = null;
    /** @var (\Closure(int): string)|null */
    private ?\Closure $holder = null;
    /** @var (\Closure(Machine, Member, ?int): list<string>)|null the names of the MCP entries of a machine a run reaches */
    private ?\Closure $mcpOf = null;

    /**
     * spec: brief/skills-mcp.md#запись-агентом — the MCP entries of a machine come next to its line, as its skills
     *
     * @param \Closure(Machine, Member, ?int): list<string> $mcpOf
     */
    public function useMcp(\Closure $mcpOf): void {
        $this->mcpOf = $mcpOf;
    }

    /**
     * spec: brief/connections.md#машина-участника-для-проекта
     *
     * @param \Closure(int): string $holder the name of the holder of a machine
     */
    public function useShares(MachineShares $shares, \Closure $holder): void {
        [$this->shares, $this->holder] = [$shares, $holder];
    }

    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
    ) {}

    /**
     * spec: brief/skills-mcp.md#раскрытие-по-проводу — the skills of a machine come next to its line, not in the prompt
     *
     * @param \Closure(Member, ?int): array<int, list<array{name: string, description: string}>> $skillsOf by machine, for
     *        a member in the context of a project (null — their own)
     */
    public function useSkills(\Closure $skillsOf): void {
        $this->skillsOf = $skillsOf;
    }

    /** The project of a run's context; null — the member's own. */
    public static function project(MemberPolicy $policy): ?int {
        $place = $policy->mcpContext ?? '';
        return str_starts_with($place, 'project:') ? (int) substr($place, 8) : null;
    }

    /**
     * Machines the member reaches in this run now: active, on the line, and — for a reader of a project — their own
     * (the rule of MachineTarget).
     *
     * @return list<Machine>
     */
    public function usable(Member $member, MemberPolicy $policy): array {
        return array_values(array_filter(
            $this->machines->inContext($member->id, self::project($policy)),
            fn(Machine $m): bool => $m->status === Machine::ACTIVE && $this->hub->reachable($m->id) && (!$policy->readOnly || $m->memberId === $member->id),
        ));
    }

    /**
     * The machines of the run; empty — no machine to work on. In a shared conversation (a group, a project chat) the
     * folders are not shown: they are paths on a member's computer, and the conversation is read by the others too;
     * the default folder still works for a command without a folder and a relative path. Nothing that changes by
     * itself is in a line: how many times the machine was lost and the state of its MCP are in the tool machines.
     *
     * spec: brief/agent-loop.md#объявления-изменений
     *
     * @return list<MachineLine>
     */
    public function lines(Member $member, MemberPolicy $policy, bool $shared = false): array {
        $project = self::project($policy);
        $lines = [];
        $skills = $this->skillsOf === null ? [] : ($this->skillsOf)($member, $project);
        foreach ($this->usable($member, $policy) as $m) {
            $folder = $m->defaultFolder($project);
            $text = match (true) {
                $folder === null => sprintf(t('machine.context.line_no_folder'), $m->name, $m->id, self::system($m)),
                $shared => sprintf(t('machine.context.line_hidden'), $m->name, $m->id, self::system($m)),
                default => sprintf(t('machine.context.line'), $m->name, $m->id, self::system($m), self::shown($folder)),
            };
            $text .= MachineCards::rights($m);
            $own = $skills[$m->id] ?? [];
            if ($own !== []) {
                $named = array_map(static fn(array $s): string => $s['name'] . ' — ' . (mb_strlen($s['description']) > self::SKILL_DESCRIPTION ? mb_substr($s['description'], 0, self::SKILL_DESCRIPTION - 1) . '…' : $s['description']), array_slice($own, 0, self::SKILLS_SHOWN));
                $more = count($own) - count($named);
                $text .= "\n" . sprintf(t('machine.context.skills'), implode('; ', $named)) . ($more > 0 ? sprintf(t('machine.context.skills_more'), $more) : '');
            }
            $mcp = $this->mcpOf === null ? [] : ($this->mcpOf)($m, $member, $project);
            if ($mcp !== []) {
                $text .= "\n" . sprintf(t('machine.context.mcp'), implode('; ', $mcp));
            }
            $lines[] = new MachineLine($m->id, $m->name, $text);
        }
        foreach ($policy->readOnly ? [] : ($this->shares?->of($member->id, $project) ?? []) as $m) {
            if ($m->status === Machine::ACTIVE && $this->hub->reachable($m->id)) {
                $lines[] = new MachineLine($m->id, $m->name, $this->sharedLine($m));
            }
        }
        return $lines;
    }

    /** A machine of another member: whose it is, and nothing of its paths, host and user. */
    private function sharedLine(Machine $m): string {
        return sprintf(t('machine.context.line_shared'), $m->name, $m->id, self::system($m), $this->holder === null ? '#' . $m->memberId : ($this->holder)($m->memberId));
    }

    /**
     * The folders of a machine for the tool machines and self_info: the default one of this run, the working folder and
     * the project folders the client named.
     */
    public static function folders(Machine $m, ?int $project): string {
        $default = $m->defaultFolder($project);
        if ($default === null) {
            return t('machine.folders.none');
        }
        $projects = [];
        foreach ($m->projectFolders as $id => $path) {
            $projects[] = sprintf('#%d %s', $id, self::shown($path));
        }
        return sprintf(
            t('machine.folders.line'),
            self::shown($default),
            $m->workingFolder === null ? '—' : self::shown($m->workingFolder),
            $projects === [] ? '—' : implode(', ', $projects),
        );
    }

    /** The system of a machine as a short word: what it said, letters and digits only. */
    private static function system(Machine $m): string {
        $os = preg_replace('/[^a-z0-9]/', '', strtolower($m->info['os'])) ?? '';
        return $os === '' ? '?' : $os;
    }

    /** A folder as a line shows it: cut, without the characters that would break the line. */
    private static function shown(string $path): string {
        $path = preg_replace('/[\p{C}]/u', '', $path) ?? '';
        return mb_strlen($path) > self::FOLDER_SHOWN ? mb_substr($path, 0, self::FOLDER_SHOWN) . '…' : $path;
    }
}
