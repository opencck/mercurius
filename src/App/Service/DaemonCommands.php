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

    /**
     * The daemons of one context for the client app, with the actions this member may take; null — the member does
     * not see that context.
     *
     * spec: brief/client-app.md#задания-и-службы-в-приложении
     *
     * @return list<array<string, mixed>>|null
     */
    public function rows(Member $member, string $context): ?array {
        if (preg_match('/^(member:\d{1,10}|project:\d{1,10}|global)$/D', $context) !== 1 || !$this->sees($member, $context)) {
            return null;
        }
        $manages = $this->manages($member, $context);
        $rows = [];
        foreach ($this->daemons->list($context) as $d) {
            $actions = !$manages ? [] : [
                ...($d->state === Daemon::RUNNING || $d->state === Daemon::WAITING ? ['stop', 'restart'] : ['start']),
                'delete',
            ];
            $rows[] = [
                'id' => $d->id, 'name' => $d->name, 'command' => mb_substr($d->command, 0, 600), 'state' => $d->state,
                'autostart' => $d->autostart, 'restart' => $d->restart, 'failures' => $d->failures, 'ports' => $d->ports,
                'note' => mb_substr($d->note, 0, 400), 'secrets' => array_values($d->secrets), 'actions' => $actions,
            ];
        }
        return $rows;
    }

    /**
     * An action on a daemon from the client app: the same rights as the command.
     *
     * @return array{ok: bool, text: string}|null null — no such daemon this member sees
     */
    public function act(Member $member, int $id, string $action): ?array {
        $daemon = $this->daemons->find($id);
        if ($daemon === null || !$this->sees($member, $daemon->context) || !in_array($action, ['start', 'stop', 'restart', 'delete'], true)) {
            return null;
        }
        $text = $this->handle($member, $action . ' ' . $id);
        $after = $this->daemons->find($id);
        $ok = $action === 'delete' ? $after === null : $after !== null && $this->manages($member, $daemon->context) && !str_contains($text, t('tool.daemon.not_yours'));
        return ['ok' => $ok, 'text' => mb_substr($text, 0, 2000)];
    }

    /** The end of the log of a daemon this member sees; null — none. */
    public function logOf(Member $member, int $id): ?string {
        $daemon = $this->daemons->find($id);
        return $daemon === null || !$this->sees($member, $daemon->context) ? null : $this->supervisor->log($daemon, 20_000);
    }

    /** @return list<Daemon> */
    public function all(): array {
        return $this->daemons->list(null);
    }
}
