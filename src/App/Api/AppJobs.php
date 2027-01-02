<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\NullCancellation;
use DateTimeImmutable;
use InvalidArgumentException;
use OpenCCK\App\Agent\Tool\Projects\JobManageTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Job\JobQuestions;
use OpenCCK\App\Job\MessageFilter;
use OpenCCK\App\Job\Scheduler;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Job\Schedule;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Domain\Repository\JobRepository;
use OpenCCK\Domain\Repository\ProjectRepository;

use function Mercurius\I18n\t;

/**
 * The jobs of the client app: the contexts a member sees jobs in, the list of a context with what a person needs to
 * judge a job, and the actions on it — by the rights of job_manage, which does them.
 *
 * spec: brief/client-app.md#задания-и-службы-в-приложении
 */
final class AppJobs {
    public const ACTIONS = ['pause', 'resume', 'run_now', 'unask', 'cancel'];
    private const ROWS_MAX = 200;
    private const RESULT_MAX = 400;

    public function __construct(
        private readonly JobRepository $jobs,
        private readonly Scheduler $scheduler,
        private readonly JobManageTool $manage,
        private readonly ?ProjectRepository $projects = null,
        private readonly ?JobQuestions $questions = null,
    ) {}

    /**
     * The contexts of jobs a member sees: their own, the shared one for the owner of the agent, the projects they
     * work with.
     *
     * @return list<array{id: string, title: string}>
     */
    public function contexts(Member $m): array {
        $items = [['id' => 'member:' . $m->id, 'title' => t('app.jobs.personal')]];
        if ($m->isAgentOwner()) {
            $items[] = ['id' => 'global', 'title' => t('app.jobs.global')];
        }
        foreach ($this->projects?->all(self::ROWS_MAX, $m->isAgentOwner() ? null : $m->id) ?? [] as $project) {
            $items[] = ['id' => 'project:' . $project->id, 'title' => $project->name];
        }
        return $items;
    }

    /** Whether a member sees a context: a bad or foreign one is not found. */
    public function sees(Member $m, string $context): bool {
        if ($context === 'member:' . $m->id) {
            return true;
        }
        if ($context === 'global') {
            return $m->isAgentOwner();
        }
        return preg_match('~^project:(\d+)$~', $context, $x) === 1 && $this->level($m, (int) $x[1]) !== null;
    }

    /**
     * The jobs of a context, newest first.
     *
     * @return array{context: string, items: list<array<string, mixed>>}
     */
    public function list(Member $m, string $context): array {
        if (!$this->sees($m, $context)) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $list = match (true) {
            $context === 'global' => array_values(array_filter($this->jobs->list(null), static fn(Job $j): bool => $j->projectId === null)),
            str_starts_with($context, 'project:') => $this->jobs->ofProjects([(int) substr($context, 8)]),
            default => array_values(array_filter($this->jobs->list($m->id), static fn(Job $j): bool => $j->projectId === null)),
        };
        $items = [];
        $list = array_slice($list, 0, self::ROWS_MAX);
        $ids = array_map(static fn(Job $j): int => $j->id, $list);
        $since = new DateTimeImmutable('-24 hours');
        $day = $this->log === null ? [] : $this->log->day($ids, $since);
        $all = $this->log !== null && $m->isAgentOwner() && $day !== [] ? $this->log->agentTokens($since) : 0;
        $held = $this->jobs->heldCounts($ids);
        foreach ($list as $job) {
            $d = $day[$job->id] ?? null;
            $items[] = $this->row($m, $job) + [
                // spec: brief/client-app.md#задания-и-службы-в-приложении — beside what released clients read
                'day' => $d === null ? null : $d + ['share' => $all > 0 ? round(100.0 * (float) $d['tokens'] / (float) $all, 1) : null],
                'held' => $held[$job->id] ?? null,
            ];
        }
        return ['context' => $context, 'items' => $items];
    }

    /**
     * Who is told a job changed: whoever sees its context.
     */
    public function seesJob(Member $m, Job $job): bool {
        if ($m->isAgentOwner()) {
            return true;
        }
        return $job->projectId === null ? $job->memberId === $m->id : $this->level($m, $job->projectId) !== null;
    }

    /**
     * An action on a job, done by job_manage with the rights of the member: the same checks as when the agent is asked.
     *
     * @return array{ok: bool, text: string}
     */
    public function act(Member $m, int $id, string $action): array {
        $job = $this->jobs->find($id);
        if ($job === null || !$this->seesJob($m, $job)) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        if (!in_array($action, self::ACTIONS, true) || !$this->mayAct($m, $job)) {
            throw new AppChatError(AppChatError::FORBIDDEN);
        }
        $result = $this->manage->execute(['action' => $action, 'id' => $id], new ToolContext(0, 0, $m, new NullCancellation()));
        return ['ok' => !$result->isError, 'text' => $result->content];
    }

