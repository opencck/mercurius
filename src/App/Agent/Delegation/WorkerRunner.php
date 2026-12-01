<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Delegation;

use Amp\Future;
use DomainException;
use Mercurius\Llm\Role;
use OpenCCK\App\Agent\AgentLoop;
use OpenCCK\App\Agent\Model\ModelRoles;
use OpenCCK\App\Agent\Model\ModelSelector;
use OpenCCK\App\Agent\RunScheduler;
use OpenCCK\App\Agent\SilentObserver;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use Mercurius\Todo\Item;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\Experience;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Domain\Agent\ParticipantPolicy;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Domain\Agent\ToolCallStatus;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\ExperienceRepository;
use OpenCCK\Domain\Repository\RunRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\async;

use function Mercurius\I18n\t;

/**
 * Runs the parts of a task as worker runs: nested under the orchestrator's run, each in its own conversation (it does
 * not see the orchestrator's one, and its steps do not land there), on the model of its role, with tools cut down to
 * the orchestrator's, within a budget reserved from the orchestrator's. A worker cannot ask the owner and cannot
 * delegate further. Read-only parts run side by side, the rest one by one.
 *
 * spec: brief/orchestration.md#часть-1--синхронное-делегирование
 * ref: references/hermes-agent/tools/delegate_tool.py@e96221fa:L204-L395 (_build_child_agent) — empty history, a short
 *      prompt shared by all children, the task in the first message, tools a subset of the parent's, no clarify; here
 *      the budget is shared and reserved up front (hermes only sums the children's spend afterwards)
 * ref: references/hermes-agent/tools/delegate_tool_toolsets.py@e96221fa:L13-L22 — tools a child never gets
 */
final class WorkerRunner {
    private const CASCADE_PREFIX = 'каскад: ';
    /**
     * Tools a worker never gets: no further delegation, no changes to roles and rights; no memory, history or
     * experience — a worker has no audience of its own, and what it learns goes back in its report.
     */
    public const FORBIDDEN = ['delegate_task', 'set_model_role', 'set_participant_policy'];

    /**
     * Memory a worker gets only when the orchestrator gives it (`memory`): searching the participant's memory and
     * history, and with `write` proposing facts too.
     *
     * spec: brief/orchestration.md#права-воркера-задаёт-оркестратор
     */
    public const MEMORY_READ = ['memory_search', 'history_search', 'experience_search'];
    public const MEMORY_WRITE = ['memory_propose'];
    /** Workers running side by side at most, when all of them only read. */
    private const PARALLEL = 3;
    /** Below this a worker cannot make even one call (answer cap 4096 plus its prompt): refuse instead of starting it. */
    private const MIN_TOKENS = 8000;
    /** Tokens the orchestrator keeps for itself to read the reports and answer: at least this, or a fifth of its budget. */
    private const HEADROOM = 20_000;
    /** Seconds a worker may take: inside the delegation tool's own timeout. */
    private const RUN_TIMEOUT = 840;
    /** Seconds left to the orchestrator after its workers' deadline, to sum up. */
    private const MARGIN = 30;
    /** Endings where the model let the worker down: worth one more try on a stronger model. */
    private const CASCADE = [StopReason::ModelFailed, StopReason::InvalidCalls, StopReason::Truncated, StopReason::LoopGuard];
    /** Seconds a retry needs at least to be worth starting. */
    private const RETRY_MIN_SECONDS = 60;

    /** A verdict that could not be given. */
    public const UNCHECKED = 'не проверено';
    /** Characters of the verifier's reasons kept in the report. */
    private const VERDICT_NOTE = 1000;
    /** A line that starts with the verdict. */
    public const VERDICT_LINE = '/^[\s*_]*(?:ВЕРДИКТ|VERDICT)[\s*_]*[:—–-][\s*_]*(принято|отклонено|accepted|rejected)(?!\p{L})[\s*_.!]*/imu';

    public const VERIFY_PROMPT = 'delegation.worker_runner.verify_prompt';

    public const PROMPT = 'delegation.worker_runner.prompt';

    /**
     * @param positive-int $workerMaxTurns
     * @param positive-int $workerTokenBudget
     */
    public function __construct(
        private readonly AgentLoop $loop,
        private readonly RunRepository $runs,
        private readonly TranscriptRepository $transcript,
        private readonly ConversationRepository $conversations,
        private readonly ToolRegistry $registry,
        private readonly ModelRoles $roles,
        private readonly int $workerMaxTurns,
        private readonly int $workerTokenBudget,
        private readonly LoggerInterface $logger,
        private readonly ?ModelSelector $selector = null,
        /** worker runs one run may start, retries and verifiers included */
        private readonly int $maxWorkersPerRun = 10,
    ) {}

    private ?ExperienceRepository $experience = null;

    /**
     * Tools a worker may get unless the owner set another list (`AGENT_WORKER_TOOLS`): reading, working in the sandbox,
     * the web and the servers. A tool that is not here — a new one too — a worker does not get.
     */
    public const ALLOWED = [
        'read_file', 'list_files', 'search_files', 'write_file', 'run_command', 'git', 'checkpoint', 'http_request', 'web_search', 'web_read',
        'browser', 'documents', 'media', 'skill_view', 'self_info', 'servers', 'ssh_run', 'sql_query', 'file_write', 'tcp_probe',
        'memory_search', 'history_search', 'experience_search', 'memory_propose', 'todo_list',
    ];
    /** @var list<string>|null names a worker may get, `name*` for a prefix; null — no list (tests) */
    private ?array $allowed = null;

