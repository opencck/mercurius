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
use OpenCCK\App\Job\Scheduler;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Job\Schedule;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\JobRepository;
use Mercurius\Memory\Domain\ContentScreen;

use function Mercurius\I18n\t;

/**
 * The agent sets itself a reminder or a check: a job by a schedule, its report comes to this chat.
 *
 * spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов — the agent sets reminders and checks itself; the text of a job is checked
 *       for injections
 */
final class JobCreateTool implements Tool, \OpenCCK\App\Agent\Tool\PreparesCall, \OpenCCK\App\Agent\Tool\GrantKeyed {
    public const NAME = 'job_create';
    private const PROMPT_MAX = 4000;
    public const CHECK_MAX = 2000;

    public function __construct(
        private readonly JobRepository $jobs,
        private readonly ConversationRepository $conversations,
        private readonly Scheduler $scheduler,
        private readonly ContentScreen $screen,
        /** the runs, to see whether the one setting the job up had read outside data; null — not marked */
        private readonly ?\OpenCCK\Domain\Repository\RunRepository $runs = null,
        /** the projects a job may belong to; null — jobs belong to their members only */
        private readonly ?\OpenCCK\Domain\Repository\ProjectRepository $projects = null,
    ) {}

    private ?\OpenCCK\App\Service\PolicyService $policies = null;

