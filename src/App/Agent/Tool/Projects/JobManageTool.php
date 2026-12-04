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
use OpenCCK\App\Job\JobScheduler;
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
final class JobManageTool implements Tool {
    public const NAME = 'job_manage';
    public const ACTIONS = ['list', 'edit', 'cancel', 'pause', 'resume', 'run_now', 'trust', 'distrust', 'filter', 'model', 'to_project'];
    private const PROMPT_MAX = 4000;

    public function __construct(
        private readonly JobRepository $jobs,
        private readonly JobScheduler $scheduler,
        /** the projects jobs belong to; null — jobs belong to their participants only */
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
            . t('tool.job_manage.edit_about') . ' ' . t('tool.job_manage.pause_priostanovit_resume_vozobnovit_run') . ' ' . t('tool.job_manage.filter_model') . ' ' . t('tool.job_manage.to_project_about') . ' ' . t('tool.job_manage.deliver_about'), [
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
                'participant' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.job_manage.participant')],
            ],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — trusting the source of a job is the owner's, always by a card
        if (Args::string($args, 'action') === 'trust') {
            return DangerClass::Irreversible;
        }
        return in_array(Args::string($args, 'action') ?? 'list', ['list'], true) && Args::int($args, 'id') === null ? DangerClass::Read : DangerClass::Write;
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
        if ($action === 'list') {
            $list = $this->jobs->list($context->principal->isOwner() ? null : $context->principal->id);
            /** @var list<int> $mine the projects the participant works with */
            $mine = [];
            // spec: brief/scheduler.md#задания-проекта — the jobs of a project are seen by everyone who works with it
            if (!$context->principal->isOwner() && $this->projects !== null) {
                $mine = array_map(static fn(\OpenCCK\Domain\Project\Project $p): int => $p->id, $this->projects->all(100, $context->principal->id));
                $seen = array_map(static fn(Job $j): int => $j->id, $list);
                foreach ($this->jobs->ofProjects($mine) as $job) {
                    if (!in_array($job->id, $seen, true)) {
                        $list[] = $job;
                    }
                }
            }
            // spec: brief/scheduler.md#место-итога-задания — the owner of the agent picks the jobs of a participant or a project
            $filtered = $this->only($list, $args, $context);
            if (is_string($filtered)) {
                return ToolResult::error($filtered);
            }
            $list = $filtered;
            $lines = array_map(fn(Job $j): string => self::line($j, $this->scheduler), $list);
            // spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов — a one-off job that ran stays in the list for a day, with its outcome
            foreach ($this->jobs->finished($context->principal->isOwner() ? null : $context->principal->id, $mine, new DateTimeImmutable('-1 day')) as $job) {
                $lines[] = self::finishedLine($job);
            }
            return ToolResult::ok($lines === [] ? t('tool.job_manage.zadaniy_net') : implode("\n", $lines));
        }
        $job = $id === null ? null : $this->jobs->find($id);
        if ($job === null || !$this->manages($job, $context->principal) || ($job->status === Job::DONE && $job->runs === 0)) {
            return ToolResult::error(sprintf(t('tool.job_manage.zadaniya_net'), (int) $id));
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

    /** A job is managed by whoever set it, by the owner of the agent, and by those who change its project. */
    private function manages(Job $job, \OpenCCK\Domain\Entity\Member $who): bool {
        if ($who->isOwner() || $job->principalId === $who->id) {
            return true;
        }
        $project = $job->projectId === null ? null : $this->projects?->find($job->projectId);
        return $project?->levelOf($who, $this->projects?->memberLevel($project->id, $who->id))?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true;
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
        $project = $this->projects->byName($name, \OpenCCK\Domain\Project\Project::scopeOf($context->principal));
        if ($project === null || !$project->visibleTo($context->principal)) {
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
        if (!$job->byEvent()) {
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
        if (!$context->principal->isOwner()) {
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
        if ($title === '' && $prompt === '' && $given === '' && $project === null && $deliver === null) {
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
        if ($given !== '') {
            if ($job->byEvent()) {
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
    private ?\OpenCCK\Domain\Repository\MemberRepository $principals = null;

    /** spec: brief/scheduler.md#место-итога-задания — the place of the call, and the participants the owner picks by */
    /** @param list<string>|null $channels the messenger channels of the instance; null — any channel with a chat */
    public function usePlaces(\OpenCCK\Domain\Repository\ConversationRepository $conversations, \OpenCCK\Domain\Repository\MemberRepository $principals, ?array $channels = null): void {
        $this->conversations = $conversations;
        $this->principals = $principals;
        $this->channels = $channels;
    }

    /** @var list<string>|null */
    private ?array $channels = null;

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
        if (!$context->principal->isOwner() && $job->principalId !== $context->principal->id) {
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
        // spec: brief/channels.md#домашний-канал — a chat of any messenger of the instance, not the agent network
        if ($meta === null || $meta->chatId === '' || ($this->channels !== null && !in_array($meta->channel, $this->channels, true))) {
            return t('tool.job_manage.deliver_here_unknown');
        }
        // a private chat of the setter is their private place: a person's private chat and their inbox are one
        if (!\OpenCCK\App\Service\PlaceKind::shared($meta->chatId) && $job->principalId === $context->principal->id) {
            $this->jobs->setDelivery($job->id, Job::DELIVER_PRIVATE, '', '');
            return null;
        }
        $this->jobs->setDelivery($job->id, Job::DELIVER_CHAT, $meta->chatId, $meta->threadId);
        return null;
    }

    /**
     * The jobs of one participant or one project, for the owner of the agent; anyone else picks by project only.
     *
     * @param list<Job> $list
     * @param array<string, mixed> $args
     * @return list<Job>|string
     */
    private function only(array $list, array $args, ToolContext $context): array|string {
        $who = trim(Args::string($args, 'participant') ?? '');
        $name = trim(Args::string($args, 'project') ?? '');
        if ($who !== '') {
            if (!$context->principal->isOwner()) {
                return t('tool.job_manage.participant_owner_only');
            }
            $found = $this->participant($who);
            if ($found === null) {
                return sprintf(t('tool.job_manage.no_participant'), $who);
            }
            $list = array_values(array_filter($list, static fn(Job $j): bool => $j->principalId === $found));
        }
        if ($name !== '') {
            $project = $this->projects?->byName($name, \OpenCCK\Domain\Project\Project::scopeOf($context->principal));
            if ($project === null) {
                return sprintf(t('tool.job_manage.project_owner_only'), $name);
            }
            $list = array_values(array_filter($list, static fn(Job $j): bool => $j->projectId === $project->id));
        }
        return $list;
    }

    /** A participant by "#id", an id or a name. */
    private function participant(string $who): ?int {
        $id = ltrim($who, '#');
        if (ctype_digit($id)) {
            return $this->principals?->find((int) $id)?->id;
        }
        foreach ($this->principals?->all() ?? [] as $principal) {
            if (mb_strtolower((string) $principal->displayName) === mb_strtolower($who)) {
                return $principal->id;
            }
        }
        return null;
    }

    private function runNow(Job $job): ToolResult {
        if ($job->byEvent()) {
            return ToolResult::error(t('tool.job_manage.zadanie_po_sobytiyu_zapuskaetsya_webhook'));
        }
        if ($job->status !== Job::ACTIVE) {
            return ToolResult::error(sprintf(t('tool.job_manage.zadanie_na_pauze_snachala_resume'), $job->id));
        }
        $this->scheduler->askNow($job->id);
        return ToolResult::ok(sprintf(t('tool.job_manage.zadanie_zapustitsya_v_techenie_minuty'), $job->id, $job->title));
    }

    private static function finishedLine(Job $job): string {
        return sprintf(t('tool.job_manage.finished'), $job->id, $job->title, $job->runs, mb_substr(trim(preg_replace('~\s+~u', ' ', $job->lastResult ?? '') ?? ''), 0, 600) ?: '—');
    }

    public static function line(Job $job, JobScheduler $scheduler): string {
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
        ) . (JobScheduler::destination($job) === '' ? '' : ' · ' . JobScheduler::destination($job));
    }
}