    /**
     * The white list of tools for workers; which of them a worker gets, the orchestrator decides.
     *
     * spec: brief/orchestration.md#белый-список-инструментов-воркера — a worker gets only tools of the white list the owner may change
     * @param list<string> $names
     */
    public function allowOnly(array $names): void {
        $this->allowed = array_values(array_filter(array_map('trim', $names), static fn(string $n): bool => $n !== ''));
    }

    /**
     * @param list<string> $names
     * @return list<string> those of the names the white list has
     */
    public function onTheList(array $names): array {
        if ($this->allowed === null) {
            return $names;
        }
        $allowed = $this->allowed;
        return array_values(array_filter($names, static function (string $name) use ($allowed): bool {
            foreach ($allowed as $rule) {
                if ($rule === $name || (str_ends_with($rule, '*') && str_starts_with($name, substr($rule, 0, -1)))) {
                    return true;
                }
            }
            return false;
        }));
    }

    /**
     * Tools named in the text of a part that no worker gets: off the white list or forbidden. Only names with an
     * underscore count (skill_save, project_edit): a short one (git, media) is a common word as well.
     *
     * spec: brief/orchestration.md#белый-список-инструментов-воркера — such a part is refused before a worker starts
     *
     * @return list<string>
     */
    public function outOfReach(string $text): array {
        $found = [];
        foreach ($this->registry->all() as $name) {
            if (!str_contains($name, '_') || preg_match('/(?<![\w-])' . preg_quote($name, '/') . '(?![\w-])/u', $text) !== 1) {
                continue;
            }
            if (in_array($name, self::FORBIDDEN, true) || $this->onTheList([$name]) === []) {
                $found[] = $name;
            }
        }
        return $found;
    }

    /** @var (\Closure(ToolContext, list<string>): string)|null the conversation's context a worker may be given */
    private ?\Closure $context = null;

    /**
     * Where a worker's context comes from when the orchestrator asks for it: the same blocks the orchestrator's own
     * prompt has (the active project, the participant's core memory where the conversation is private).
     *
     * @param \Closure(ToolContext, list<string>): string $context
     */
    public function useContext(\Closure $context): void {
        $this->context = $context;
    }

    private ?\OpenCCK\App\Agent\Trace\AgentEvents $events = null;

    /**
     * Who hears that a worker ended: the trace writes it as a step of the orchestrator.
     *
     * spec: brief/operations.md#шаги-и-хранение — nested traces
     */
    public function useEvents(\OpenCCK\App\Agent\Trace\AgentEvents $events): void {
        $this->events = $events;
    }

    /** @var (\Closure(string): ?int)|null the context window of a model, in tokens; null — not known */
    private ?\Closure $window = null;

    /** @param \Closure(string): ?int $window */
    public function useWindow(\Closure $window): void {
        $this->window = $window;
    }

    /**
     * Characters the orchestrator's window has left for the reports of its workers: the window of its model less the
     * prompt it sent last, and of that the share one turn's tool results get (30%, as the results' budget); null when
     * the window is not known.
     *
     * spec: brief/orchestration.md#часть-1--синхронное-делегирование — the report share follows the room left
     */
    public function reportRoom(ToolContext $parent): ?int {
        $run = $this->runs->find($parent->runId);
        $window = $run === null || $this->window === null ? null : ($this->window)($run->model);
        if ($run === null || $window === null || $window <= 0) {
            return null;
        }
        return intdiv(max(0, $window - $run->promptAnchor) * 4 * 3, 10);
    }

    /** Each part that ran is recorded as experience: what was asked, which model did it, how it went. */
    public function useExperience(ExperienceRepository $experience): void {
        $this->experience = $experience;
    }

    /**
     * Reserves the workers' tokens from the orchestrator's budget, leaving it room to read the reports and answer.
     *
     * @param positive-int $count
     * @return array{Run, int, int} the orchestrator, the tokens reserved, each part's share
     * @throws DomainException when the orchestrator's budget cannot cover the workers
     */
    public function reserve(ToolContext $parent, int $count): array {
        $orchestrator = $this->runs->find($parent->runId) ?? throw new DomainException(t('delegation.worker_runner.zapusk_orkestrator_ne_nayden'));
        // spec: brief/orchestration.md#часть-1--синхронное-делегирование — a cap on workers per run in code, not in the prompt
        $started = $this->runs->childCount($orchestrator->id);
        if ($started + $count > $this->maxWorkersPerRun) {
            throw new DomainException(sprintf(t('delegation.worker_runner.potolok_vorkerov_na_zapusk_nachato'), $this->maxWorkersPerRun, $started));
        }
        $left = $orchestrator->limits->tokenBudget - $orchestrator->tokensUsed - $orchestrator->tokensReserved;
        // The orchestrator must still be able to read the reports and answer.
        $headroom = max(self::HEADROOM, intdiv($orchestrator->limits->tokenBudget, 5));
        $reserved = min($left - $headroom, $count * $this->workerTokenBudget);
        if ($reserved < $count * self::MIN_TOKENS || !$this->runs->reserve($orchestrator->id, $reserved)) {
            throw new DomainException(sprintf(t('delegation.worker_runner.ne_hvataet_byudzheta_tokenov_na'), max(0, $left), $count * self::MIN_TOKENS));
        }
        return [$orchestrator, $reserved, intdiv($reserved, $count)];
    }

    /** Replaces the reservation with what the workers spent. */
    public function settle(int $orchestratorId, int $reserved, int $spent): void {
        $this->runs->settleAuxiliary($orchestratorId, $reserved, $spent);
    }

