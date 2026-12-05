<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Self;

use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Machine\MachineCards;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\Domain\Repository\MachineRepository;

use function Mercurius\I18n\t;

/**
 * The topic machines of self_info: what a connected machine is and how one is connected, whether the entrance is on
 * (and which setting it lacks), the machines of the caller's context and whether they are on the line. Counted at the
 * call; host and user are the machine's own words, as in the tool machines.
 *
 * spec: brief/connections.md#наблюдаемость-машин
 */
final class MachinesTopic {
    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        /** the setting the entrance lacks (APP_URL, SECRETS_KEY); null — it is on */
        private readonly ?string $off,
    ) {}

    public function text(ToolContext $context): string {
        $state = $this->off === null ? t('self.machines.on') : sprintf(t('self.machines.off'), $this->off);
        $place = $context->policy->mcpContext ?? '';
        $projectId = str_starts_with($place, 'project:') ? (int) substr($place, 8) : null;
        $list = $this->machines->inContext($context->principal->id, $projectId);
        $lines = $list === [] ? t('tool.machines.none') : implode("\n", array_map(fn($m): string => MachineCards::line($m, $this->hub->online($m->id)), $list));
        return t('self.machines') . "\n\n" . $state . "\n\n" . $lines;
    }
}