    private ?\OpenCCK\Domain\Repository\JobRunRepository $log = null;

    /** spec: brief/scheduler.md#журнал-запусков-заданий */
    public function useRunLog(\OpenCCK\Domain\Repository\JobRunRepository $log): void {
        $this->log = $log;
    }

    public function keepsRuns(): bool {
        return $this->log !== null;
    }

    /**
     * The last runs of a job a member sees, newest first: for a person, so the results are shown as they are.
     *
     * spec: brief/scheduler.md#журнал-запусков-заданий
     *
     * @return array{items: list<array{number: int, at: string, outcome: string, tokens: int, result: string, actions: string, report: string}>}
     */
    public function runs(Member $m, int $id): array {
        $job = $this->jobs->find($id);
        if ($job === null || !$this->seesJob($m, $job) || $this->log === null) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $items = [];
        foreach ($this->log->list([$job->id], new DateTimeImmutable('-90 days'), new DateTimeImmutable('+1 minute'), 30) as $run) {
            $items[] = [
                'number' => $run->number,
                'at' => $run->startedAt->format(DateTimeImmutable::ATOM),
                'outcome' => $run->outcome,
                'tokens' => $run->tokens,
                // a released client shows the result only: the actions stand at its end too
                'result' => mb_substr(trim($run->result), 0, self::RESULT_MAX) . ($run->actions === '' ? '' : "\n" . mb_substr(sprintf(t('tool.job_manage.runs_actions'), $run->actions), 0, 180)),
                'actions' => $run->actions,
                // the result alone: a client that shows the actions in a line of their own
                'report' => mb_substr(trim($run->result), 0, self::RESULT_MAX),
            ];
        }
        return ['items' => $items];
    }

    /** As job_manage: whoever set it, the owner of the agent, a member of its project with write. */
    private function mayAct(Member $m, Job $job): bool {
        if ($m->isAgentOwner() || $job->memberId === $m->id) {
            return true;
        }
        return $job->projectId !== null && $this->level($m, $job->projectId)?->atLeast(ProjectLevel::Write) === true;
    }

    private function level(Member $m, int $projectId): ?ProjectLevel {
        $project = $this->projects?->find($projectId);
        return $project?->levelOf($m, $this->projects?->memberLevel($project->id, $m->id));
    }

    /** @return array<string, mixed> */
    private function row(Member $m, Job $job): array {
        try {
            $when = Schedule::parse($job->schedule)->describe();
        } catch (InvalidArgumentException) {
            $when = $job->schedule;
        }
        $question = $this->questions?->waits($job->id);
        $state = match (true) {
            $job->status === Job::DONE => 'done',
            $question !== null => 'waiting',
            $job->status === Job::PAUSED => 'paused',
            default => 'active',
        };
        $may = $this->mayAct($m, $job);
        $actions = !$may || $job->status === Job::DONE ? [] : array_values(array_filter([
            $job->status === Job::ACTIVE ? 'pause' : 'resume',
            $job->status === Job::ACTIVE && !$job->byEvent() && !$job->byMessage() ? 'run_now' : null,
            $question !== null ? 'unask' : null,
            'cancel',
        ]));
        $zone = $this->scheduler->zoneOf($job);
        return [
            'id' => $job->id,
            'title' => $job->title,
            'schedule' => $when,
            'state' => $state,
            'next' => $job->nextRunAt?->setTimezone($zone)->format(DateTimeImmutable::ATOM),
            'zone' => $zone->getName(),
            'runs' => $job->runs,
            'result' => $job->lastResult === null ? null : mb_substr(trim($job->lastResult), 0, self::RESULT_MAX),
            'place' => Scheduler::destination($job),
            'mode' => $job->noModel ? 'report' : 'model',
            'onChange' => $job->onChange,
            'check' => $job->check === '' ? null : mb_substr($job->check, 0, 300),
            'tokens' => $job->tokenBudget > 0 ? $job->tokenBudget : null,
            'filter' => $job->byMessage() ? MessageFilter::stored($job->messageFilter)->describe() : null,
            'question' => $question === null ? null : [
                'id' => $question->id,
                'text' => mb_substr($question->text, 0, 300),
                'until' => $question->deadline?->setTimezone($zone)->format(DateTimeImmutable::ATOM),
            ],
            'actions' => $actions,
        ];
    }
}