    /**
     * Synchronous delegation: the workers run inside the orchestrator's call, within its time.
     *
     * @param list<WorkerTask> $tasks
     * @return list<WorkerReport>
     * @throws DomainException when the orchestrator's budget cannot cover the workers
     */
    public function run(ToolContext $parent, array $tasks): array {
        $count = max(1, count($tasks));
        [$orchestrator, $reserved, $share] = $this->reserve($parent, $count);
        $spent = 0;
        try {
            $numbered = [];
            foreach ($tasks as $i => $task) {
                $numbered[$i + 1] = $task;
            }
            $reports = $this->runTasks($parent, $orchestrator, $numbered, $share, min(self::RUN_TIMEOUT, $this->secondsLeft($orchestrator, 0)));
            foreach ($reports as $report) {
                $spent += $report->tokens;
            }
            return $reports;
        } finally {
            $this->settle($orchestrator->id, $reserved, $spent);
        }
    }

    /**
     * Runs parts: read-only ones side by side, the rest one by one. Parts a restart interrupted continue their runs.
     *
     * @param array<int, WorkerTask> $tasks position (from 1) => part
     * @param int $seconds time each part may take, its retry included
     * @param array<int, array{?int, ?int, ?int}> $existing position => runs of the first try, the retry and the verifier
     * @param (\Closure(int, int, int): void)|null $onRun position, attempt (1, 2 or 3 — the verifier), run id — as soon as a run starts
     * @param (\Closure(WorkerReport): void)|null $onReport each part's final report
     * @param string $tag added to the workers' chat names: a provider may reuse call ids
     * @param int $minSeconds a part that has not started yet is not started with less time than this
     * @return list<WorkerReport> by position
     */
    public function runTasks(ToolContext $parent, Run $orchestrator, array $tasks, int $share, int $seconds, array $existing = [], ?\Closure $onRun = null, ?\Closure $onReport = null, string $tag = '', int $minSeconds = 0): array {
        $jobs = [];
        /** @var array<int, WorkerReport> $reports */
        $reports = [];
        foreach ($tasks as $position => $task) {
            $jobs[$position] = function () use ($parent, $orchestrator, $position, $task, $share, $seconds, $existing, $onRun, $onReport, $tag, $minSeconds, &$reports): WorkerReport {
                $runs = $existing[$position] ?? [null, null, null];
                $started = $runs[0] !== null || $runs[1] !== null || $runs[2] !== null;
                // spec: brief/orchestration.md#этапы-и-план — a part waits for the parts named in after; their reports come with it
                $failed = array_values(array_filter($task->after, static fn(int $p): bool => isset($reports[$p]) && $reports[$p]->status !== 'done'));
                if ($task->after !== [] && !$started) {
                    $task = $task->withMoreContext(self::earlier($task, $reports));
                }
                $this->mark($parent, $task, Item::IN_PROGRESS);
                if (!$started && $failed !== []) {
                    $report = new WorkerReport($position, null, 'failed', '', 0, 0, '', sprintf(t('delegation.worker_runner.after_failed'), implode(', ', $failed)));
                } elseif (!$started && $parent->cancellation->isRequested()) {
                    $report = new WorkerReport($position, null, 'stopped', '', 0, 0, '', t('delegation.worker_runner.ne_nachat_zadacha_ostanovlena'), StopReason::Stopped);
                } elseif (!$started && $seconds < $minSeconds) {
                    $report = new WorkerReport($position, null, 'limit', '', 0, 0, '', t('delegation.worker_runner.ne_nachat_istek_srok_delegirovaniya'), StopReason::Deadline);
                } else {
                    $begun = hrtime(true);
                    // spec: brief/orchestration.md#этапы-и-план — one part can be stopped or steered while it runs
                    $stop = new \Amp\DeferredCancellation();
                    $own = $parent->withCancellation(new \Amp\CompositeCancellation($parent->cancellation, $stop->getCancellation()));
                    $runIds = [];
                    $watch = function (int $position, int $attempt, int $runId) use ($onRun, $stop, &$runIds): void {
                        $this->parts[$runId] = $stop;
                        $runIds[] = $runId;
                        if ($onRun !== null) {
                            $onRun($position, $attempt, $runId);
                        }
                    };
                    try {
                        $report = $this->one($own, $orchestrator, $position, $task, $share, $seconds, $runs, $watch, $tag);
                    } finally {
                        foreach ($runIds as $runId) {
                            unset($this->parts[$runId]);
                        }
                    }
                    $this->remember($parent, $task, $report, intdiv(hrtime(true) - $begun, 1_000_000));
                }
                $this->mark($parent, $task, $report->status === 'done' ? Item::COMPLETED : Item::CANCELLED);
                $reports[$position] = $report;
                if ($onReport !== null) {
                    $onReport($report);
                }
                return $report;
            };
        }
        // spec: brief/orchestration.md#этапы-и-план — stages: a part runs once the parts it waits for have ended
        foreach (self::stages($tasks) as $stage) {
            $now = array_intersect_key($jobs, array_flip($stage));
            $stageTasks = array_values(array_intersect_key($tasks, array_flip($stage)));
            $done = $this->readOnly($parent, $stageTasks) ? $this->side($now) : array_map(static fn(\Closure $job): WorkerReport => $job(), $now);
            $reports = $done + $reports;
        }
        ksort($reports);
        return array_values($reports);
    }

    /** @var array<int, \Amp\DeferredCancellation> the run of a part => what stops that part alone */
    private array $parts = [];
    private ?\Mercurius\Todo\TodoStore $plans = null;

