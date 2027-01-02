<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Self;

use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineRunContext;
use OpenCCK\Domain\Repository\MachineRepository;

use function Mercurius\I18n\t;

/**
 * The topic machines of self_info: what a connected machine is and how one is connected, whether the entrance is on
 * (and which setting it lacks), the machines of the caller's context and whether they are on the line. Counted at the
 * call. Host and user are the machine's own words: they are left to the tool machines, whose answer is outside data.
 *
 * spec: brief/connections.md#наблюдаемость-машин
 * spec: brief/connections.md#рабочий-каталог-машины — the folders too; they are the machine's words, so they come as data
 */
final class MachinesTopic {
    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        /** the setting the entrance lacks (APP_URL, SECRETS_MASTER_KEY); null — it is on */
        private readonly ?string $off,
    ) {}

    public function text(ToolContext $context): string {
        $state = $this->off === null ? t('self.machines.on') : sprintf(t('self.machines.off'), $this->off);
        $place = $context->policy->mcpContext ?? '';
        $projectId = str_starts_with($place, 'project:') ? (int) substr($place, 8) : null;
        $list = $this->machines->inContext($context->member->id, $projectId);
        // only the cleaned name, the OS and the state: host and user are the machine's own words, and self_info is not
        // read as outside data — they come through the tool machines, which is
        $waiting = \OpenCCK\App\Machine\MachineHints::withoutFolder($context->member, $projectId, $this->machines, $this->hub);
        $lines = $list === [] && $waiting === [] ? t('tool.machines.none') : implode("\n", array_map(fn($m): string => sprintf(
            '%d. %s — %s/%s; %s, %s',
            $m->id,
            $m->name,
            preg_replace('/[^a-z0-9]/', '', strtolower($m->info['os'])) ?? '',
            preg_replace('/[^a-z0-9]/', '', strtolower($m->info['arch'])) ?? '',
            t('machine.status.' . $m->status),
            $this->hub->online($m->id) ? t('machine.online') : t('machine.offline'),
        ), $list));
        $lines = trim($lines . "\n" . implode("\n", array_map(static fn($m): string => sprintf(t('tool.machines.no_folder'), $m->id, $m->name), $waiting)));
        $folders = implode("\n", array_map(static fn($m): string => sprintf('#%d: %s', $m->id, MachineRunContext::folders($m, $projectId)), $list));
        return t('self.machines') . "\n\n" . $state . "\n\n" . $lines . ($list === [] ? '' : "\n\n" . UntrustedWrapper::wrap('machines', $folders));
    }
}
