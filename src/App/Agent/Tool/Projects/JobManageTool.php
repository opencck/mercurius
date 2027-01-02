<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Projects;

use DateTimeImmutable;
use InvalidArgumentException;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Job\HookFilter;
use OpenCCK\App\Job\Scheduler;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Job\Schedule;
use OpenCCK\Domain\Repository\JobRepository;

use function Mercurius\I18n\t;

/**
 * The jobs of the caller: the list, cancelling, a pause, resuming and a run now.
 *
 * spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов
 * ref: references/hermes-agent/cron/jobs.py@e96221fa:L2141-L2217 (pause_job, resume_job, trigger_job) — pause, resume and
 *      run now; here resuming counts the next run from now, so a slot missed while paused does not run at once
 */
final class JobManageTool implements Tool, \OpenCCK\App\Agent\Tool\ReadsOutside {
    public const NAME = 'job_manage';
    public const ACTIONS = ['list', 'runs', 'edit', 'cancel', 'pause', 'resume', 'run_now', 'trust', 'distrust', 'filter', 'model', 'to_project', 'unask'];
    private const RUNS_MAX = 60;
    private const RUN_RESULT = 300;
    private const PROMPT_MAX = 4000;

    public function __construct(
        private readonly JobRepository $jobs,
        private readonly Scheduler $scheduler,
        /** the projects jobs belong to; null — jobs belong to their members only */
        private readonly ?\OpenCCK\Domain\Repository\ProjectRepository $projects = null,
        /** the check of a job's text, as on creation; null — no editing */
        private readonly ?\Mercurius\Memory\Domain\ContentScreen $screen = null,
        /** the runs, to see whether the one editing the job had read outside data; null — not marked */
        private readonly ?\OpenCCK\Domain\Repository\RunRepository $runs = null,
        /** @var (\Closure(int): void)|null called with the id of a cancelled job: its grants end with it */
        private readonly ?\Closure $cancelled = null,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.job_manage.zadaniya_po_raspisaniyu_action_list')
            . t('tool.job_manage.edit_about') . ' ' . t('tool.job_manage.pause_priostanovit_resume_vozobnovit_run') . ' ' . t('tool.job_manage.filter_model') . ' ' . t('tool.job_manage.to_project_about') . ' ' . t('tool.job_manage.deliver_about') . ' ' . t('tool.job_manage.unask_about') . ' ' . t('tool.job_manage.runs_about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => self::ACTIONS],
                'id' => ['type' => 'integer', 'minimum' => 1],
                'filter' => ['type' => 'string', 'maxLength' => 500],
                'role' => ['type' => 'string', 'enum' => ['main', 'cheap']],
                'project' => ['type' => 'string', 'maxLength' => \OpenCCK\Domain\Project\Project::NAME_MAX],
                'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                'prompt' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::PROMPT_MAX],
                'schedule' => ['type' => 'string', 'minLength' => 4, 'maxLength' => 60, 'description' => t('tool.job_create.schedule_in')],
                // spec: brief/scheduler.md#место-итога-задания
                'deliver' => ['type' => 'string', 'enum' => ['default', 'here', 'private'], 'description' => t('tool.job_manage.deliver')],
                'member' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.job_manage.member')],
                // spec: brief/scheduler.md#журнал-запусков-заданий
                'from' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => t('tool.job_manage.runs_from')],
                'to' => ['type' => 'string', 'pattern' => '^\\d{4}-\\d{2}-\\d{2}$', 'description' => t('tool.job_manage.runs_to')],
                'results' => ['type' => 'boolean', 'description' => t('tool.job_manage.runs_results')],
            ] + JobCreateTool::runOptions(),
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — trusting the source of a job is the owner's, always by a card
        if (Args::string($args, 'action') === 'trust') {
            return DangerClass::Irreversible;
        }
        if (Args::string($args, 'action') === 'runs') {
            return DangerClass::Read;
        }
        return in_array(Args::string($args, 'action') ?? 'list', ['list'], true) && Args::int($args, 'id') === null ? DangerClass::Read : DangerClass::Write;
    }

    /**
     * The results of runs are what those runs wrote, and they may have read outside data: asking for them marks the
     * run. The counts and outcomes are the log's own, made by code.
     *
     * spec: brief/scheduler.md#журнал-запусков-заданий
     */
    public function readsOutside(array $args): bool {
        return Args::string($args, 'action') === 'runs' && ($args['results'] ?? false) === true;
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 10;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $id = Args::int($args, 'id');
        $action = Args::string($args, 'action') ?? ($id === null ? 'list' : 'cancel');
        // spec: brief/scheduler.md#список-заданий-в-запуске — a run of a job reads the jobs and changes none
        $own = $this->jobRunning($context);
        if ($own !== null && !in_array($action, ['list', 'runs'], true)) {
            return ToolResult::error(t('tool.job_manage.read_only_in_run'));
        }
        if ($action === 'runs') {
            return $this->runsOf($args, $context);
        }
        if ($action === 'list') {
            [$list, $mine] = $this->visible($context);
            // spec: brief/scheduler.md#место-итога-задания — the owner of the agent picks the jobs of a member or a project
            $filtered = $this->only($list, $args, $context);
            if (is_string($filtered)) {
                return ToolResult::error($filtered);
            }
            $list = $filtered;
            [$day, $total] = $this->day($list, $own === null && $context->member->isAgentOwner());
            $held = $this->jobs->heldCounts(array_map(static fn(Job $j): int => $j->id, $list));
            $lines = $total === '' ? [] : [$total];
            foreach ($list as $j) {
                $lines[] = self::line($j, $this->scheduler) . ($day[$j->id] ?? '')
                    . (isset($held[$j->id]) ? ' · ' . sprintf(t('tool.job_manage.held_line'), $held[$j->id]['count'], t('job.held.' . $held[$j->id]['reason'])) : '')
                    . ($own === null ? JobQuestionTool::line($this->questions?->waits($j->id)) : '');
            }
            // spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов — a one-off job that ran stays in the list for a day, with its outcome
            // In a run of a job: of what it sees only, and without the outcome — other runs wrote it, maybe after outside
            // data; the action runs gives it as data and marks the run
            $whose = match (true) {
                $own !== null => $own->projectId === null ? $own->memberId : 0,
                default => $context->member->isAgentOwner() ? null : $context->member->id,
            };
            foreach ($this->jobs->finished($whose, $mine, new DateTimeImmutable('-1 day')) as $job) {
                $lines[] = $own === null ? self::finishedLine($job) : sprintf(t('tool.job_manage.finished_bare'), $job->id, $job->title, $job->runs);
            }
            return ToolResult::ok($lines === [] ? t('tool.job_manage.zadaniy_net') : implode("\n", $lines));
        }
        $job = $id === null ? null : $this->jobs->find($id);
        if ($job === null || !$this->manages($job, $context->member) || ($job->status === Job::DONE && $job->runs === 0)) {
            return ToolResult::error(sprintf(t('tool.job_manage.zadaniya_net'), (int) $id));
        }
        // spec: brief/scheduler.md#завершение-задания-из-запуска — a job that ended goes on when a person says so
        if ($job->status === Job::DONE && $action === 'resume' && !str_starts_with($job->schedule, 'once:')) {
            return $this->resume($job);
        }
        if ($job->status === Job::DONE) {
            // a finished job is not "no such job": the answer says it ran and what came of it
            return ToolResult::ok(self::finishedLine($job));
        }
        if ($action === 'to_project') {
            return $this->toProject($job, $context, trim(Args::string($args, 'project') ?? ''));
        }
        if ($action === 'edit') {
            return $this->edit($job, $args, $context);
        }
        // spec: brief/scheduler.md#вопрос-задания — a pause and a cancel close the question of the job, unask withdraws it
        if (in_array($action, ['cancel', 'pause', 'unask'], true)) {
            $withdrawn = $this->questions?->withdraw($job->id);
            if ($action === 'unask') {
                return $withdrawn === null ? ToolResult::error(sprintf(t('tool.job_manage.no_question'), $job->id)) : ToolResult::ok(sprintf(t('tool.job_manage.unasked'), $withdrawn->id, $job->id));
            }
        }
        return match ($action) {
            'cancel' => $this->cancel($job),
            'pause' => $this->set($job, Job::PAUSED, t('tool.job_manage.priostanovleno')),
            'resume' => $this->resume($job),
            'run_now' => $this->runNow($job),
            'trust' => $this->trust($job, true, $context),
            'distrust' => $this->trust($job, false, $context),
            'filter' => $this->filter($job, Args::string($args, 'filter') ?? ''),
            'model' => $this->model($job, Args::string($args, 'role') ?? 'main'),
            default => ToolResult::error(t('tool.job_manage.neizvestnoe_deystvie') . $action),
        };
    }

    /**
     * The jobs a member sees: their own (every job, for the owner of the agent) and those of the projects they work with.
     *
     * spec: brief/scheduler.md#задания-проекта — the jobs of a project are seen by everyone who works with it
     * A run of a job of a project sees the jobs of that project, a run of any other job — those of its member.
     *
     * spec: brief/scheduler.md#список-заданий-в-запуске
     *
     * @return array{list<Job>, list<int>} the jobs and the projects the member works with
     */
    private function visible(ToolContext $context): array {
        $own = $this->jobRunning($context);
        if ($own !== null) {
            return $own->projectId === null ? [$this->jobs->list($own->memberId), []] : [$this->jobs->ofProjects([$own->projectId]), [$own->projectId]];
        }
        $member = $context->member;
        $list = $this->jobs->list($member->isAgentOwner() ? null : $member->id);
        $mine = [];
        if (!$member->isAgentOwner() && $this->projects !== null) {
            $mine = array_map(static fn(\OpenCCK\Domain\Project\Project $p): int => $p->id, $this->projects->all(100, $member->id));
            $seen = array_map(static fn(Job $j): int => $j->id, $list);
            foreach ($this->jobs->ofProjects($mine) as $job) {
                if (!in_array($job->id, $seen, true)) {
                    $list[] = $job;
                }
            }
        }
        return [$list, $mine];
    }

    /** The job whose run calls the tool; null — a conversation. A run whose job is gone counts as a job with nothing. */
    private function jobRunning(ToolContext $context): ?Job {
        $meta = $this->conversations?->meta($context->conversationId);
        $id = $meta === null ? null : Scheduler::jobOf($meta);
        return $id === null ? null : ($this->jobs->find($id) ?? new Job($id, 0, '', '', '', '', Schedule::EVENT, null, 0, null, Job::DONE));
    }

    private ?\OpenCCK\Domain\Repository\JobRunRepository $log = null;

    /** spec: brief/scheduler.md#журнал-запусков-заданий */
    public function useRunLog(\OpenCCK\Domain\Repository\JobRunRepository $log): void {
        $this->log = $log;
    }

    /**
     * The runs of the jobs a member sees, one job or all, within days: the counts first — made by code, so a report
     * does not count by itself — then the runs, newest first; their results only when asked.
     *
     * spec: brief/scheduler.md#журнал-запусков-заданий
     * ref: references/hermes-agent/cron/jobs.py@e96221fa (cron/output/<job>/<time>.md) — hermes keeps the output of each
     *      run as a file; here a row of the log, with the outcome and the tokens
     *
     * @param array<string, mixed> $args
     */
    private function runsOf(array $args, ToolContext $context): ToolResult {
        if ($this->log === null) {
            return ToolResult::error(t('tool.job_manage.runs_off'));
        }
        [$list] = $this->visible($context);
        $id = Args::int($args, 'id');
        if ($id !== null) {
            $list = array_values(array_filter($list, static fn(Job $j): bool => $j->id === $id));
            if ($list === []) {
                return ToolResult::error(sprintf(t('tool.job_manage.zadaniya_net'), $id));
            }
        }
        $filtered = $this->only($list, $args, $context);
        if (is_string($filtered)) {
            return ToolResult::error($filtered);
        }
        $list = $filtered;
        // a run in a project counts the jobs of that project unless it names others: a report of the project does not
        // see the personal jobs of the one it runs for
        if ($id === null && trim(Args::string($args, 'project') ?? '') === '' && preg_match('/^project:(\d+)$/', $context->policy->mcpContext ?? '', $m) === 1) {
            $list = array_values(array_filter($list, static fn(Job $j): bool => $j->projectId === (int) $m[1]));
        }
        $zone = $id !== null && $list !== [] ? $this->scheduler->zoneOf($list[0]) : $this->scheduler->zone($context->member->id);
        try {
            $from = new DateTimeImmutable((Args::string($args, 'from') ?? 'today') . ' 00:00', $zone);
            $to = (new DateTimeImmutable((Args::string($args, 'to') ?? Args::string($args, 'from') ?? 'today') . ' 00:00', $zone))->modify('+1 day');
        } catch (\Exception) {
            return ToolResult::error(t('tool.job_manage.runs_dates'));
        }
        if ($to <= $from) {
            return ToolResult::error(t('tool.job_manage.runs_dates'));
        }
        $titles = [];
        foreach ($list as $job) {
            $titles[$job->id] = $job->title;
        }
        $runs = $this->log->list(array_keys($titles), $from, $to, 1000);
        $count = array_count_values(array_map(static fn(\OpenCCK\Domain\Job\JobRun $r): string => $r->outcome, $runs));
        $of = static fn(string $outcome): int => $count[$outcome] ?? 0;
        $tokens = array_sum(array_map(static fn(\OpenCCK\Domain\Job\JobRun $r): int => $r->tokens, $runs));
        // by the run of the model, not by the outcome: a failed check and a job without the model called none
        $byModel = count(array_filter($runs, static fn(\OpenCCK\Domain\Job\JobRun $r): bool => $r->runId !== null));
        $lines = [sprintf(
            t('tool.job_manage.runs_summary'),
            $from->format('Y-m-d'),
            $to->modify('-1 day')->format('Y-m-d'),
            count($runs),
            $byModel,
            $of(\OpenCCK\Domain\Job\JobRun::DONE),
            $of(\OpenCCK\Domain\Job\JobRun::SILENT),
            $of(\OpenCCK\Domain\Job\JobRun::APPROVAL),
            $of(\OpenCCK\Domain\Job\JobRun::FAILED),
            count($runs) - $byModel,
            $tokens,
        )];
        $results = ($args['results'] ?? false) === true;
        foreach (array_slice($runs, 0, self::RUNS_MAX) as $run) {
            $line = sprintf(t('tool.job_manage.runs_line'), $run->jobId, $titles[$run->jobId] ?? '', $run->number, $run->startedAt->setTimezone($zone)->format('Y-m-d H:i'), t('job.run.' . $run->outcome), $run->tokens);
            if ($run->actions !== '') {
                $line .= "\n  " . sprintf(t('tool.job_manage.runs_actions'), $run->actions);
            }
            if ($results && trim($run->result) !== '') {
                $line .= "\n" . \OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper::wrap('job:' . $run->jobId, mb_substr(trim($run->result), 0, self::RUN_RESULT));
            }
            $lines[] = $line;
        }
        if (count($runs) > self::RUNS_MAX) {
            $lines[] = sprintf(t('tool.job_manage.runs_more'), count($runs) - self::RUNS_MAX);
        }
        return ToolResult::ok(implode("\n", $lines));
    }

    /** A job is managed by whoever set it, by the owner of the agent, and by those who change its project. */
    private function manages(Job $job, \OpenCCK\Domain\Entity\Member $sender): bool {
        if ($sender->isAgentOwner() || $job->memberId === $sender->id) {
            return true;
        }
        $project = $job->projectId === null ? null : $this->projects?->find($job->projectId);
        return $project?->levelOf($sender, $this->projects?->memberLevel($project->id, $sender->id))?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true;
    }

    /**
     * Puts a job into a project (or takes it out with an empty name): from then on it runs in the name of the project's
     * owner, so only the owner of that project decides it.
     *
     * spec: brief/scheduler.md#задания-проекта
     */
    private function toProject(Job $job, ToolContext $context, string $name): ToolResult {
        if ($this->projects === null) {
            return ToolResult::error(t('tool.job_manage.neizvestnoe_deystvie') . 'to_project');
        }
        if ($name === '') {
            $this->jobs->setProject($job->id, null);
            $this->reschedule($job->id);
            return ToolResult::ok(sprintf(t('tool.job_manage.out_of_project'), $job->id, $job->title));
        }
        $project = $this->projects->byName($name, \OpenCCK\Domain\Project\Project::scopeOf($context->member));
        if ($project === null || !$project->visibleTo($context->member)) {
            return ToolResult::error(sprintf(t('tool.job_manage.project_owner_only'), $name));
        }
        $this->jobs->setProject($job->id, $project->id);
        $this->reschedule($job->id);
        return ToolResult::ok(sprintf(t('tool.job_manage.into_project'), $job->id, $job->title, $project->name));
    }

    /** spec: brief/scheduler.md#часовой-пояс-проекта — a job that changed its place counts its next run by the new clock */
    private function reschedule(int $id): void {
        $job = $this->jobs->find($id);
        if ($job === null || $job->byEvent() || $job->status !== Job::ACTIVE) {
            return;
        }
        try {
            $next = Schedule::parse($job->schedule)->next(new DateTimeImmutable(), $this->scheduler->zoneOf($job), true);
        } catch (InvalidArgumentException) {
            return;
        }
        if ($next !== null) {
            $this->jobs->setNext($job->id, $next);
        }
    }

    private function cancel(Job $job): ToolResult {
        // spec: brief/scheduler.md#разрешения-задания
        if ($this->cancelled !== null) {
            ($this->cancelled)($job->id);
        }
        return $this->set($job, Job::DONE, t('tool.job_manage.otmeneno'));
    }

    private function set(Job $job, string $status, string $what): ToolResult {
        $this->jobs->setStatus($job->id, $status);
        return ToolResult::ok(sprintf(t('tool.job_manage.zadanie'), $job->id, $job->title, $what));
    }

    private function resume(Job $job): ToolResult {
        if ($job->status === Job::ACTIVE) {
            return ToolResult::ok(sprintf(t('tool.job_manage.zadanie_i_tak_idet'), $job->id, $job->title));
        }
        if (!$job->byEvent() && !$job->byMessage()) {
            try {
                $next = Schedule::parse($job->schedule)->next(new DateTimeImmutable(), $this->scheduler->zoneOf($job));
            } catch (InvalidArgumentException) {
                $next = null;
            }
            if ($next === null) {
                return ToolResult::error(sprintf(t('tool.job_manage.u_zadaniya_net_sleduyuschego_zapuska'), $job->id));
            }
            $this->jobs->setNext($job->id, $next);
        }
        return $this->set($job, Job::ACTIVE, t('tool.job_manage.vozobnovleno'));
    }

    private function trust(Job $job, bool $trusted, ToolContext $context): ToolResult {
        if (!$context->member->isAgentOwner()) {
            return ToolResult::error(t('tool.job_manage.trust_owner_only'));
        }
        $this->jobs->setTrusted($job->id, $trusted);
        return ToolResult::ok(sprintf(t($trusted ? 'tool.job_manage.trusted' : 'tool.job_manage.distrusted'), $job->id, $job->title));
    }

    /** spec: brief/scheduler.md#как-сделано-задания-по-событию-и-проекты — which webhook events wake the job and how long a burst is merged */
    private function filter(Job $job, string $text): ToolResult {
        if (!$job->byEvent()) {
            return ToolResult::error(sprintf(t('tool.job_manage.filter_event_only'), $job->id));
        }
        $filter = HookFilter::parse($text);
        if (is_string($filter)) {
            return ToolResult::error($filter);
        }
        $this->jobs->setHookFilter($job->id, (string) $filter);
        return ToolResult::ok(sprintf(t('tool.job_manage.filter_set'), $job->id, $job->title, (string) $filter === '' ? '—' : (string) $filter));
    }

    /** spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов — a job of simple checks runs on the cheap model */
    private function model(Job $job, string $role): ToolResult {
        $this->jobs->setModelRole($job->id, $role === 'cheap' ? 'cheap' : '');
        return ToolResult::ok(sprintf(t('tool.job_manage.model_set'), $job->id, $job->title, $role === 'cheap' ? 'cheap' : 'main'));
    }

    /**
     * A new text, title or schedule of the same job: "redo the job" changes it instead of setting a second one.
     *
     * spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов
     *
     * @param array<string, mixed> $args
     */
    private function edit(Job $job, array $args, ToolContext $context): ToolResult {
        if ($this->screen === null) {
            return ToolResult::error(t('tool.job_manage.neizvestnoe_deystvie') . 'edit');
        }
        $title = trim(Args::string($args, 'title') ?? '');
        $prompt = trim(Args::string($args, 'prompt') ?? '');
        $given = trim(Args::string($args, 'schedule') ?? '');
        $project = Args::string($args, 'project');
        $deliver = Args::string($args, 'deliver');
        $options = array_intersect_key($args, JobCreateTool::runOptions());
        if ($title === '' && $prompt === '' && $given === '' && $project === null && $deliver === null && $options === []) {
            return ToolResult::error(t('tool.job_manage.edit_nothing'));
        }
        if ($deliver !== null) {
            $placed = $this->deliverTo($job, $deliver, $context);
            if ($placed !== null) {
                return ToolResult::error($placed);
            }
        }
        $problem = ($prompt === '' ? null : $this->screen->problem($prompt, self::PROMPT_MAX)) ?? ($title === '' ? null : $this->screen->problem($title, 100));
        if ($problem !== null) {
            return ToolResult::error(t('tool.job_create.tekst_zadaniya_ne_prinyat') . $problem);
        }
        // a named project moves the job, as to_project does; before, edit dropped it without a word and the agent told
        // the owner the job had moved
        $moved = null;
        if ($project !== null) {
            $moved = $this->toProject($job, $context, trim($project));
            if ($moved->isError) {
                return $moved;
            }
        }
        if ($options !== []) {
            // spec: brief/scheduler.md#проверка-перед-запуском-и-лимит-задания — a check changed after outside data
            //       carries the mark, as a new text does
            $refused = JobCreateTool::applyRunOptions($this->jobs, $this->jobs->find($job->id) ?? $job, $options, $this->scheduler) ?? JobCreateTool::applySources($this->jobs, $this->log, $this->jobs->find($job->id) ?? $job, $options);
            if ($refused !== null) {
                return ToolResult::error($refused);
            }
            if (array_intersect_key($options, ['check' => 1, 'no_model' => 1, 'on_change' => 1, 'tools' => 1, 'skills' => 1]) !== []) {
                $this->jobs->rewrite($job->id, $job->title, $job->prompt, $this->runs?->find($context->runId)?->outside);
            }
        }
        if ($given !== '') {
            if ($job->byEvent() || $job->byMessage() || $given === Schedule::MESSAGE) {
                return ToolResult::error(t('tool.job_manage.zadanie_po_sobytiyu_zapuskaetsya_webhook'));
            }
            try {
                $schedule = Schedule::parse(Schedule::resolve($given, new DateTimeImmutable()));
            } catch (InvalidArgumentException $e) {
                return ToolResult::error($e->getMessage());
            }
            $next = $schedule->next(new DateTimeImmutable(), $this->scheduler->zoneOf($this->jobs->find($job->id) ?? $job), true);
            if ($next === null) {
                return ToolResult::error(t('tool.job_create.eto_vremya_uzhe_proshlo'));
            }
            $this->jobs->setSchedule($job->id, (string) $schedule, $next);
        }
        if ($title !== '' || $prompt !== '') {
            // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — a text written after outside data carries the mark
            $this->jobs->rewrite($job->id, $title !== '' ? $title : $job->title, $prompt !== '' ? $prompt : $job->prompt, $this->runs?->find($context->runId)?->outside);
        }
        $edited = $this->jobs->find($job->id) ?? $job;
        return ToolResult::ok(sprintf(t('tool.job_manage.edited'), $edited->id, $edited->title, self::line($edited, $this->scheduler)) . ($moved === null ? '' : "\n" . $moved->content));
    }

    private ?\OpenCCK\Domain\Repository\ConversationRepository $conversations = null;
    private ?\OpenCCK\Domain\Repository\MemberRepository $members = null;
    private ?\OpenCCK\App\Job\JobQuestions $questions = null;

    /** spec: brief/scheduler.md#вопрос-задания — the list shows a job that waits for an answer */
    public function useQuestions(\OpenCCK\App\Job\JobQuestions $questions): void {
        $this->questions = $questions;
    }

    /** spec: brief/scheduler.md#место-итога-задания — the place of the call, and the members the owner picks by */
    /** @param list<string>|null $messengers the messenger channels of the instance; null — any channel with a chat */
    public function usePlaces(\OpenCCK\Domain\Repository\ConversationRepository $conversations, \OpenCCK\Domain\Repository\MemberRepository $members, ?array $messengers = null): void {
        $this->conversations = $conversations;
        $this->members = $members;
        $this->messengers = $messengers;
    }

    /** @var list<string>|null */
    private ?array $messengers = null;

    /**
     * Sets where a job reports: as by default, here (the chat or topic of this conversation) or the setter's private
     * place. Only the setter and the owner of the agent choose it, and "here" is a place they are writing in now.
     *
     * ref: references/hermes-agent/cron/jobs.py@e96221fa:L1808-L1832 (create_job, deliver) — origin, local or a named
     *      chat; here a named chat is only the one the setter writes in, and a public channel is never a place
     *
     * @return string|null why not; null — set
     */
    private function deliverTo(Job $job, string $deliver, ToolContext $context): ?string {
        if (!$context->member->isAgentOwner() && $job->memberId !== $context->member->id) {
            return t('tool.job_manage.deliver_setter_only');
        }
        if ($deliver === 'default') {
            $this->jobs->setDelivery($job->id, Job::DELIVER_DEFAULT, '', '');
            return null;
        }
        if ($deliver === 'private') {
            $this->jobs->setDelivery($job->id, Job::DELIVER_PRIVATE, '', '');
            return null;
        }
        $meta = $this->conversations?->meta($context->conversationId);
        // spec: brief/channels.md#домашний-мессенджер — a chat of any messenger of the instance, not the agent network
        if ($meta === null || $meta->chatId === '' || ($this->messengers !== null && !in_array($meta->messenger, $this->messengers, true))) {
            return t('tool.job_manage.deliver_here_unknown');
        }
        // a private chat of the setter is their private place: a person's private chat and their inbox are one
        if (!\OpenCCK\App\Service\PlaceKind::shared($meta->chatId) && $job->memberId === $context->member->id) {
            $this->jobs->setDelivery($job->id, Job::DELIVER_PRIVATE, '', '');
            return null;
        }
        $this->jobs->setDelivery($job->id, Job::DELIVER_CHAT, $meta->chatId, $meta->threadId);
        return null;
    }

    /**
     * The jobs of one member or one project, for the owner of the agent; anyone else picks by project only.
     *
     * @param list<Job> $list
     * @param array<string, mixed> $args
     * @return list<Job>|string
     */
    private function only(array $list, array $args, ToolContext $context): array|string {
        $target = trim(Args::string($args, 'member') ?? '');
        $name = trim(Args::string($args, 'project') ?? '');
        if ($target !== '') {
            if (!$context->member->isAgentOwner()) {
                return t('tool.job_manage.member_owner_only');
            }
            $found = $this->member($target);
            if ($found === null) {
                return sprintf(t('tool.job_manage.no_member'), $target);
            }
            $list = array_values(array_filter($list, static fn(Job $j): bool => $j->memberId === $found));
        }
        if ($name !== '') {
            $project = $this->projects?->byName($name, \OpenCCK\Domain\Project\Project::scopeOf($context->member));
            if ($project === null) {
                return sprintf(t('tool.job_manage.project_owner_only'), $name);
            }
            $list = array_values(array_filter($list, static fn(Job $j): bool => $j->projectId === $project->id));
        }
        return $list;
    }

    /** A member by "#id", an id or a name. */
    private function member(string $sender): ?int {
        $id = ltrim($sender, '#');
        if (ctype_digit($id)) {
            return $this->members?->find((int) $id)?->id;
        }
        foreach ($this->members?->all() ?? [] as $member) {
            if (mb_strtolower((string) $member->displayName) === mb_strtolower($sender)) {
                return $member->id;
            }
        }
        return null;
    }

    private function runNow(Job $job): ToolResult {
        if ($job->byEvent() || $job->byMessage()) {
            return ToolResult::error(t('tool.job_manage.zadanie_po_sobytiyu_zapuskaetsya_webhook'));
        }
        if ($job->status !== Job::ACTIVE) {
            return ToolResult::error(sprintf(t('tool.job_manage.zadanie_na_pauze_snachala_resume'), $job->id));
        }
        $this->scheduler->askNow($job->id);
        return ToolResult::ok(sprintf(t('tool.job_manage.zadanie_zapustitsya_v_techenie_minuty'), $job->id, $job->title));
    }

    private static function finishedLine(Job $job): string {
        $result = mb_substr(trim(preg_replace('~\s+~u', ' ', $job->lastResult ?? '') ?? ''), 0, 600) ?: '—';
        // the output of a command, not a word of the agent
        return sprintf(t('tool.job_manage.finished'), $job->id, $job->title, $job->runs, $job->noModel ? "\n" . \OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper::wrap('job:' . $job->id, $result) : $result);
    }

    /**
     * What each job did in the last day, and their share of what the whole agent spent. The share is for the owner of the
     * agent: with the tokens beside it, it tells the spending of everyone.
     *
     * spec: brief/scheduler.md#журнал-запусков-заданий
     *
     * @param list<Job> $list
     * @return array{array<int, string>, string} by the job, and the line of them all
     */
    private function day(array $list, bool $share): array {
        if ($this->log === null || $list === []) {
            return [[], ''];
        }
        $since = new DateTimeImmutable('-24 hours');
        $day = $this->log->day(array_map(static fn(Job $j): int => $j->id, $list), $since);
        $all = $share ? $this->log->agentTokens($since) : 0;
        $part = static fn(int $tokens): string => $all > 0 ? sprintf(t('tool.job_manage.day_share'), min(100.0, 100.0 * (float) $tokens / (float) $all)) : '';
        $lines = [];
        foreach ($day as $id => $d) {
            $lines[$id] = ' · ' . sprintf(t('tool.job_manage.day_line'), $d['runs'], $d['model'], $d['tokens']) . $part($d['tokens']);
        }
        $tokens = array_sum(array_column($day, 'tokens'));
        return [$lines, $all === 0 || $day === [] ? '' : sprintf(t('tool.job_manage.day_total'), array_sum(array_column($day, 'runs')), $tokens) . $part($tokens)];
    }

    public static function line(Job $job, Scheduler $scheduler): string {
        try {
            $when = Schedule::parse($job->schedule)->describe();
        } catch (InvalidArgumentException) {
            $when = $job->schedule;
        }
        return sprintf(
            t('tool.job_manage.sleduyuschiy_zapuskov'),
            $job->id,
            $job->title,
            $when,
            $job->status === Job::ACTIVE ? t('tool.job_manage.vklyucheno') : t('tool.job_manage.na_pauze'),
            $job->nextRunAt === null ? '—' : $job->nextRunAt->setTimezone($scheduler->zoneOf($job))->format('Y-m-d H:i T'),
            $job->runs,
        ) . (Scheduler::destination($job) === '' ? '' : ' · ' . Scheduler::destination($job))
            . ($job->check === '' ? '' : ' · ' . sprintf(t('tool.job_manage.with_check'), mb_substr($job->check, 0, 120)))
            . ($job->noModel ? ' · ' . t('tool.job_manage.model_free') : '')
            . ($job->onChange ? ' · ' . t('tool.job_manage.on_change') : '')
            . ($job->tools === null ? '' : ' · ' . sprintf(t('tool.job_manage.with_tools'), count($job->tools)))
            . ($job->skills === [] ? '' : ' · ' . sprintf(t('tool.job_manage.with_skills'), implode(', ', $job->skills)))
            . ($job->tokenBudget > 0 ? ' · ' . sprintf(t('tool.job_manage.with_budget'), $job->tokenBudget) : '')
            . ($job->byMessage() ? ' · ' . \OpenCCK\App\Job\MessageFilter::stored($job->messageFilter)->describe() : '');
    }
}