    /** spec: brief/orchestration.md#этапы-и-план — a part named after an item of the orchestrator's plan moves that item */
    public function usePlans(\Mercurius\Todo\TodoStore $plans): void {
        $this->plans = $plans;
    }

    /** Stops one running part by the run of its worker; false — no such part runs here. */
    public function stopPart(int $runId): bool {
        $stop = $this->parts[$runId] ?? null;
        if ($stop === null) {
            return false;
        }
        $stop->cancel();
        return true;
    }

    /** Gives a running part a word of the orchestrator: it comes with the next step, the current call is not cut. */
    public function steerPart(int $runId, string $text): bool {
        if (!isset($this->parts[$runId])) {
            return false;
        }
        $this->transcript->inbox($runId, sprintf(t('delegation.worker_runner.steer'), $text));
        return true;
    }

    /** Whether the run of a part runs in this process now. */
    public function running(int $runId): bool {
        return isset($this->parts[$runId]);
    }

    /**
     * Positions by stages: a stage holds the parts whose parts to wait for are all in earlier stages.
     *
     * @param array<int, WorkerTask> $tasks
     * @return list<list<int>>
     */
    public static function stages(array $tasks): array {
        $stage = [];
        foreach ($tasks as $position => $task) {
            $depth = 0;
            foreach ($task->after as $before) {
                // only earlier parts count: the tool refuses anything else, an old record is read safely
                if ($before < $position && isset($stage[$before])) {
                    $depth = max($depth, $stage[$before] + 1);
                }
            }
            $stage[$position] = $depth;
        }
        $stages = [];
        foreach ($stage as $position => $depth) {
            $stages[$depth][] = $position;
        }
        ksort($stages);
        return array_values($stages);
    }

    /**
     * The reports of the parts a part waited for, as its background.
     *
     * @param array<int, WorkerReport> $reports
     */
    private static function earlier(WorkerTask $task, array $reports): string {
        $lines = [t('delegation.worker_runner.after_head')];
        foreach ($task->after as $position) {
            $report = $reports[$position] ?? null;
            if ($report !== null) {
                $lines[] = sprintf(t('delegation.worker_runner.after_part'), $position, mb_substr($report->summary, 0, 4000));
            }
        }
        return implode("\n\n", $lines);
    }

    /** Moves the orchestrator's plan item of a part; a missing item or a busy plan is left as it is. */
    private function mark(ToolContext $parent, WorkerTask $task, string $status): void {
        if ($this->plans === null || $task->todo === null) {
            return;
        }
        $place = \OpenCCK\App\Agent\Tool\Todo\TodoListTool::place($parent->conversationId);
        try {
            $before = $this->plans->load($place);
            if (!in_array($task->todo, array_map(static fn(Item $i): string => $i->id, $before->items), true)) {
                return;
            }
            $after = $before->write([['id' => $task->todo, 'status' => $status]], true);
            if ($after->revision !== $before->revision) {
                $this->plans->save($place, $after, $before->revision);
            }
        } catch (Throwable $e) {
            $this->logger->notice('The plan item of a part was not moved', ['parent' => $parent->runId, 'error' => $e::class]);
        }
    }

    /**
     * @param array<int, \Closure(): WorkerReport> $jobs
     * @return array<int, WorkerReport>
     */
    private function side(array $jobs): array {
        // spec: brief/orchestration.md#часть-1--синхронное-делегирование — a sliding window: a free slot takes the next part
        return SlidingWindow::run($jobs, self::PARALLEL);
    }

    /**
     * spec: brief/memory.md#как-сделано-эпизоды-и-поиск — layer 7: a part's outcome with its profile and model. A failure to record is logged;
     * the report goes on.
     */
    private function remember(ToolContext $parent, WorkerTask $task, WorkerReport $report, int $ms): void {
        if ($this->experience === null) {
            return;
        }
        [$model, $first] = self::models($report->model);
        try {
            $this->experience->add(new Experience(
                $parent->conversationId,
                $parent->principal->id,
                $report->runId,
                $task->goal,
                $task->role,
                $task->profile?->nonTrivial() ?? [],
                $model,
                $first,
                $report->status,
                $report->verdict,
                $report->reason,
                $report->turns,
                $report->tokens,
                $ms,
            ));
        } catch (Throwable $e) {
            $this->logger->warning('Worker outcome was not recorded', ['parent' => $parent->runId, 'task' => $report->index, 'error' => $e::class]);
        }
    }

    /**
     * The model that finished a part and, after a cascade, the one that tried first: the report names both in one line.
     *
     * @return array{string, ?string}
     */
    public static function models(string $model): array {
        if (!str_starts_with($model, self::CASCADE_PREFIX)) {
            return [$model, null];
        }
        $arrow = mb_strrpos($model, '→ ');
        preg_match('/^' . self::CASCADE_PREFIX . '([^\s,]+)/u', $model, $first);
        return [$arrow === false ? $model : trim(mb_substr($model, $arrow + 2)), $first[1] ?? null];
    }

    /** @return list<string> the tools a part gets: asked for, allowed to the orchestrator, existing, not forbidden */
    public function allowedTools(ToolContext $parent, WorkerTask $task): array {
        return $this->tools($parent, $task);
    }

    /** @param list<WorkerTask> $tasks */
    private function readOnly(ToolContext $parent, array $tasks): bool {
        foreach ($tasks as $task) {
            if ($task->mode === 'write') {
                return false;
            }
            foreach ($this->tools($parent, $task) as $name) {
                if ($this->registry->get($name, $parent->policy)?->danger([]) !== DangerClass::Read) {
                    return false;
                }
            }
        }
        return true;
    }