    /** spec: brief/members.md#политика-проекта — the member's own rights, for a personal job */
    public function usePolicies(\OpenCCK\App\Service\PolicyService $policies): void {
        $this->policies = $policies;
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.job_create.stavit_zadanie_po_raspisaniyu_napominani')
            . t('tool.job_create.where_and_what')
            . ' ' . t('tool.job_create.project_about'), [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 100],
                'prompt' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::PROMPT_MAX],
                'schedule' => ['type' => 'string', 'minLength' => 4, 'maxLength' => 60, 'description' => t('tool.job_create.schedule_in')],
                'watch' => ['type' => 'string', 'pattern' => '^https?://', 'maxLength' => 2048, 'description' => t('tool.job_create.watch')],
                'project' => ['type' => 'string', 'minLength' => 1, 'maxLength' => \OpenCCK\Domain\Project\Project::NAME_MAX],
            ] + self::runOptions(),
            'required' => ['title', 'prompt', 'schedule'],
            'additionalProperties' => false,
        ]);
    }

    private ?\OpenCCK\Domain\Repository\JobRunRepository $log = null;

    /** spec: brief/scheduler.md#журнал-запусков-заданий */
    public function useRunLog(\OpenCCK\Domain\Repository\JobRunRepository $log): void {
        $this->log = $log;
    }

    /**
     * The options of a job's runs, the same in job_create and job_manage edit.
     *
     * spec: brief/scheduler.md#проверка-перед-запуском-и-лимит-задания
     * spec: brief/scheduler.md#задание-по-сообщению
     *
     * @return array<string, array<string, mixed>>
     */
    public static function runOptions(): array {
        return [
            'check' => ['type' => 'string', 'maxLength' => self::CHECK_MAX, 'description' => t('tool.job_create.check')],
            // spec: brief/scheduler.md#задание-без-модели
            'no_model' => ['type' => 'boolean', 'description' => t('tool.job_create.no_model')],
            // spec: brief/scheduler.md#сторож-изменений
            'on_change' => ['type' => 'boolean', 'description' => t('tool.job_create.on_change')],
            // spec: brief/scheduler.md#инструменты-задания
            'tools' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 64], 'maxItems' => self::TOOLS_MAX, 'description' => t('tool.job_create.tools')],
            'skills' => ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 64], 'maxItems' => self::SKILLS_MAX, 'description' => t('tool.job_create.skills')],
            'token_budget' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 10_000_000, 'description' => t('tool.job_create.token_budget')],
            'message_from' => ['type' => 'string', 'enum' => [\OpenCCK\App\Job\MessageFilter::FROM_MEMBERS, \OpenCCK\App\Job\MessageFilter::FROM_ANY], 'description' => t('tool.job_create.message_from')],
            'message_words' => ['type' => 'string', 'maxLength' => 1000, 'description' => t('tool.job_create.message_words')],
            // spec: brief/scheduler.md#журнал-запусков-заданий — the jobs of the same project whose last result comes into a run
            'context_from' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'maxItems' => self::SOURCES_MAX, 'description' => t('tool.job_create.context_from')],
        ];
    }

    public const SOURCES_MAX = 5;
    private const TOOLS_MAX = 40;
    private const SKILLS_MAX = 5;
    /** the jobs the application sets itself: their tools are its own */
    private const BUILT_IN = [\OpenCCK\App\Job\Initiative::TITLE, 'self-review'];

    /**
     * The jobs whose last result a job takes: of the same project, not the job itself; [] clears them.
     *
     * spec: brief/scheduler.md#журнал-запусков-заданий
     * ref: references/hermes-agent/cron/jobs.py@e96221fa (context_from) — a job names the jobs whose output it reads;
     *      here only jobs of its own project, and their results come in as untrusted data
     *
     * @param array<string, mixed> $args
     */
    public static function applySources(JobRepository $jobs, ?\OpenCCK\Domain\Repository\JobRunRepository $log, \OpenCCK\Domain\Job\Job $job, array $args): ?string {
        if (!array_key_exists('context_from', $args)) {
            return null;
        }
        if ($log === null) {
            return t('tool.job_create.context_from_off');
        }
        $given = is_array($args['context_from']) ? $args['context_from'] : [];
        $ids = [];
        /** @var mixed $id */
        foreach (array_slice($given, 0, self::SOURCES_MAX) as $id) {
            if (!is_int($id) || $id < 1 || $id === $job->id) {
                return t('tool.job_create.context_from_bad');
            }
            $source = $jobs->find($id);
            if ($source === null || $job->projectId === null || $source->projectId !== $job->projectId) {
                return sprintf(t('tool.job_create.context_from_project'), $id);
            }
            $ids[] = $id;
        }
        $log->setSources($job->id, $ids);
        return null;
    }

    /**
     * Sets the check, the ceiling of tokens and the filter of messages a call names; why not, or null.
     *
     * @param array<string, mixed> $args
     */
    public static function applyRunOptions(JobRepository $jobs, \OpenCCK\Domain\Job\Job $job, array $args, Scheduler $scheduler): ?string {
        $check = Args::string($args, 'check');
        $budget = Args::int($args, 'token_budget');
        $noModel = isset($args['no_model']) ? $args['no_model'] === true : $job->noModel;
        $onChange = isset($args['on_change']) ? $args['on_change'] === true : $job->onChange;
        if ($check !== null || $budget !== null || $noModel !== $job->noModel || $onChange !== $job->onChange) {
            $check = $check === null ? $job->check : trim($check);
            if (str_contains($check, "\0")) {
                return t('tool.job_create.check_bad');
            }
            // ref: references/hermes-agent/cron/jobs_invariants.py@e96221fa:L21-L39 (_validate_job_mode_invariants) — without a
            //      script the mode is not turned on, one check for creating and for editing; both modes together are allowed here
            if (($noModel || $onChange) && $check === '') {
                return t('tool.job_create.mode_needs_check');
            }
            if (($noModel || $onChange) && ($job->byEvent() || $job->byMessage() || $job->watchUrl !== null)) {
                return t('tool.job_create.mode_schedule_only');
            }
            $jobs->setRunOptions($job->id, $check, $budget ?? $job->tokenBudget, $noModel, $onChange);
        }
        $toolset = self::applyToolset($jobs, $job, $args, $scheduler);
        if ($toolset !== null) {
            return $toolset;
        }
        $from = Args::string($args, 'message_from');
        $words = Args::string($args, 'message_words');
        if ($from !== null || $words !== null) {
            if (!$job->byMessage()) {
                return t('tool.job_create.message_only');
            }
            $old = \OpenCCK\App\Job\MessageFilter::stored($job->messageFilter);
            $filter = \OpenCCK\App\Job\MessageFilter::given($from ?? $old->from, $words ?? implode(',', $old->words));
            if (is_string($filter)) {
                return $filter;
            }
            $jobs->setMessageFilter($job->id, $filter->toJson());
        }
        return null;
    }

    /**
     * The tools and skills of a job; why not, or null. A name that is not among the tools of its runs now is refused: a
     * job of the night cannot ask for it.
     *
     * spec: brief/scheduler.md#инструменты-задания
     *
     * @param array<string, mixed> $args
     */
    private static function applyToolset(JobRepository $jobs, \OpenCCK\Domain\Job\Job $job, array $args, Scheduler $scheduler): ?string {
        if (!array_key_exists('tools', $args) && !array_key_exists('skills', $args)) {
            return null;
        }
        if (in_array($job->title, self::BUILT_IN, true)) {
            return t('tool.job_create.toolset_built_in');
        }
        $tools = $job->tools;
        if (array_key_exists('tools', $args)) {
            $tools = array_values(array_unique(Args::strings($args, 'tools')));
            $tools = $tools === ['*'] ? null : $tools;
            $unknown = $tools === null ? [] : array_diff($tools, $scheduler->toolsFor($job));
            if ($unknown !== []) {
                return sprintf(t('tool.job_create.tools_unknown'), mb_substr(implode(', ', $unknown), 0, 300));
            }
        }
        $skills = array_key_exists('skills', $args) ? array_values(array_unique(Args::strings($args, 'skills'))) : $job->skills;
        foreach (array_diff($skills, $job->skills) as $skill) {
            // a skill of a machine is there only while the machine is on the line
            if (str_contains($skill, '@') || !$scheduler->knowsSkill($job, $skill)) {
                return sprintf(t('tool.job_create.skills_unknown'), mb_substr($skill, 0, 100));
            }
        }
        $jobs->setToolset($job->id, $tools, $skills);
        return null;
    }

    /**
     * A job of a project runs in the name of the project's owner, so the project is found and the right to it checked
     * before the call is saved: a member who is not its owner sets the job only by the card of the agent's owner.
     *
     * spec: brief/scheduler.md#задания-проекта
     */
    public function prepare(array $args, \OpenCCK\Domain\Entity\Member $member, \OpenCCK\Domain\Agent\MemberPolicy $policy, \Amp\Cancellation $cancellation): array|string {
        $name = trim(Args::string($args, 'project') ?? '');
        unset($args['project_id'], $args['card']);
        // spec: brief/scheduler.md#задания-проекта — a run in a project sets jobs of that project: its members manage
        //       them by their level there, not by a personal grant of the tool
        if ($name === '' && !$member->isAgentOwner() && preg_match('/^project:(\d+)$/', $policy->mcpContext ?? '', $m) === 1) {
            $name = $this->projects?->find((int) $m[1])->name ?? '';
        }
        if ($name === '') {
            // spec: brief/members.md#политика-проекта — the tools of projects come by a level in a project; a personal
            //       job needs the member's own right to set jobs
            if ($this->policies !== null && !$member->isAgentOwner() && !$this->policies->forMember($member)->allowsTool(self::NAME)) {
                return t('tool.job_create.personal_not_given');
            }
            return $args;
        }
        $project = $this->projects?->byName($name, \OpenCCK\Domain\Project\Project::scopeOf($member));
        $level = $project?->levelOf($member, $this->projects?->memberLevel($project->id, $member->id));
        if ($project === null || $level === null) {
            return sprintf(t('tool.project.proekta_net'), $name);
        }
        if (!$level->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write)) {
            return sprintf(t('tool.project_edit.no_right'), $project->name, \OpenCCK\Domain\Project\ProjectLevel::Write->label(), $level->label());
        }
        $args['project_id'] = $project->id;
        if ($level !== \OpenCCK\Domain\Project\ProjectLevel::Owner) {
            $args['card'] = true;
        }
        return $args;
    }

    public function danger(array $args): DangerClass {
        return ($args['card'] ?? false) === true ? DangerClass::Irreversible : DangerClass::Write;
    }

    /** spec: brief/agent-loop.md#разрешения-навсегда — the owner may let a member set jobs of this project for good */
    public function grantKey(array $args): ?string {
        $project = Args::int($args, 'project_id');
        return ($args['card'] ?? false) === true && $project !== null ? 'job-create:project:' . $project : null;
    }

    public function describe(array $args): string {
        return sprintf('job_create «%s» [%s] %s — %s', Args::string($args, 'title') ?? '', Args::string($args, 'project') ?? '', Args::string($args, 'schedule') ?? '', mb_substr(Args::string($args, 'prompt') ?? '', 0, 1500));
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 10;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $title = trim(Args::string($args, 'title') ?? '');
        $prompt = trim(Args::string($args, 'prompt') ?? '');
        $problem = $this->screen->problem($prompt, self::PROMPT_MAX) ?? $this->screen->problem($title, 100);
        if ($problem !== null) {
            return ToolResult::error(t('tool.job_create.tekst_zadaniya_ne_prinyat') . $problem);
        }
        try {
            $schedule = Schedule::parse(Schedule::resolve(Args::string($args, 'schedule') ?? '', new DateTimeImmutable()));
        } catch (InvalidArgumentException $e) {
            return ToolResult::error($e->getMessage());
        }
        $first = $schedule->next(new DateTimeImmutable(), $this->scheduler->zone($context->member->id), true);
        $byMessage = (string) $schedule === Schedule::MESSAGE;
        $byEvent = (string) $schedule === Schedule::EVENT || $byMessage;
        if ($first === null && !$byEvent) {
            return ToolResult::error(sprintf(
                t('tool.job_create.eto_vremya_uzhe_proshlo'),
                (new DateTimeImmutable('now', $this->scheduler->zone($context->member->id)))->format('Y-m-d H:i (T)'),
            ));
        }
        $meta = $this->conversations->meta($context->conversationId);
        if ($meta === null) {
            return ToolResult::error(t('tool.job_create.beseda_ne_naydena'));
        }
        // spec: brief/scheduler.md#задание-по-сообщению — the place is the chat or topic of this conversation: a shared
        //       place of a messenger of the instance, where the setter writes now
        if ($byMessage && (!\OpenCCK\App\Service\PlaceKind::shared($meta->chatId, $meta->threadId) || in_array($meta->messenger, [Scheduler::MESSENGER, \OpenCCK\App\Peer\A2aServer::MESSENGER], true))) {
            return ToolResult::error(t('tool.job_create.message_place'));
        }
        $watch = trim(Args::string($args, 'watch') ?? '');
        if ($watch !== '' && ($byEvent || preg_match('~^https?://[^\s/]+~i', $watch) !== 1)) {
            return ToolResult::error(t('tool.job_create.watch_bad'));
        }
        // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — a job set up after outside data carries the mark to its runs
        $origin = $this->runs?->find($context->runId)?->outside;
        // spec: brief/scheduler.md#задания-проекта — a named project, else the project of this chat when it is the member's own
        $projectId = Args::int($args, 'project_id');
        $carded = ($args['card'] ?? false) === true;
        if ($projectId === null && $this->projects !== null) {
            $active = $this->projects->active($meta->messenger, $meta->chatId, $meta->threadId);
            if ($active !== null && $active->visibleTo($context->member)) {
                $projectId = $active->id;
            }
        }
        $job = $this->jobs->create($context->member->id, $meta->messenger, $meta->chatId, $title, $prompt, (string) $schedule, $first, $origin, $meta->threadId);
        if ($projectId !== null) {
            $this->jobs->setProject($job->id, $projectId);
            // spec: brief/scheduler.md#часовой-пояс-проекта — a job of a project keeps the project's clock
            $placed = $this->jobs->find($job->id) ?? $job;
            $first = $first === null ? null : ($schedule->next(new DateTimeImmutable(), $this->scheduler->zoneOf($placed), true) ?? $first);
            if ($first !== null) {
                $this->jobs->setNext($job->id, $first);
            }
            $job = $placed;
        }
        if ($carded) {
            // the owner of the agent saw the job on the card: its runs are not marked, saved grants apply in them
            $this->jobs->setTrusted($job->id, true);
        }
        if ($watch !== '') {
            // spec: brief/scheduler.md#наблюдение-за-страницей — the job watches the address: the model only when it changed
            $this->jobs->setWatch($job->id, $watch);
        }
        $options = self::applyRunOptions($this->jobs, $this->jobs->find($job->id) ?? $job, $args, $this->scheduler) ?? self::applySources($this->jobs, $this->log, $this->jobs->find($job->id) ?? $job, $args);
        if ($options !== null) {
            $this->jobs->setStatus($job->id, \OpenCCK\Domain\Job\Job::DONE);
            return ToolResult::error($options);
        }
        if ($byMessage) {
            if (($args['message_from'] ?? null) === null && ($args['message_words'] ?? null) === null) {
                $this->jobs->setMessageFilter($job->id, \OpenCCK\App\Job\MessageFilter::stored('')->toJson());
            }
            $placed = $this->jobs->find($job->id) ?? $job;
            return ToolResult::ok(sprintf(t('tool.job_create.by_message'), $job->id, $job->title, \OpenCCK\App\Job\MessageFilter::stored($placed->messageFilter)->describe()));
        }
        if ($first === null) {
            return ToolResult::ok(sprintf(t('tool.job_create.zadanie_postavleno_po_sobytiyu_vladelets'), $job->id, $job->title, $job->id));
        }
        return ToolResult::ok(sprintf(
            t('tool.job_create.zadanie_postavleno_pervyy_zapusk'),
            $job->id,
            $job->title,
            $schedule->describe(),
            $first->setTimezone($this->scheduler->zoneOf($job))->format('Y-m-d H:i T'),
        ));
    }
}
