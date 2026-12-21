<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use OpenCCK\App\Agent\Tool\Sandbox\DaemonTool;
use OpenCCK\App\Daemon\DaemonSupervisor;
use OpenCCK\Domain\Agent\WorkContext;
use OpenCCK\Domain\Daemon\Daemon;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Domain\Repository\DaemonRepository;
use OpenCCK\Domain\Repository\ProjectRepository;

use function Mercurius\I18n\t;

/**
 * /daemons: the daemons a member sees — their own, those of their projects, the shared ones for the owners of the
 * agent — and starting, stopping, restarting, the log and deleting by number. Making a daemon or changing its
 * command is the agent's, with a card.
 *
 * spec: brief/agent-loop.md#службы-песочницы
 */
final class DaemonCommands {
    private const LOG_BYTES = 3000;

    public function __construct(
        private readonly DaemonRepository $daemons,
        private readonly DaemonSupervisor $supervisor,
        private readonly ?ProjectRepository $projects = null,
    ) {}

    public function handle(Member $member, string $argument): string {
        $parts = preg_split('~\s+~', trim($argument)) ?: [];
        $action = $parts[0] ?? '';
        if ($action === '' || $action === 'list') {
            return $this->list($member);
        }
        $daemon = isset($parts[1]) && ctype_digit($parts[1]) ? $this->daemons->find((int) $parts[1]) : null;
        if (!in_array($action, ['start', 'stop', 'restart', 'log', 'delete'], true) || $daemon === null || !$this->sees($member, $daemon->context)) {
            return t('daemon.command.usage');
        }
        if ($action === 'log') {
            $log = $this->supervisor->log($daemon, self::LOG_BYTES);
            return $log === '' ? t('tool.daemon.log_empty') : "```\n" . str_replace('```', "'''", $log) . "\n```";
        }
        if (!$this->manages($member, $daemon->context)) {
            return t('tool.daemon.not_yours');
        }
        if ($action === 'delete') {
            $this->supervisor->remove($daemon);
            return sprintf(t('tool.daemon.deleted'), $daemon->name);
        }
        $outcome = match ($action) {
            'start' => $this->supervisor->start($daemon),
            'stop' => $this->supervisor->stop($daemon),
            default => $this->supervisor->restart($daemon),
        };
        return is_string($outcome) ? $outcome : DaemonTool::line($outcome);
    }

    private function list(Member $member): string {
        $lines = [];
        foreach ($this->daemons->list(null) as $daemon) {
            if ($this->sees($member, $daemon->context)) {
                $lines[] = sprintf('#%d %s — %s', $daemon->id, $this->contextName($daemon->context), DaemonTool::line($daemon));
            }
        }
        return $lines === [] ? t('daemon.command.none') : implode("\n", $lines) . "\n\n" . t('daemon.command.hint');
    }

    private function sees(Member $member, string $context): bool {
        if ($member->isAgentOwner()) {
            return true;
        }
        if ($context === WorkContext::member($member->id)) {
            return true;
        }
        return preg_match('/^project:(\d+)$/D', $context, $m) === 1 && $this->level($member, (int) $m[1]) !== null;
    }

    private function manages(Member $member, string $context): bool {
        if ($context === WorkContext::GLOBAL) {
            return $member->isAgentOwner();
        }
        if ($context === WorkContext::member($member->id)) {
            return true;
        }
        return preg_match('/^project:(\d+)$/D', $context, $m) === 1 && $this->level($member, (int) $m[1])?->atLeast(ProjectLevel::Write) === true;
    }

    private function level(Member $member, int $projectId): ?ProjectLevel {
        $project = $this->projects?->find($projectId);
        return $project?->levelOf($member, $this->projects?->memberLevel($project->id, $member->id));
    }

    private function contextName(string $context): string {
        if (preg_match('/^project:(\d+)$/D', $context, $m) === 1) {
            return sprintf(t('daemon.context.project'), $this->projects?->find((int) $m[1])->name ?? $m[1]);
        }
        return $context === WorkContext::GLOBAL ? t('daemon.context.global') : t('daemon.context.member');
    }

    /** @return list<Daemon> */
    public function all(): array {
        return $this->daemons->list(null);
    }
}