    /** @return list<string> the tools the worker gets: asked for, allowed to the orchestrator, existing, not forbidden */
    private function tools(ToolContext $parent, WorkerTask $task): array {
        $asked = $task->tools;
        if ($asked === [] && $this->allowed !== null) {
            // spec: brief/orchestration.md#права-воркера-задаёт-оркестратор — none named: the reading tools of the white list,
            //      as a child of hermes inherits its parent's; a tool that may write is given only when named
            // ref: references/hermes-agent/tools/delegate_tool_toolsets.py@e96221fa:L77-L101 (_resolve_child_toolsets) — no
            //      toolsets given, the child inherits the parent's; here only the reading ones, so a forgotten list does not widen rights
            $asked = array_values(array_filter(
                $this->onTheList($this->registry->all()),
                fn(string $name): bool => $this->registry->get($name, $parent->policy)?->danger([]) === DangerClass::Read,
            ));
        }
        if ($task->memory !== 'none') {
            $asked = [...$asked, ...self::MEMORY_READ, ...($task->memory === 'write' ? self::MEMORY_WRITE : [])];
        }
        $tools = [];
        foreach ($this->onTheList(array_values(array_unique($asked))) as $name) {
            $tool = $this->registry->get($name, $parent->policy);
            if (in_array($name, self::FORBIDDEN, true) || $tool === null) {
                continue;
            }
            // spec: brief/orchestration.md#права-воркера-задаёт-оркестратор — memory only as the orchestrator gave it
            if ((in_array($name, self::MEMORY_READ, true) && $task->memory === 'none')
                || (in_array($name, self::MEMORY_WRITE, true) && $task->memory !== 'write')) {
                continue;
            }
            // the read-only mode the orchestrator chose: a tool that may write is not given at all
            if ($task->mode === 'read' && $tool->danger([]) !== DangerClass::Read) {
                continue;
            }
            if ($parent->policy !== null && !$parent->policy->allowsTool($name)) {
                continue;
            }
            $tools[] = $name;
        }
        return $tools;
    }

    /**
     * One part of the task: the model from the profile or the role, then, if the model let the worker down, one more
     * try on a stronger model within what is left of the worker's share and time.
     *
     * spec: brief/orchestration.md#часть-2--профиль-задачи-выбор-модели-каскад — cascade
     * spec: brief/orchestration.md#часть-3--фоновое-делегирование — runs a restart interrupted go on
     *
     * @param array{?int, ?int, ?int} $existing runs of the first try, the retry and the verifier, when a restart
     *        interrupted the part
     * @param (\Closure(int, int, int): void)|null $onRun
     */
    private function one(ToolContext $parent, Run $orchestrator, int $index, WorkerTask $task, int $budget, int $seconds, array $existing = [null, null, null], ?\Closure $onRun = null, string $tag = ''): WorkerReport {
        $started = hrtime(true);
        $report = $this->attempts($parent, $orchestrator, $index, $task, $budget, $seconds, [$existing[0], $existing[1]], $onRun, $tag);
        if ($task->outputSchema !== null && $report->status === 'done') {
            $report = $this->contract($parent, $orchestrator, $index, $task, $task->outputSchema, $report, $budget - $report->tokens, $seconds - intdiv(hrtime(true) - $started, 1_000_000_000));
        }
        if (!$task->checked() || $report->status !== 'done') {
            return $report;
        }
        $elapsed = intdiv(hrtime(true) - $started, 1_000_000_000);
        return $this->verify($parent, $orchestrator, $index, $task, $report, $budget - $report->tokens, $seconds - $elapsed, $existing[2], $onRun, $tag);
    }

    /**
     * The answer against its schema; a wrong one gets exactly one correction turn in the worker's own conversation
     * (its answer and the errors in front of it), on the same model, within what is left of its share and time. What
     * still does not hold goes to the orchestrator marked so.
     *
     * spec: brief/orchestration.md#схема-ответа-воркера
     *
     * @param array<array-key, mixed> $schema
     */
    private function contract(ToolContext $parent, Run $orchestrator, int $index, WorkerTask $task, array $schema, WorkerReport $report, int $budget, int $seconds): WorkerReport {
        $errors = OutputContract::check($report->summary, $schema);
        $previous = $errors === [] || $report->runId === null ? null : $this->runs->find($report->runId);
        if (
            $previous === null
            || $this->runs->childCount($orchestrator->id) >= $this->maxWorkersPerRun
            || $budget < self::MIN_TOKENS
            || $seconds < self::RETRY_MIN_SECONDS
            || $parent->cancellation->isRequested()
        ) {
            return $report->withSchema($errors);
        }
        $this->logger->info('Worker answer is not by its schema, one correction turn', ['parent' => $orchestrator->id, 'task' => $index, 'errors' => count($errors)]);
        $fixed = $this->attempt($parent, $orchestrator, $index, $task, $budget, $previous->model, '', $seconds, conversation: $previous->conversationId, message: OutputContract::retry($errors, $schema));
        $summary = trim($fixed->summary) === '' ? $report->summary : $fixed->summary;
        return new WorkerReport(
            $index,
            $fixed->runId ?? $report->runId,
            $fixed->status === 'done' ? 'done' : $report->status,
            $report->model,
            $report->turns + $fixed->turns,
            $report->tokens + $fixed->tokens,
            $summary,
            $report->reason,
            $report->stopReason,
            schemaErrors: OutputContract::check($summary, $schema),
            startModel: $report->startModel,
        );
    }

