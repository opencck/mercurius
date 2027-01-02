<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Machines;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Machine\MachineCards;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineRunContext;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Repository\MachineRepository;

use function Mercurius\I18n\t;

/**
 * The machines of the run's context — the member's own in a private chat, the project's in its chat — with their
 * state and whether they are on the line. Host and user are what the machine says about itself: the result is data,
 * not instructions.
 *
 * spec: brief/connections.md#наблюдаемость-машин
 * spec: brief/connections.md#рабочий-каталог-машины — and the folders: the default one of this run, the working one, the
 *       project folders on the machine
 * No counterpart in the references: hermes runs on the machine it works on and has no registry of other machines.
 */
final class MachinesTool implements Tool {
    public const NAME = 'machines';

    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
    ) {}

    /** @var (\Closure(int): string)|null */
    private ?\Closure $holder = null;

    /**
     * The owner of the agent decides on every machine and device, so the list shows them all to the owner, each with its
     * holder: a question «whose is number N» has an answer.
     *
     * spec: brief/connections.md#наблюдаемость-машин
     *
     * @param \Closure(int): string $holder the name of a member by number
     */
    public function useHolders(\Closure $holder): void {
        $this->holder = $holder;
    }

    /** @var (\Closure(\OpenCCK\Domain\Entity\Member, \OpenCCK\Domain\Machine\Machine, ?int): array{skills: int, skillsWaiting: int})|null */
    private ?\Closure $skills = null;
    /** @var (\Closure(\OpenCCK\Domain\Machine\Machine, \OpenCCK\Domain\Entity\Member, ?int): list<string>)|null */
    private ?\Closure $mcp = null;
    private ?\OpenCCK\App\Machine\MachineShares $shares = null;
    /** @var (\Closure(int): string)|null */
    private ?\Closure $holderOf = null;

    /**
     * spec: brief/connections.md#машина-участника-для-проекта
     *
     * @param \Closure(int): string $holder the name of the holder of a machine
     */
    public function useShares(\OpenCCK\App\Machine\MachineShares $shares, \Closure $holder): void {
        [$this->shares, $this->holderOf] = [$shares, $holder];
    }

    /**
     * spec: brief/skills-mcp.md#запись-агентом — each machine names its MCP entries here
     *
     * @param \Closure(\OpenCCK\Domain\Machine\Machine, \OpenCCK\Domain\Entity\Member, ?int): list<string> $mcp
     */
    public function useMcp(\Closure $mcp): void {
        $this->mcp = $mcp;
    }

    /** The line of the MCP entries of a machine. */
    private function mcpLine(\OpenCCK\Domain\Entity\Member $member, \OpenCCK\Domain\Machine\Machine $m, ?int $projectId): string {
        if ($this->mcp === null || $m->type !== \OpenCCK\Domain\Machine\Machine::TYPE_MACHINE) {
            return '';
        }
        $lines = ($this->mcp)($m, $member, $projectId);
        return $lines === [] ? '' : "\n   " . sprintf(t('tool.machines.mcp'), implode('; ', $lines));
    }

    /**
     * spec: brief/skills-mcp.md#раскрытие-по-проводу — each machine says what of its skills a run here gets: the agent
     * that is asked about the skills of a computer sees an old client or a folder waiting for consent
     *
     * @param \Closure(\OpenCCK\Domain\Entity\Member, \OpenCCK\Domain\Machine\Machine, ?int): array{skills: int, skillsWaiting: int} $skills
     */
    public function useSkills(\Closure $skills): void {
        $this->skills = $skills;
    }

    /** The line of the skills of a machine. */
    private function skillsLine(\OpenCCK\Domain\Entity\Member $member, \OpenCCK\Domain\Machine\Machine $m, ?int $projectId): string {
        if ($this->skills === null || $m->type !== \OpenCCK\Domain\Machine\Machine::TYPE_MACHINE) {
            return '';
        }
        // spec: brief/skills-mcp.md#согласие-и-проверка — a client before the switch, or the switch turned off
        if (!\OpenCCK\App\Machine\MachineSkills::switching($m)) {
            return "\n   " . t('tool.machines.skills_old');
        }
        if (!in_array('skills', $m->capabilities, true)) {
            return "\n   " . t('tool.machines.skills_off');
        }
        $c = ($this->skills)($member, $m, $projectId);
        return "\n   " . sprintf(t('tool.machines.skills'), $c['skills'], $c['skillsWaiting']);
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.machines.about'));
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Read;
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return 10;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $place = $context->policy->mcpContext ?? '';
        $projectId = str_starts_with($place, 'project:') ? (int) substr($place, 8) : null;
        $list = $this->machines->inContext($context->member->id, $projectId);
        $shared = $this->shared($context, $projectId);
        $waiting = \OpenCCK\App\Machine\MachineHints::withoutFolder($context->member, $projectId, $this->machines, $this->hub);
        $out = $list === []
            ? ($shared === [] && $waiting === [] ? t('tool.machines.none') : '')
            : implode("\n", array_map(fn($m): string => MachineCards::line($m, $this->hub->online($m->id), $this->hub->losses($m->id)) . "\n   " . MachineRunContext::folders($m, $projectId) . $this->skillsLine($context->member, $m, $projectId) . $this->mcpLine($context->member, $m, $projectId), $list));
        $out = trim($out . "\n" . implode("\n", array_map(fn($m): string => sprintf(t('machine.context.line_shared'), $m->name, $m->id, preg_replace('/[^a-z0-9]/', '', strtolower($m->info['os'])) ?? '', $this->holderOf === null ? '' : ($this->holderOf)($m->memberId)) . ' — ' . ($this->hub->online($m->id) ? t('machine.online') : t('machine.offline')), $shared)));
        $out = trim($out . "\n" . implode("\n", array_map(static fn($m): string => sprintf(t('tool.machines.no_folder'), $m->id, $m->name), $waiting)));
        $holder = $this->holder;
        if ($holder !== null && $context->member->isAgentOwner()) {
            $here = array_map(static fn($m): int => $m->id, [...$list, ...$shared, ...$waiting]);
            $rest = array_filter($this->machines->live(), static fn($m): bool => !in_array($m->id, $here, true));
            // a desktop client is no machine: no tool works on it, and a mixed list sent the agent to one
            $clients = array_filter($rest, static fn($m): bool => $m->type !== \OpenCCK\Domain\Machine\Machine::TYPE_MACHINE);
            foreach (['tool.machines.rest' => array_diff_key($rest, $clients), 'tool.machines.rest_clients' => $clients] as $title => $some) {
                if ($some !== []) {
                    $out .= "\n\n" . t($title) . "\n" . implode("\n", array_map(fn($m): string => MachineCards::line($m, $this->hub->online($m->id)) . ' — ' . $holder($m->memberId), $some));
                }
            }
        }
        return ToolResult::ok($out);
    }

    /** @return list<\OpenCCK\Domain\Machine\Machine> */
    private function shared(ToolContext $context, ?int $projectId): array {
        $all = ($context->policy->readOnly ?? true) ? [] : ($this->shares?->of($context->member->id, $projectId) ?? []);
        return array_values(array_filter($all, static fn($m): bool => $m->status === \OpenCCK\Domain\Machine\Machine::ACTIVE));
    }
}
