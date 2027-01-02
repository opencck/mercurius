<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Sandbox;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Sandbox\BackgroundCommands;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\BackgroundCommand;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\WorkContext;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Domain\Repository\ProjectRepository;

use function Mercurius\I18n\t;

/**
 * The background commands of the context of the run: what runs, waiting for one, its output, stopping it. It starts, repeats
 * and changes nothing, and writes nothing to a command: an approval of a command is not one of another.
 *
 * spec: brief/agent-loop.md#фоновые-команды
 * ref: references/hermes-agent/tools/process_registry.py@e96221fa:L1995, L2022, L2127 (poll, read_log, kill_process) — the same
 *      set of actions; no writing to stdin, and access by the context and the author, not by a session
 */
final class BackgroundCommandTool implements Tool {
    public const NAME = 'background_command';
    private const LOG_BYTES = 8000;
    /** seconds left of a call for the answer */
    private const MARGIN = 8;

    public function __construct(
        private readonly BackgroundCommands $commands,
        private readonly ?ProjectRepository $projects = null,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.background_command.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['list', 'wait', 'log', 'stop']],
                'id' => ['type' => 'integer', 'minimum' => 1],
                'seconds' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 600, 'description' => t('tool.background_command.seconds')],
                'bytes' => ['type' => 'integer', 'minimum' => 100, 'maximum' => 50_000, 'description' => t('tool.background_command.bytes')],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return Args::string($args, 'action') === 'stop' ? DangerClass::Write : DangerClass::Read;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 600;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $action = Args::string($args, 'action') ?? 'list';
        $where = DaemonTool::contextOf($context);
        if ($action === 'list') {
            $lines = array_map(fn(BackgroundCommand $c): string => $this->commands->line($c, $this->sees($c, $context)), $this->commands->in($where));
            return ToolResult::ok($lines === [] ? t('tool.background_command.none') : implode("\n", $lines));
        }
        $id = Args::int($args, 'id') ?? 0;
        $command = $this->commands->find($id);
        // a number of another context is no different from one that does not exist
        if ($command === null || $command->context !== $where) {
            return ToolResult::error(sprintf(t('tool.background_command.unknown'), $id));
        }
        $may = $action === 'stop' ? $this->stops($command, $context->member) : $this->sees($command, $context);
        if (!$may) {
            return ToolResult::error(sprintf(t('tool.background_command.not_yours'), $id));
        }
        try {
            $result = match ($action) {
                'wait' => $this->commands->await($command, $this->waiting(Args::int($args, 'seconds'), $context), $context),
                'log' => $this->commands->log($command, Args::int($args, 'bytes') ?? self::LOG_BYTES, $context->cancellation),
                'stop' => $command->state === BackgroundCommand::RUNNING
                    ? ToolResult::ok($this->commands->line($this->commands->stop($command), $this->sees($command, $context)))
                    : ToolResult::error(sprintf(t('tool.background_command.over'), $id)),
                default => ToolResult::error(t('tool.daemon.bad_action')),
            };
        } catch (SandboxFailure $e) {
            return ToolResult::error($e->getMessage());
        }
        // what the run that began it had read may be in its output
        return new ToolResult($result->content, $result->isError, $result->step, outside: $action === 'stop' ? null : $this->commands->outsideOf($command));
    }

    /** As long as was asked, and never past the term of the call. */
    private function waiting(?int $asked, ToolContext $context): int {
        $limit = $context->seconds ?? 120;
        return max(1, min($asked ?? 120, $limit - min(self::MARGIN, intdiv($limit, 2))));
    }

    /** The text of a command and its output: the author, and the owners of the agent in their shared context. */
    private function sees(BackgroundCommand $command, ToolContext $context): bool {
        return BackgroundCommands::sees($command, $context->member);
    }

    /** Whether a member may stop a command: whoever reads it, and in a project — who may change its files. */
    public function stops(BackgroundCommand $command, Member $member): bool {
        if (BackgroundCommands::sees($command, $member)) {
            return true;
        }
        if (preg_match('/^project:(\d+)$/D', $command->context, $m) !== 1) {
            return false;
        }
        $project = $this->projects?->find((int) $m[1]);
        return $project?->levelOf($member, $this->projects?->memberLevel($project->id, $member->id))?->atLeast(ProjectLevel::Write) === true;
    }
}