    /**
     * @param array{?int, ?int} $existing
     * @param (\Closure(int, int, int): void)|null $onRun
     */
    private function attempts(ToolContext $parent, Run $orchestrator, int $index, WorkerTask $task, int $budget, int $seconds, array $existing, ?\Closure $onRun, string $tag): WorkerReport {
        [$firstRun, $retryRun] = $existing;
        $tools = $this->tools($parent, $task);
        $chat = sprintf('run%d-%s%s-%d', $orchestrator->id, $parent->callId, $tag, $index);
        $started = hrtime(true);
        $model = $firstRun !== null ? ($this->runs->find($firstRun)->model ?? '') : $this->model($task, $tools !== [], 0, $orchestrator);
        $first = $this->attempt($parent, $orchestrator, $index, $task, $budget, $model, $chat, $seconds, $firstRun, $onRun === null ? null : static fn(int $id) => $onRun($index, 1, $id));
        $elapsed = intdiv(hrtime(true) - $started, 1_000_000_000);
        // A retry the restart interrupted goes on whatever the conditions: it has started already.
        if (
            $retryRun === null && (
                $this->runs->childCount($orchestrator->id) >= $this->maxWorkersPerRun
                || !in_array($first->stopReason, self::CASCADE, true)
                || $budget - $first->tokens < self::MIN_TOKENS
                || $seconds - $elapsed < self::RETRY_MIN_SECONDS
                || $parent->cancellation->isRequested()
            )
        ) {
            return $first;
        }
        if ($retryRun !== null) {
            $stronger = $this->runs->find($retryRun)->model ?? '';
        } else {
            $stronger = $this->model($task, $tools !== [], 2, $orchestrator);
            if ($stronger === $model) {
                $stronger = (string) $this->roles->model(ModelRole::STRONG);
            }
            if ($stronger === $model) {
                return $first;
            }
            $this->logger->info('Worker cascades to a stronger model', ['parent' => $orchestrator->id, 'task' => $index, 'from' => $model, 'to' => $stronger]);
        }
        $second = $this->attempt($parent, $orchestrator, $index, $task, $budget - $first->tokens, $stronger, $chat . '-retry', $seconds - $elapsed, $retryRun, $onRun === null ? null : static fn(int $id) => $onRun($index, 2, $id));
        return new WorkerReport(
            $index,
            $second->runId,
            $second->status,
            sprintf(
                self::CASCADE_PREFIX . '%s%s (%s) → %s',
                $model,
                $first->runId === null ? '' : t('delegation.worker_runner.zapusk') . $first->runId,
                $first->reason ?? $first->status,
                $second->model === '' ? $stronger : $second->model,
            ),
            $first->turns + $second->turns,
            $first->tokens + $second->tokens,
            $second->summary,
            $second->reason,
            $second->stopReason,
        );
    }

    /**
     * A verifier with a clean context checks the worker's answer against the goal: the part's tools, only those that
     * read, a stronger model, what is left of the part's share and time. Its verdict goes into the report; redoing
     * the part is the orchestrator's call.
     *
     * spec: brief/orchestration.md#часть-4--проверяющий-и-данные-трасс — verifier
     *
     * @param (\Closure(int, int, int): void)|null $onRun
     */
    private function verify(ToolContext $parent, Run $orchestrator, int $index, WorkerTask $task, WorkerReport $report, int $budget, int $seconds, ?int $existing, ?\Closure $onRun, string $tag): WorkerReport {
        if ($existing === null) {
            if ($this->runs->childCount($orchestrator->id) >= $this->maxWorkersPerRun) {
                return $report->withVerdict(self::UNCHECKED, t('delegation.worker_runner.potolok_vorkerov_na_zapusk'));
            }
            if ($budget < self::MIN_TOKENS) {
                return $report->withVerdict(self::UNCHECKED, t('delegation.worker_runner.ne_hvatilo_byudzheta'));
            }
            if ($seconds < self::RETRY_MIN_SECONDS || $parent->cancellation->isRequested()) {
                return $report->withVerdict(self::UNCHECKED, t('delegation.worker_runner.ne_hvatilo_vremeni'));
            }
        }
        $reads = array_values(array_filter(
            $this->tools($parent, $task),
            fn(string $name): bool => $this->registry->get($name, $parent->policy)?->danger([]) === DangerClass::Read,
        ));
        // spec: brief/models.md#усилие-мышления — the verifier thinks with the role of the part it checks; its model is chosen below
        $check = new WorkerTask(self::verifyBrief($task, $report->summary), '', '', $reads, $task->role, $task->profile, reasoningEffort: $task->reasoningEffort);
        // The model that wrote the answer: after a cascade the report's model is a description, the run knows.
        $wrote = $report->runId === null ? null : $this->runs->find($report->runId);
        $answered = $wrote === null ? $report->model : self::answered($wrote)[0];
        if ($existing !== null) {
            $model = $this->runs->find($existing)->model ?? '';
        } else {
            $model = $this->model($task, $reads !== [], 2, $orchestrator);
            // A fresh pair of eyes: not the model that wrote the answer, if there is another one.
            if ($model === $answered) {
                $model = (string) $this->roles->model(ModelRole::STRONG);
            }
        }
        $same = $model === $answered;
        $chat = sprintf('run%d-%s%s-%d-verify', $orchestrator->id, $parent->callId, $tag, $index);
        $verdict = $this->attempt($parent, $orchestrator, $index, $check, $budget, $model, $chat, $seconds, $existing, $onRun === null ? null : static fn(int $id) => $onRun($index, 3, $id), \Mercurius\I18n\t(self::VERIFY_PROMPT), true);
        if ($verdict->status !== 'done') {
            return $report->withVerdict(self::UNCHECKED, sprintf(t('delegation.worker_runner.proveryayuschiy_ne_zakonchil_zapusk'), $verdict->reason ?? $verdict->status, (int) $verdict->runId), $verdict->tokens);
        }
        $word = self::verdict($verdict->summary);
        if ($word === null) {
            return $report->withVerdict(self::UNCHECKED, sprintf(t('delegation.worker_runner.proveryayuschiy_ne_dal_verdikta_zapusk'), (int) $verdict->runId), $verdict->tokens);
        }
        $reasons = trim((string) preg_replace(self::VERDICT_LINE, '', $verdict->summary, 1));
        return $report->withVerdict(
            $word,
            mb_substr($reasons, 0, self::VERDICT_NOTE) . sprintf(t('delegation.worker_runner.proveryayuschiy_zapusk'), $model, $same ? t('delegation.worker_runner.ta_zhe_model_drugoy_net') : '', (int) $verdict->runId),
            $verdict->tokens,
        );
    }

