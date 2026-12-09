<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use OpenCCK\App\Job\JobScheduler;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Repository\ApprovalRepository;
use OpenCCK\Domain\Repository\JobRepository;
use OpenCCK\Domain\Repository\PlaceStreamRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\ProjectRepository;

use function Mercurius\I18n\t;

/**
 * The owner's look at a member in one message: their private place and projects — jobs, rights and limits,
 * grants and bans, secrets by name, mailboxes, streams — and how to change each from the owner's own chat.
 *
 * spec: brief/participants.md#обзор-владельца-агента
 */
final class AgentOwnerOverview {
    private const JOBS = 20;

    public function __construct(
        private readonly MemberRepository $members,
        private readonly ProjectRepository $projects,
        private readonly JobRepository $jobs,
        private readonly PolicyService $policies,
        private readonly ApprovalRepository $approvals,
        private readonly JobScheduler $scheduler,
        private readonly ?Vault $vault = null,
        /** @var (\Closure(string): list<string>)|null the names of the mailboxes of a context */
        private readonly ?\Closure $mailboxes = null,
        private readonly ?PlaceStreamRepository $streams = null,
        private readonly ?ProjectPolicies $rights = null,
    ) {}

    public function show(Member $agentOwner, string $argument): string {
        if (!$agentOwner->isAgentOwner()) {
            return t('overview.owner_only');
        }
        $argument = trim($argument);
        if ($argument === '') {
            return $this->everyone();
        }
        $target = $this->find($argument);
        return $target === null ? sprintf(t('overview.no_one'), $argument) : $this->member($target);
    }

    private function everyone(): string {
        $lines = [t('overview.head_all')];
        foreach ($this->members->all() as $p) {
            $projects = count(array_filter($this->projects->all(200, $p->isAgentOwner() ? null : $p->id), static fn(Project $x): bool => $x->ownerId === ($p->isAgentOwner() ? null : $p->id)));
            $lines[] = sprintf(t('overview.line_all'), $p->id, $p->displayName ?? '—', $p->role->value, $projects, count($this->jobs->list($p->id)), count($this->approvals->grants($p->id)));
        }
        return implode("\n", $lines) . "\n\n" . t('overview.hint_all');
    }

    private function member(Member $sender): string {
        $policy = $this->policies->forMember($sender);
        $parts = [sprintf(t('overview.head'), $sender->displayName ?? '—', $sender->id, $sender->role->value, $sender->status->value)];
        $parts[] = sprintf(t('overview.rights'), $policy->tools === null ? t('overview.all_tools') : (string) count($policy->tools), $policy->run->maxTurns, $policy->run->tokenBudget, $policy->dailySpendUsd > 0 ? sprintf('$%.2f', $policy->dailySpendUsd) : '—');
        $jobs = array_slice($this->jobs->list($sender->id), 0, self::JOBS);
        $parts[] = t('overview.jobs') . ($jobs === [] ? ' —' : "\n" . implode("\n", array_map(fn(Job $j): string => '  ' . \OpenCCK\App\Agent\Tool\Projects\JobManageTool::line($j, $this->scheduler), $jobs)));
        $own = array_values(array_filter($this->projects->all(200, $sender->isAgentOwner() ? null : $sender->id), static fn(Project $p): bool => $p->ownerId === ($sender->isAgentOwner() ? null : $sender->id)));
        foreach ($own as $project) {
            $projectJobs = $this->jobs->ofProjects([$project->id]);
            $secrets = array_map(static fn(array $s): string => $s['name'] . '→' . $s['site'], $this->vault?->projectNames($project->id) ?? []);
            $mail = $this->mailboxes === null ? [] : ($this->mailboxes)(\OpenCCK\Domain\Agent\WorkContext::project($project->id));
            $parts[] = sprintf(t('overview.project'), $project->name, $project->id, $this->rights === null ? '—' : $this->rights->describe($project))
                . "\n  " . t('overview.jobs') . ($projectJobs === [] ? ' —' : "\n" . implode("\n", array_map(fn(Job $j): string => '    ' . \OpenCCK\App\Agent\Tool\Projects\JobManageTool::line($j, $this->scheduler), $projectJobs)))
                . "\n  " . sprintf(t('overview.project_rest'), $secrets === [] ? '—' : implode(', ', $secrets), $mail === [] ? '—' : implode(', ', $mail), count(array_filter($this->approvals->bans(), static fn(\OpenCCK\Domain\Agent\Ban $b): bool => $b->area === 'project:' . $project->id)));
        }
        $grants = $this->approvals->grants($sender->id);
        $bans = array_filter($this->approvals->bans(), static fn(\OpenCCK\Domain\Agent\Ban $b): bool => $b->memberId === $sender->id);
        $secrets = array_column($this->vault?->names($sender) ?? [], 'name');
        $mail = $this->mailboxes === null ? [] : ($this->mailboxes)(\OpenCCK\Domain\Agent\WorkContext::member($sender->id));
        $streams = array_map(static fn(\OpenCCK\Domain\Peer\PlaceStream $s): string => $s->title . ($s->subscribed ? ' ✓' : ''), $this->streams?->of($sender->id) ?? []);
        $parts[] = sprintf(
            t('overview.rest'),
            count($grants),
            count($bans),
            $secrets === [] ? '—' : implode(', ', $secrets),
            $mail === [] ? '—' : implode(', ', $mail),
            $streams === [] ? '—' : implode(', ', $streams),
        );
        $parts[] = t('overview.hint');
        return implode("\n\n", $parts);
    }

    /** A member by "#id", an id or a name. */
    private function find(string $named): ?Member {
        $id = ltrim($named, '#');
        if (ctype_digit($id)) {
            return $this->members->find((int) $id);
        }
        foreach ($this->members->all() as $p) {
            if (mb_strtolower((string) $p->displayName) === mb_strtolower($named)) {
                return $p;
            }
        }
        return null;
    }
}
