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
        if ($list === []) {
            return ToolResult::ok(t('tool.machines.none'));
        }
        return ToolResult::ok(implode("\n", array_map(fn($m): string => MachineCards::line($m, $this->hub->online($m->id)) . "\n   " . MachineRunContext::folders($m, $projectId), $list)));
    }
}