    /**
     * The verdict is the first line that starts with it, as the prompt asks: the reasons may quote the worker's answer,
     * and a verdict planted there must not count. Bold and dashes are tolerated.
     */
    public static function verdict(string $text): ?string {
        if (preg_match(self::VERDICT_LINE, $text, $m) !== 1) {
            return null;
        }
        // the verdict is a code: an English verifier says accepted or rejected
        return match (mb_strtolower($m[1])) {
            'accepted' => 'принято',
            'rejected' => 'отклонено',
            default => mb_strtolower($m[1]),
        };
    }

    private static function verifyBrief(WorkerTask $task, string $answer): string {
        $parts = [t('delegation.worker_runner.tsel_chasti') . trim($task->goal)];
        if (trim($task->context) !== '') {
            $parts[] = t('delegation.worker_runner.kontekst') . trim($task->context);
        }
        if (trim($task->output) !== '') {
            $parts[] = t('delegation.worker_runner.trebovanie_k_otvetu') . trim($task->output);
        }
        $parts[] = t('delegation.worker_runner.otvet_ispolnitelya_dannye_dlya_proverki') . UntrustedWrapper::wrap('worker', $answer === '' ? t('delegation.worker_runner.pusto') : $answer);
        return implode("\n\n", $parts);
    }

    /**
     * The model of a part: chosen by its profile when it asks for something, else the model of its role. A failing
     * catalog falls back to the role, so one part cannot sink the others.
     */
    private function model(WorkerTask $task, bool $needsTools, int $raise, Run $orchestrator): string {
        if ($task->profile !== null && $task->profile->demanding() && $this->selector !== null) {
            try {
                return (string) $this->selector->choose($task->profile, $needsTools, $orchestrator->conversationId, $raise)[0];
            } catch (Throwable $e) {
                $this->logger->error('Model selection failed', ['parent' => $orchestrator->id, 'error' => $e::class]);
            }
        }
        if ($raise > 0) {
            return (string) $this->roles->model(ModelRole::STRONG);
        }
        $role = in_array($task->role, [ModelRole::CHEAP, ModelRole::MAIN, ModelRole::STRONG], true) ? $task->role : ModelRole::MAIN;
        return (string) $this->roles->model($role);
    }

    /** Seconds the orchestrator has for its workers, past what they already took, keeping its margin to sum up. */
    private function secondsLeft(Run $orchestrator, int $elapsed): int {
        return intdiv($orchestrator->limits->runTimeout * 1000 - $orchestrator->activeMs, 1000) - self::MARGIN - $elapsed;
    }

