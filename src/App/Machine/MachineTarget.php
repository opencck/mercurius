<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use OpenCCK\Domain\Agent\ParticipantPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

use function Mercurius\I18n\t;

/**
 * The machine a call names, as the run reaches it: by number or name among the machines of the run's context, allowed
 * and on the line. Fixed by its number before the card (Б20): the card, the grant and the call name the same machine.
 *
 * spec: brief/connections.md#команды-на-машине
 */
final class MachineTarget {
    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
    ) {}

    /**
     * @param array<string, mixed> $args the call's arguments
     * @return array<string, mixed>|string the arguments with the machine fixed, or why there is none
     */
    public function fix(array $args, string $asked, Member $principal, ParticipantPolicy $policy): array|string {
        $place = $policy->mcpContext ?? '';
        $projectId = str_starts_with($place, 'project:') ? (int) substr($place, 8) : null;
        $asked = trim($asked);
        $found = array_values(array_filter(
            $this->machines->inContext($principal->id, $projectId),
            static fn(Machine $m): bool => (string) $m->id === $asked || strcasecmp($m->name, $asked) === 0,
        ));
        if ($found === []) {
            return sprintf(t('tool.machine_run.not_found'), $asked);
        }
        if (count($found) > 1) {
            return sprintf(t('tool.machine_run.ambiguous'), $asked, implode(', ', array_map(static fn(Machine $m): string => '#' . $m->id, $found)));
        }
        $m = $found[0];
        // spec: brief/connections.md#права-и-принадлежность — a machine of a project is for its members with write: a
        //       reader of the project reaches only a machine of their own
        if ($policy->readOnly && $m->principalId !== $principal->id) {
            return sprintf(t('tool.machine_run.read_only'), $m->name, $m->id);
        }
        if ($m->status !== Machine::ACTIVE) {
            return sprintf(t('tool.machine_run.pending'), $m->name, $m->id);
        }
        if (!$this->hub->online($m->id)) {
            return sprintf(t('machine.console.not_online'), $m->name, $m->id);
        }
        return ['machine_id' => $m->id, 'machine_name' => $m->name, 'fingerprint' => $m->fingerprint, 'holder' => $m->principalId, 'caller' => $principal->id] + $args;
    }
}