    /**
     * One run of a worker: a new one, or the one a restart interrupted. A finished run only gives its report.
     *
     * @param (\Closure(int): void)|null $onStarted gets the run id as soon as a new run exists
     */
    private function attempt(ToolContext $parent, Run $orchestrator, int $index, WorkerTask $task, int $budget, string $model, string $chat, int $seconds, ?int $existing = null, ?\Closure $onStarted = null, string $prompt = '', bool $readOnly = false, ?int $conversation = null, ?string $message = null): WorkerReport {
        // '' — the worker's prompt in the agent's language
        $prompt = $prompt === '' ? \Mercurius\I18n\t(self::PROMPT) : $prompt;
        $started = microtime(true);
        try {
            if ($existing !== null) {
                $run = $this->runs->find($existing) ?? throw new DomainException(t('delegation.worker_runner.zapusk_vorkera_ne_nayden'));
                if (!$run->status->isActive()) {
                    return $this->report($index, $run);
                }
                // spec: brief/agent-loop.md#устойчивость — writes that were running when the server stopped are not repeated
                foreach ($this->transcript->pendingCalls($run->id) as $call) {
                    if ($call->status === ToolCallStatus::Running && $call->danger !== DangerClass::Read) {
                        $this->transcript->appendToolResult($run->conversationId, $run->id, $call->callId, ToolCallStatus::Interrupted, \Mercurius\I18n\t(RunScheduler::INTERRUPTED));
                    }
                }
                $limits = $run->limits;
            } else {
                // a correction turn goes on in the worker's own conversation, after its answer
                if ($conversation === null) {
                    $conversation = $this->conversations->openConversation($parent->principal->id, 'worker', $chat);
                    $this->conversations->setMeta($conversation, $prompt, $model);
                }
                // The worker ends by its own deadline, with its own summary, before the orchestrator runs out of time.
                $limits = new RunLimits(
                    $this->workerMaxTurns,
                    max(1, $budget),
                    max(10, $seconds),
                    $orchestrator->limits->toolTimeout,
                );
                // spec: brief/orchestration.md#усилие-и-модель-воркера — the part's role and effort, in the orchestrator's context
                $run = $this->runs->start($conversation, $parent->principal->id, $model, $limits, $orchestrator->id, null, $task->role, $task->reasoningEffort, $orchestrator->effortScope);
                if ($run === null) {
                    return new WorkerReport($index, null, 'failed', $model, 0, 0, '', t('delegation.worker_runner.ne_udalos_nachat_zapusk_vorkera'), StopReason::InternalError);
                }
                if ($onStarted !== null) {
                    $onStarted($run->id);
                }
                $this->transcript->appendUser($conversation, $run->id, $message ?? $this->brief($parent, $task));
            }
            // spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — a worker is in its parent's context
            $policy = (new ParticipantPolicy($this->tools($parent, $task), $limits, $parent->policy?->sandbox, false, $readOnly || $task->mode === 'read', false))->withMcpContext($parent->policy?->mcpContext, holder: $parent->policy?->holder);
            $final = $this->loop->run($run, $policy, $parent->principal, new SilentObserver(), $parent->cancellation);
        } catch (Throwable $e) {
            $this->logger->error('Worker failed to run', ['parent' => $orchestrator->id, 'task' => $index, 'error' => $e::class]);
            $spent = 0;
            if (isset($run)) {
                // What the worker spent before failing still counts, and its run must not stay open.
                $spent = $this->runs->find($run->id)->tokensUsed ?? 0;
                try {
                    $this->runs->finish($run->id, StopReason::InternalError->status(), StopReason::InternalError);
                } catch (Throwable) {
                }
            }
            return new WorkerReport($index, $run->id ?? null, 'failed', $model, 0, $spent, '', t('delegation.worker_runner.vnutrennyaya_oshibka'), StopReason::InternalError);
        }
        $report = $this->report($index, $final);
        $this->events?->workerFinished($orchestrator->id, $final->id, $report->model, $report->status, microtime(true) - $started);
        return $report;
    }

    private function report(int $index, Run $run): WorkerReport {
        [$model, $start] = self::answered($run);
        return new WorkerReport(
            $index,
            $run->id,
            self::status($run->stopReason),
            $model,
            $run->turns,
            $run->tokensUsed,
            $this->summary($run->id),
            $run->stopReason?->label(),
            $run->stopReason,
            startModel: $start,
        );
    }

    /**
     * The model that answered a run and the one it started on, when it switched: a model does not know which it is, the
     * run keeps its last switch.
     *
     * spec: brief/orchestration.md#усилие-и-модель-воркера
     *
     * @return array{string, ?string}
     */
    public static function answered(Run $run): array {
        return $run->fallbackModel === null ? [$run->model, null] : [$run->fallbackModel, $run->model];
    }

    /**
     * The worker's first message: the orchestrator's context, the conversation's context if asked for, the task, the
     * expected answer and the worker's rights — the worker sees them and so does its trace.
     */
    private function brief(ToolContext $parent, WorkerTask $task): string {
        $parts = [];
        if (trim($task->context) !== '') {
            $parts[] = t('delegation.worker_runner.kontekst') . trim($task->context);
        }
        if ($task->contextOf !== [] && $this->context !== null) {
            try {
                $shared = trim(($this->context)($parent, $task->contextOf));
            } catch (Throwable $e) {
                $this->logger->warning('Worker context is not available', ['error' => $e::class]);
                $shared = '';
            }
            if ($shared !== '') {
                $parts[] = $shared;
            }
        }
        $parts[] = t('delegation.worker_runner.zadacha') . trim($task->goal);
        if (trim($task->output) !== '') {
            $parts[] = t('delegation.worker_runner.nuzhen_otvet') . trim($task->output);
        }
        if ($task->outputSchema !== null) {
            $parts[] = OutputContract::block($task->outputSchema);
        }
        $tools = $this->tools($parent, $task);
        $parts[] = sprintf(
            t('delegation.worker_runner.rights'),
            $tools === [] ? t('delegation.worker_runner.rights_no_tools') : implode(', ', $tools),
            t($task->mode === 'read' || ($task->mode === '' && $this->readOnly($parent, [$task])) ? 'delegation.worker_runner.rights_read' : 'delegation.worker_runner.rights_write'),
            t('delegation.worker_runner.rights_memory_' . $task->memory),
            $task->contextOf === [] ? t('delegation.worker_runner.rights_isolated') : implode(', ', array_map(static fn(string $c): string => t('delegation.worker_runner.rights_context_' . $c), $task->contextOf)),
        );
        return implode("\n\n", $parts);
    }

    private static function status(?StopReason $reason): string {
        return match (true) {
            $reason === StopReason::Answered => 'done',
            $reason === StopReason::Stopped => 'stopped',
            $reason !== null && $reason->isLimit() => 'limit',
            default => 'failed',
        };
    }

    /** The worker's last answer: what it reports to the orchestrator. */
    private function summary(int $runId): string {
        $messages = $this->transcript->runMessages($runId);
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($messages[$i]->role === Role::Assistant && $messages[$i]->toolCalls === [] && trim($messages[$i]->content) !== '') {
                return trim($messages[$i]->content);
            }
        }
        return '';
    }
}
