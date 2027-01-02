<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Delegation;

use Amp\Future;
use DomainException;
use Mercurius\Llm\MessageRole;
use OpenCCK\App\Agent\AgentLoop;
use OpenCCK\App\Agent\Model\ModelRoles;
use OpenCCK\App\Agent\Model\ModelSelector;
use OpenCCK\App\Agent\RunQueue;
use OpenCCK\App\Agent\SilentObserver;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Agent\Tool\Sandbox\BackgroundCommandTool;
use OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use Mercurius\Todo\Item;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\Experience;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Domain\Agent\MemberPolicy;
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
 * Runs the parts of a task as subagent runs: nested under the orchestrator's run, each in its own conversation (it does
 * not see the orchestrator's one, and its steps do not land there), on the model of its role, with tools cut down to
 * the orchestrator's, within a budget reserved from the orchestrator's. A subagent cannot ask the owner and cannot
 * delegate further. Read-only parts run side by side, the rest one by one.
 *
 * spec: brief/orchestration.md#часть-1--синхронное-делегирование
 * ref: references/hermes-agent/tools/delegate_tool.py@e96221fa:L204-L395 (_build_child_agent) — empty history, a short
 *      prompt shared by all children, the task in the first message, tools a subset of the parent's, no clarify; here
 *      the budget is shared and reserved up front (hermes only sums the children's spend afterwards)
 * ref: references/hermes-agent/tools/delegate_tool_toolsets.py@e96221fa:L13-L22 — tools a child never gets
 */
final class SubagentRunner {
    private const CASCADE_PREFIX = 'каскад: ';
    /**
     * Tools a subagent never gets: no further delegation, no changes to roles and rights; no memory, history or
     * experience — a subagent has no audience of its own, and what it learns goes back in its report; no question to a
     * person — there is nobody in its chat (spec: brief/agent-loop.md#вопрос-с-вариантами); no jobs — a subagent of a job
     * run would change those its parent only reads (spec: brief/scheduler.md#список-заданий-в-запуске).
     */
    public const FORBIDDEN = ['delegate_task', 'set_model_role', 'set_member_policy', 'ask_choice', 'job_create', 'job_manage', 'job_finish'];

    /**
     * Memory a subagent gets only when the orchestrator gives it (`memory`): searching the member's memory and
     * history, and with `write` proposing facts too.
     *
     * spec: brief/orchestration.md#права-субагента-задаёт-оркестратор
     */
    public const MEMORY_READ = ['memory_search', 'history_search', 'experience_search'];
    public const MEMORY_WRITE = ['memory_propose'];
    /** Subagents running side by side at most, when all of them only read. */
    private const PARALLEL = 3;
    /** Below this a subagent cannot make even one call (the smallest response limit, 4096, plus its prompt): refuse instead of starting it. */
    private const MIN_TOKENS = 8000;
    /** Tokens the orchestrator keeps for itself to read the reports and answer: at least this, or a fifth of its budget. */
    private const HEADROOM = 20_000;
    /** Seconds a subagent may take: inside the delegation tool's own timeout. */
    private const RUN_TIMEOUT = 840;
    /** Seconds left to the orchestrator after its subagents' deadline, to sum up. */
    private const MARGIN = 30;
    /** Endings where the model let the subagent down: worth one more try on a stronger model. */
    private const CASCADE = [StopReason::ModelFailed, StopReason::InvalidCalls, StopReason::Truncated, StopReason::LoopGuard];
    /** What a run of a part is, besides its first try (1) and the retry (2). */
    private const REVIEW = 3;
    private const CORRECTION = 4;
    /** Seconds a retry needs at least to be worth starting. */
    private const RETRY_MIN_SECONDS = 60;
    /** how many times one part may be continued, and the runs its conversation has before that: the first and a correction */
    private const CONTINUATIONS = 3;
    private const FIRST_RUNS = 2;

    /** A verdict that could not be given. */
    public const UNCHECKED = 'не проверено';
    /** Characters of the reviewer's reasons kept in the report. */
    private const VERDICT_NOTE = 1000;
    /** A line that starts with the verdict. */
    public const VERDICT_LINE = '/^[\s*_]*(?:ВЕРДИКТ|VERDICT)[\s*_]*[:—–-][\s*_]*(принято|отклонено|accepted|rejected)(?!\p{L})[\s*_.!]*/imu';

    public const VERIFY_PROMPT = 'delegation.subagent_runner.review_prompt';

    public const PROMPT = 'delegation.subagent_runner.prompt';

    /**
     * @param positive-int $subagentMaxTurns
     * @param positive-int $subagentTokenBudget
     */
    public function __construct(
        private readonly AgentLoop $loop,
        private readonly RunRepository $runs,
        private readonly TranscriptRepository $transcript,
        private readonly ConversationRepository $conversations,
        private readonly ToolRegistry $registry,
        private readonly ModelRoles $roles,
        private readonly int $subagentMaxTurns,
        private readonly int $subagentTokenBudget,
        private readonly LoggerInterface $logger,
        private readonly ?ModelSelector $selector = null,
        /** subagent runs one run may start, retries and reviewers included */
        private readonly int $maxSubagentsPerRun = 10,
    ) {}

    private ?ExperienceRepository $experience = null;
    private ?SubagentSteps $steps = null;

    /** spec: brief/client-app.md#ход-субагента — the runs of subagents are kept, so they can be opened and watched */
    public function useSteps(SubagentSteps $steps): void {
        $this->steps = $steps;
    }

    /** Parts nobody runs any more: a delegation closed after a restart. */
    public function partsOver(int $runId, string $callId, int $conversationId): void {
        $this->steps?->over($runId, $callId, $conversationId);
    }

    /**
     * Tools a subagent may get unless the owner set another list (`AGENT_SUBAGENT_TOOLS`): reading, working in the sandbox,
     * the web and the servers. A tool that is not here — a new one too — a subagent does not get.
     */
    public const ALLOWED = [
        'read_file', 'list_files', 'search_files', 'write_file', 'run_command', 'git', 'checkpoint', 'http_request', 'web_search', 'web_read',
        'browser', 'documents', 'media', 'skill_view', 'self_info', 'servers', 'ssh_run', 'sql_query', 'file_write', 'tcp_probe',
        'memory_search', 'history_search', 'experience_search', 'memory_propose', 'todo_list',
    ];
    /** @var list<string>|null names a subagent may get, `name*` for a prefix; null — no list (tests) */
    private ?array $allowed = null;

    /**
     * The white list of tools for subagents; which of them a subagent gets, the orchestrator decides.
     *
     * spec: brief/orchestration.md#белый-список-инструментов-субагента — a subagent gets only tools of the white list the owner may change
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
            // spec: brief/agent-loop.md#фоновые-команды — who may run a command may wait for it
            $name = $name === BackgroundCommandTool::NAME ? RunCommandTool::NAME : $name;
            foreach ($allowed as $rule) {
                if ($rule === $name || (str_ends_with($rule, '*') && str_starts_with($name, substr($rule, 0, -1)))) {
                    return true;
                }
            }
            return false;
        }));
    }

    /**
     * Tools named in the text of a part that no subagent gets: off the white list or forbidden. Only names with an
     * underscore count (skill_save, project_edit): a short one (git, media) is a common word as well.
     *
     * spec: brief/orchestration.md#белый-список-инструментов-субагента — such a part is refused before a subagent starts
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

    /** @var (\Closure(ToolContext, list<string>): string)|null the conversation's context a subagent may be given */
    private ?\Closure $context = null;

    /**
     * Where a subagent's context comes from when the orchestrator asks for it: the same blocks the orchestrator's own
     * prompt has (the active project, the member's core memory where the conversation is private).
     *
     * @param \Closure(ToolContext, list<string>): string $context
     */
    public function useContext(\Closure $context): void {
        $this->context = $context;
    }

    private ?\OpenCCK\App\Agent\Trace\RunEvents $events = null;

    /**
     * Who hears that a subagent ended: the trace writes it as a step of the orchestrator.
     *
     * spec: brief/operations.md#шаги-и-хранение — nested traces
     */
    public function useEvents(\OpenCCK\App\Agent\Trace\RunEvents $events): void {
        $this->events = $events;
    }

    /** @var (\Closure(string): ?int)|null the context window of a model, in tokens; null — not known */
    private ?\Closure $window = null;

    /** @param \Closure(string): ?int $window */
    public function useWindow(\Closure $window): void {
        $this->window = $window;
    }

    /**
     * Characters the orchestrator's window has left for the reports of its subagents: the window of its model less the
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
     * Reserves the subagents' tokens from the orchestrator's budget, leaving it room to read the reports and answer.
     *
     * @param positive-int $count
     * @return array{Run, int, int} the orchestrator, the tokens reserved, each part's share
     * @throws DomainException when the orchestrator's budget cannot cover the subagents
     */
    public function reserve(ToolContext $parent, int $count): array {
        $orchestrator = $this->runs->find($parent->runId) ?? throw new DomainException(t('delegation.subagent_runner.zapusk_orkestrator_ne_nayden'));
        // spec: brief/orchestration.md#часть-1--синхронное-делегирование — a cap on subagents per run in code, not in the prompt
        $started = $this->runs->childCount($orchestrator->id);
        if ($started + $count > $this->maxSubagentsPerRun) {
            throw new DomainException(sprintf(t('delegation.subagent_runner.potolok_vorkerov_na_zapusk_nachato'), $this->maxSubagentsPerRun, $started));
        }
        $left = $orchestrator->limits->tokenBudget - $orchestrator->tokensUsed - $orchestrator->tokensReserved;
        // The orchestrator must still be able to read the reports and answer.
        $headroom = max(self::HEADROOM, intdiv($orchestrator->limits->tokenBudget, 5));
        $reserved = min($left - $headroom, $count * $this->subagentTokenBudget);
        if ($reserved < $count * self::MIN_TOKENS || !$this->runs->reserve($orchestrator->id, $reserved)) {
            throw new DomainException(sprintf(t('delegation.subagent_runner.ne_hvataet_byudzheta_tokenov_na'), max(0, $left), $count * self::MIN_TOKENS));
        }
        return [$orchestrator, $reserved, intdiv($reserved, $count)];
    }

    /** Replaces the reservation with what the subagents spent. */
    public function settle(int $orchestratorId, int $reserved, int $spent): void {
        $this->runs->settleAuxiliary($orchestratorId, $reserved, $spent);
    }

    /**
     * Synchronous delegation: the subagents run inside the orchestrator's call, within its time.
     *
     * @param list<DelegationPart> $parts
     * @return list<SubagentReport>
     * @throws DomainException when the orchestrator's budget cannot cover the subagents
     */
    public function run(ToolContext $parent, array $parts): array {
        $count = max(1, count($parts));
        [$orchestrator, $reserved, $share] = $this->reserve($parent, $count);
        $spent = 0;
        try {
            $numbered = [];
            foreach ($parts as $i => $part) {
                $numbered[$i + 1] = $part;
            }
            $reports = $this->runParts($parent, $orchestrator, $numbered, $share, min(self::RUN_TIMEOUT, $this->secondsLeft($orchestrator, 0)));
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
     * @param array<int, DelegationPart> $parts position (from 1) => part
     * @param int $seconds time each part may take, its retry included
     * @param array<int, array{?int, ?int, ?int}> $existing position => runs of the first try, the retry and the reviewer
     * @param (\Closure(int, int, int): void)|null $onRun position, attempt (1, 2 or 3 — the reviewer), run id — as soon as a run starts
     * @param (\Closure(SubagentReport): void)|null $onReport each part's final report
     * @param string $tag added to the subagents' chat names: a provider may reuse call ids
     * @param int $minSeconds a part that has not started yet is not started with less time than this
     * @return list<SubagentReport> by position
     */
    public function runParts(ToolContext $parent, Run $orchestrator, array $parts, int $share, int $seconds, array $existing = [], ?\Closure $onRun = null, ?\Closure $onReport = null, string $tag = '', int $minSeconds = 0): array {
        $this->steps?->begin($orchestrator->id, $parent->callId, $parent->conversationId, array_map(static fn(DelegationPart $p): string => $p->goal, $parts));
        $jobs = [];
        /** @var array<int, SubagentReport> $reports */
        $reports = [];
        foreach ($parts as $position => $part) {
            $jobs[$position] = function () use ($parent, $orchestrator, $position, $part, $share, $seconds, $existing, $onRun, $onReport, $tag, $minSeconds, &$reports): SubagentReport {
                $runs = $existing[$position] ?? [null, null, null];
                $started = $runs[0] !== null || $runs[1] !== null || $runs[2] !== null;
                // spec: brief/orchestration.md#этапы-и-план — a part waits for the parts named in after; their reports come with it
                $failed = array_values(array_filter($part->after, static fn(int $p): bool => isset($reports[$p]) && $reports[$p]->status !== 'done'));
                if ($part->after !== [] && !$started) {
                    $part = $part->withMoreContext(self::earlier($part, $reports));
                    foreach ($part->after as $before) {
                        $part = $part->withOutside($this->markOf($reports[$before]->runId ?? null));
                    }
                }
                $this->mark($parent, $part, Item::IN_PROGRESS);
                if (!$started && $failed !== []) {
                    $report = new SubagentReport($position, null, 'failed', '', 0, 0, '', sprintf(t('delegation.subagent_runner.after_failed'), implode(', ', $failed)));
                } elseif (!$started && $parent->cancellation->isRequested()) {
                    $report = new SubagentReport($position, null, 'stopped', '', 0, 0, '', t('delegation.subagent_runner.ne_nachat_zadacha_ostanovlena'), StopReason::Stopped);
                } elseif (!$started && $seconds < $minSeconds) {
                    $report = new SubagentReport($position, null, 'limit', '', 0, 0, '', t('delegation.subagent_runner.ne_nachat_istek_srok_delegirovaniya'), StopReason::Deadline);
                } else {
                    $begun = hrtime(true);
                    // spec: brief/orchestration.md#этапы-и-план — one part can be stopped or steered while it runs
                    $stop = new \Amp\DeferredCancellation();
                    $own = $parent->withCancellation(new \Amp\CompositeCancellation($parent->cancellation, $stop->getCancellation()));
                    $runIds = [];
                    $watch = function (int $position, int $attempt, int $runId) use ($onRun, $stop, $parent, $orchestrator, &$runIds): void {
                        $this->parts[$runId] = $stop;
                        $runIds[] = $runId;
                        // the reviewer has the answer to check, the part is shown by the run that wrote it
                        if ($attempt !== self::REVIEW) {
                            $this->steps?->part($orchestrator->id, $parent->callId, $position, 'running', $runId);
                        }
                        if ($onRun !== null && $attempt !== self::CORRECTION) {
                            $onRun($position, $attempt, $runId);
                        }
                    };
                    try {
                        $report = $this->one($own, $orchestrator, $position, $part, $share, $seconds, $runs, $watch, $tag);
                    } finally {
                        foreach ($runIds as $runId) {
                            unset($this->parts[$runId]);
                        }
                    }
                    $this->remember($parent, $part, $report, intdiv(hrtime(true) - $begun, 1_000_000));
                }
                $this->mark($parent, $part, $report->status === 'done' ? Item::COMPLETED : Item::CANCELLED);
                $reports[$position] = $report;
                $this->steps?->part($orchestrator->id, $parent->callId, $position, $report->status);
                if ($onReport !== null) {
                    $onReport($report);
                }
                return $report;
            };
        }
        // spec: brief/orchestration.md#этапы-и-план — stages: a part runs once the parts it waits for have ended
        try {
            foreach (self::stages($parts) as $stage) {
                $now = array_intersect_key($jobs, array_flip($stage));
                $stageParts = array_values(array_intersect_key($parts, array_flip($stage)));
                $done = $this->readOnly($parent, $stageParts) ? $this->side($now) : array_map(static fn(\Closure $job): SubagentReport => $job(), $now);
                $reports = $done + $reports;
            }
        } finally {
            $this->steps?->over($orchestrator->id, $parent->callId, $parent->conversationId);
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

    /** Stops one running part by the run of its subagent; false — no such part runs here. */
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
        $parent = $this->runs->find($runId)?->parentRunId;
        // the words of a run that read outside data mark the subagent: it may be told what the data asked for
        $this->transcript->inbox($runId, new \OpenCCK\Domain\Agent\SteeringNote(sprintf(t('delegation.subagent_runner.steer'), $text), null, \OpenCCK\Domain\Agent\SteeringNoteKind::System, null, $this->markOf($parent)));
        return true;
    }

    /** Whether the run of a part runs in this process now. */
    public function running(int $runId): bool {
        return isset($this->parts[$runId]);
    }

    /**
     * Positions by stages: a stage holds the parts whose parts to wait for are all in earlier stages.
     *
     * @param array<int, DelegationPart> $parts
     * @return list<list<int>>
     */
    public static function stages(array $parts): array {
        $stage = [];
        foreach ($parts as $position => $part) {
            $depth = 0;
            foreach ($part->after as $before) {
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
     * @param array<int, SubagentReport> $reports
     */
    private static function earlier(DelegationPart $part, array $reports): string {
        $lines = [t('delegation.subagent_runner.after_head')];
        foreach ($part->after as $position) {
            $report = $reports[$position] ?? null;
            if ($report !== null) {
                $lines[] = sprintf(t('delegation.subagent_runner.after_part'), $position, mb_substr($report->summary, 0, 4000));
            }
        }
        return implode("\n\n", $lines);
    }

    /** Where the outside data a run read came from, as it is now; null — it read none. */
    private function markOf(?int $runId): ?string {
        return $runId === null ? null : $this->runs->find($runId)?->outside;
    }

    /** Moves the orchestrator's plan item of a part; a missing item or a busy plan is left as it is. */
    private function mark(ToolContext $parent, DelegationPart $part, string $status): void {
        if ($this->plans === null || $part->todo === null) {
            return;
        }
        $place = \OpenCCK\App\Agent\Tool\Todo\TodoListTool::place($parent->conversationId);
        try {
            $before = $this->plans->load($place);
            if (!in_array($part->todo, array_map(static fn(Item $i): string => $i->id, $before->items), true)) {
                return;
            }
            $after = $before->write([['id' => $part->todo, 'status' => $status]], true);
            if ($after->revision !== $before->revision) {
                $this->plans->save($place, $after, $before->revision);
            }
        } catch (Throwable $e) {
            $this->logger->notice('The plan item of a part was not moved', ['parent' => $parent->runId, 'error' => $e::class]);
        }
    }

    /**
     * @param array<int, \Closure(): SubagentReport> $jobs
     * @return array<int, SubagentReport>
     */
    private function side(array $jobs): array {
        // spec: brief/orchestration.md#часть-1--синхронное-делегирование — a sliding window: a free slot takes the next part
        return SlidingWindow::run($jobs, self::PARALLEL);
    }

    /**
     * spec: brief/memory.md#как-сделано-история-бесед-и-поиск — layer 7: a part's outcome with its profile and model. A failure to record is logged;
     * the report goes on.
     */
    private function remember(ToolContext $parent, DelegationPart $part, SubagentReport $report, int $ms): void {
        if ($this->experience === null) {
            return;
        }
        [$model, $first] = self::models($report->model);
        try {
            $this->experience->add(new Experience(
                $parent->conversationId,
                $parent->member->id,
                $report->runId,
                $part->goal,
                $part->role,
                $part->profile?->nonTrivial() ?? [],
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
            $this->logger->warning('Subagent outcome was not recorded', ['parent' => $parent->runId, 'task' => $report->index, 'error' => $e::class]);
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
    public function allowedTools(ToolContext $parent, DelegationPart $part): array {
        return $this->tools($parent, $part);
    }

    /** @param list<DelegationPart> $parts */
    private function readOnly(ToolContext $parent, array $parts): bool {
        foreach ($parts as $part) {
            if ($part->mode === 'write') {
                return false;
            }
            foreach ($this->tools($parent, $part) as $name) {
                if ($this->registry->get($name, $parent->policy)?->danger([]) !== DangerClass::Read) {
                    return false;
                }
            }
        }
        return true;
    }

    /** @return list<string> the tools the subagent gets: asked for, allowed to the orchestrator, existing, not forbidden */
    private function tools(ToolContext $parent, DelegationPart $part): array {
        $asked = $part->tools;
        if ($asked === [] && $this->allowed !== null) {
            // spec: brief/orchestration.md#права-субагента-задаёт-оркестратор — none named: the reading tools of the white list,
            //      as a child of hermes inherits its parent's; a tool that may write is given only when named
            // ref: references/hermes-agent/tools/delegate_tool_toolsets.py@e96221fa:L77-L101 (_resolve_child_toolsets) — no
            //      toolsets given, the child inherits the parent's; here only the reading ones, so a forgotten list does not widen rights
            $asked = array_values(array_filter(
                $this->onTheList($this->registry->all()),
                fn(string $name): bool => $this->registry->get($name, $parent->policy)?->danger([]) === DangerClass::Read,
            ));
        }
        $asked = array_diff($asked, [BackgroundCommandTool::NAME]);
        $asked = array_values(in_array(RunCommandTool::NAME, $asked, true) ? [...$asked, BackgroundCommandTool::NAME] : $asked);
        if ($part->memory !== 'none') {
            $asked = [...$asked, ...self::MEMORY_READ, ...($part->memory === 'write' ? self::MEMORY_WRITE : [])];
        }
        $tools = [];
        foreach ($this->onTheList(array_values(array_unique($asked))) as $name) {
            $tool = $this->registry->get($name, $parent->policy);
            if (in_array($name, self::FORBIDDEN, true) || $tool === null) {
                continue;
            }
            // spec: brief/orchestration.md#права-субагента-задаёт-оркестратор — memory only as the orchestrator gave it
            if ((in_array($name, self::MEMORY_READ, true) && $part->memory === 'none')
                || (in_array($name, self::MEMORY_WRITE, true) && $part->memory !== 'write')) {
                continue;
            }
            // the read-only mode the orchestrator chose: a tool that may write is not given at all
            if ($part->mode === 'read' && $tool->danger([]) !== DangerClass::Read) {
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
     * One part of the task: the model from the profile or the role, then, if the model let the subagent down, one more
     * try on a stronger model within what is left of the subagent's share and time.
     *
     * spec: brief/orchestration.md#часть-2--профиль-части-выбор-модели-каскад — cascade
     * spec: brief/orchestration.md#часть-3--фоновое-делегирование — runs a restart interrupted go on
     *
     * @param array{?int, ?int, ?int} $existing runs of the first try, the retry and the reviewer, when a restart
     *        interrupted the part
     * @param (\Closure(int, int, int): void)|null $onRun
     */
    private function one(ToolContext $parent, Run $orchestrator, int $index, DelegationPart $part, int $budget, int $seconds, array $existing = [null, null, null], ?\Closure $onRun = null, string $tag = ''): SubagentReport {
        $started = hrtime(true);
        $report = $this->attempts($parent, $orchestrator, $index, $part, $budget, $seconds, [$existing[0], $existing[1]], $onRun, $tag);
        if ($part->outputSchema !== null && $report->status === 'done') {
            $report = $this->contract($parent, $orchestrator, $index, $part, $part->outputSchema, $report, $budget - $report->tokens, $seconds - intdiv(hrtime(true) - $started, 1_000_000_000), $onRun);
        }
        if (!$part->checked() || $report->status !== 'done') {
            return $report;
        }
        $elapsed = intdiv(hrtime(true) - $started, 1_000_000_000);
        return $this->review($parent, $orchestrator, $index, $part, $report, $budget - $report->tokens, $seconds - $elapsed, $existing[2], $onRun, $tag);
    }

    /**
     * The answer against its schema; a wrong one gets exactly one correction turn in the subagent's own conversation
     * (its answer and the errors in front of it), on the same model, within what is left of its share and time. What
     * still does not hold goes to the orchestrator marked so.
     *
     * spec: brief/orchestration.md#схема-отчёта-субагента
     *
     * @param array<array-key, mixed> $schema
     * @param (\Closure(int, int, int): void)|null $onRun
     */
    private function contract(ToolContext $parent, Run $orchestrator, int $index, DelegationPart $part, array $schema, SubagentReport $report, int $budget, int $seconds, ?\Closure $onRun): SubagentReport {
        $errors = OutputContract::check($report->summary, $schema);
        $previous = $errors === [] || $report->runId === null ? null : $this->runs->find($report->runId);
        if (
            $previous === null
            || $this->runs->childCount($orchestrator->id) >= $this->maxSubagentsPerRun
            || $budget < self::MIN_TOKENS
            || $seconds < self::RETRY_MIN_SECONDS
            || $parent->cancellation->isRequested()
        ) {
            return $report->withSchema($errors);
        }
        $this->logger->info('Subagent answer is not by its schema, one correction turn', ['parent' => $orchestrator->id, 'task' => $index, 'errors' => count($errors)]);
        $fixed = $this->attempt($parent, $orchestrator, $index, $part->withOutside($previous->outside), $budget, $previous->model, '', $seconds, onStarted: $onRun === null ? null : static fn(int $id) => $onRun($index, self::CORRECTION, $id), conversation: $previous->conversationId, message: OutputContract::retry($errors, $schema));
        $summary = trim($fixed->summary) === '' ? $report->summary : $fixed->summary;
        return new SubagentReport(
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
    private function attempts(ToolContext $parent, Run $orchestrator, int $index, DelegationPart $part, int $budget, int $seconds, array $existing, ?\Closure $onRun, string $tag): SubagentReport {
        [$firstRun, $retryRun] = $existing;
        $tools = $this->tools($parent, $part);
        $chat = sprintf('run%d-%s%s-%d', $orchestrator->id, $parent->callId, $tag, $index);
        $started = hrtime(true);
        $model = $firstRun !== null ? ($this->runs->find($firstRun)->model ?? '') : $this->model($part, $tools !== [], 0, $orchestrator);
        $first = $this->attempt($parent, $orchestrator, $index, $part, $budget, $model, $chat, $seconds, $firstRun, $onRun === null ? null : static fn(int $id) => $onRun($index, 1, $id));
        $elapsed = intdiv(hrtime(true) - $started, 1_000_000_000);
        // A retry the restart interrupted goes on whatever the conditions: it has started already.
        if (
            $retryRun === null && (
                $this->runs->childCount($orchestrator->id) >= $this->maxSubagentsPerRun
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
            $stronger = $this->model($part, $tools !== [], 2, $orchestrator);
            if ($stronger === $model) {
                $stronger = (string) $this->roles->model(ModelRole::STRONG);
            }
            if ($stronger === $model) {
                return $first;
            }
            $this->logger->info('Subagent cascades to a stronger model', ['parent' => $orchestrator->id, 'task' => $index, 'from' => $model, 'to' => $stronger]);
        }
        $second = $this->attempt($parent, $orchestrator, $index, $part, $budget - $first->tokens, $stronger, $chat . '-retry', $seconds - $elapsed, $retryRun, $onRun === null ? null : static fn(int $id) => $onRun($index, 2, $id));
        return new SubagentReport(
            $index,
            $second->runId,
            $second->status,
            sprintf(
                self::CASCADE_PREFIX . '%s%s (%s) → %s',
                $model,
                $first->runId === null ? '' : t('delegation.subagent_runner.zapusk') . $first->runId,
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
     * A reviewer with a clean context checks the subagent's answer against the goal: the part's tools, only those that
     * read, a stronger model, what is left of the part's share and time. Its verdict goes into the report; redoing
     * the part is the orchestrator's call.
     *
     * spec: brief/orchestration.md#часть-4--проверяющий-и-данные-трасс — reviewer
     *
     * @param (\Closure(int, int, int): void)|null $onRun
     */
    private function review(ToolContext $parent, Run $orchestrator, int $index, DelegationPart $part, SubagentReport $report, int $budget, int $seconds, ?int $existing, ?\Closure $onRun, string $tag): SubagentReport {
        if ($existing === null) {
            if ($this->runs->childCount($orchestrator->id) >= $this->maxSubagentsPerRun) {
                return $report->withVerdict(self::UNCHECKED, t('delegation.subagent_runner.potolok_vorkerov_na_zapusk'));
            }
            if ($budget < self::MIN_TOKENS) {
                return $report->withVerdict(self::UNCHECKED, t('delegation.subagent_runner.ne_hvatilo_byudzheta'));
            }
            if ($seconds < self::RETRY_MIN_SECONDS || $parent->cancellation->isRequested()) {
                return $report->withVerdict(self::UNCHECKED, t('delegation.subagent_runner.ne_hvatilo_vremeni'));
            }
        }
        $reads = array_values(array_filter(
            $this->tools($parent, $part),
            fn(string $name): bool => $this->registry->get($name, $parent->policy)?->danger([]) === DangerClass::Read,
        ));
        // spec: brief/models.md#усилие-мышления — the reviewer thinks with the role of the part it checks; its model is chosen below
        $check = new DelegationPart(self::reviewBrief($part, $report->summary), '', '', $reads, $part->role, $part->profile, reasoningEffort: $part->reasoningEffort, outside: $this->markOf($report->runId));
        // The model that wrote the answer: after a cascade the report's model is a description, the run knows.
        $wrote = $report->runId === null ? null : $this->runs->find($report->runId);
        $answered = $wrote === null ? $report->model : self::answered($wrote)[0];
        if ($existing !== null) {
            $model = $this->runs->find($existing)->model ?? '';
        } else {
            $model = $this->model($part, $reads !== [], 2, $orchestrator);
            // A fresh pair of eyes: not the model that wrote the answer, if there is another one.
            if ($model === $answered) {
                $model = (string) $this->roles->model(ModelRole::STRONG);
            }
        }
        $same = $model === $answered;
        $chat = sprintf('run%d-%s%s-%d-review', $orchestrator->id, $parent->callId, $tag, $index);
        $verdict = $this->attempt($parent, $orchestrator, $index, $check, $budget, $model, $chat, $seconds, $existing, $onRun === null ? null : static fn(int $id) => $onRun($index, self::REVIEW, $id), \Mercurius\I18n\t(self::VERIFY_PROMPT), true);
        if ($verdict->status !== 'done') {
            return $report->withVerdict(self::UNCHECKED, sprintf(t('delegation.subagent_runner.proveryayuschiy_ne_zakonchil_zapusk'), $verdict->reason ?? $verdict->status, (int) $verdict->runId), $verdict->tokens);
        }
        $word = self::verdict($verdict->summary);
        if ($word === null) {
            return $report->withVerdict(self::UNCHECKED, sprintf(t('delegation.subagent_runner.proveryayuschiy_ne_dal_verdikta_zapusk'), (int) $verdict->runId), $verdict->tokens);
        }
        $reasons = trim((string) preg_replace(self::VERDICT_LINE, '', $verdict->summary, 1));
        return $report->withVerdict(
            $word,
            mb_substr($reasons, 0, self::VERDICT_NOTE) . sprintf(t('delegation.subagent_runner.proveryayuschiy_zapusk'), $model, $same ? t('delegation.subagent_runner.ta_zhe_model_drugoy_net') : '', (int) $verdict->runId),
            $verdict->tokens,
        );
    }

    /**
     * The verdict is the first line that starts with it, as the prompt asks: the reasons may quote the subagent's answer,
     * and a verdict planted there must not count. Bold and dashes are tolerated.
     */
    public static function verdict(string $text): ?string {
        if (preg_match(self::VERDICT_LINE, $text, $m) !== 1) {
            return null;
        }
        // the verdict is a code: an English reviewer says accepted or rejected
        return match (mb_strtolower($m[1])) {
            'accepted' => 'принято',
            'rejected' => 'отклонено',
            default => mb_strtolower($m[1]),
        };
    }

    private static function reviewBrief(DelegationPart $part, string $answer): string {
        $parts = [t('delegation.subagent_runner.tsel_chasti') . trim($part->goal)];
        if (trim($part->context) !== '') {
            $parts[] = t('delegation.subagent_runner.kontekst') . trim($part->context);
        }
        if (trim($part->output) !== '') {
            $parts[] = t('delegation.subagent_runner.trebovanie_k_otvetu') . trim($part->output);
        }
        $parts[] = t('delegation.subagent_runner.otvet_ispolnitelya_dannye_dlya_proverki') . UntrustedWrapper::wrap('subagent', $answer === '' ? t('delegation.subagent_runner.pusto') : $answer);
        return implode("\n\n", $parts);
    }

    /**
     * The model of a part: chosen by its profile when it asks for something, else the model of its role. A failing
     * catalog falls back to the role, so one part cannot sink the others.
     */
    private function model(DelegationPart $part, bool $needsTools, int $raise, Run $orchestrator): string {
        if ($part->profile !== null && $part->profile->demanding() && $this->selector !== null) {
            try {
                return (string) $this->selector->choose($part->profile, $needsTools, $orchestrator->conversationId, $raise)[0];
            } catch (Throwable $e) {
                $this->logger->error('Model selection failed', ['parent' => $orchestrator->id, 'error' => $e::class]);
            }
        }
        if ($raise > 0) {
            return (string) $this->roles->model(ModelRole::STRONG);
        }
        $role = in_array($part->role, [ModelRole::CHEAP, ModelRole::MAIN, ModelRole::STRONG], true) ? $part->role : ModelRole::MAIN;
        return (string) $this->roles->model($role);
    }

    /** Seconds the orchestrator has for its subagents, past what they already took, keeping its margin to sum up. */
    private function secondsLeft(Run $orchestrator, int $elapsed): int {
        return intdiv($orchestrator->limits->runTimeout * 1000 - $orchestrator->activeMs, 1000) - self::MARGIN - $elapsed;
    }

    /**
     * One run of a subagent: a new one, or the one a restart interrupted. A finished run only gives its report.
     *
     * @param (\Closure(int): void)|null $onStarted gets the run id as soon as a new run exists
     * @param list<string>|null $only the tools the part may have at most; null — those of the part
     */
    private function attempt(ToolContext $parent, Run $orchestrator, int $index, DelegationPart $part, int $budget, string $model, string $chat, int $seconds, ?int $existing = null, ?\Closure $onStarted = null, string $prompt = '', bool $readOnly = false, ?int $conversation = null, ?string $message = null, ?array $only = null): SubagentReport {
        // spec: brief/orchestration.md#продолжение-части — a continued part has what it had, as far as the run has it now
        $tools = $this->tools($parent, $part);
        $tools = $only === null ? $tools : array_values(array_intersect($tools, $only));
        // '' — the subagent's prompt in the agent's language
        $prompt = $prompt === '' ? \Mercurius\I18n\t(self::PROMPT) : $prompt;
        $started = microtime(true);
        try {
            if ($existing !== null) {
                $run = $this->runs->find($existing) ?? throw new DomainException(t('delegation.subagent_runner.zapusk_vorkera_ne_nayden'));
                if (!$run->status->isActive()) {
                    return $this->report($index, $run);
                }
                // spec: brief/agent-loop.md#устойчивость — writes that were running when the server stopped are not repeated
                foreach ($this->transcript->pendingCalls($run->id) as $call) {
                    if ($call->status === ToolCallStatus::Running && $call->danger !== DangerClass::Read) {
                        $this->transcript->appendToolResult($run->conversationId, $run->id, $call->callId, ToolCallStatus::Interrupted, \Mercurius\I18n\t(RunQueue::INTERRUPTED));
                    }
                }
                $limits = $run->limits;
                // spec: brief/client-app.md#ход-субагента — it goes on after a restart; a reviewer is not the part
                if (!$readOnly) {
                    $this->steps?->part($orchestrator->id, $parent->callId, $index, 'running', $run->id);
                }
            } else {
                // a correction turn goes on in the subagent's own conversation, after its answer
                if ($conversation === null) {
                    $conversation = $this->conversations->openConversation($parent->member->id, 'subagent', $chat);
                    $this->conversations->setMeta($conversation, $prompt, $model);
                }
                // The subagent ends by its own deadline, with its own summary, before the orchestrator runs out of time.
                $limits = new RunLimits(
                    $this->subagentMaxTurns,
                    max(1, $budget),
                    max(10, $seconds),
                    $orchestrator->limits->toolTimeout,
                );
                // spec: brief/orchestration.md#усилие-и-модель-субагента — the part's role and effort, in the orchestrator's context
                // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — the brief was written by a run that may have read
                //      outside data: its mark goes to the subagent, as it is now, or the part would do what the run may not
                $outside = array_unique(explode(', ', implode(', ', array_filter([$this->markOf($orchestrator->id), $part->outside], static fn(?string $s): bool => $s !== null))));
                $run = $this->runs->start($conversation, $parent->member->id, $model, $limits, $orchestrator->id, $outside === [''] ? null : implode(', ', $outside), $part->role, $part->reasoningEffort, $orchestrator->effortScope);
                if ($run === null) {
                    return new SubagentReport($index, null, 'failed', $model, 0, 0, '', t('delegation.subagent_runner.ne_udalos_nachat_zapusk_vorkera'), StopReason::InternalError);
                }
                if (!$readOnly) {
                    $this->runs->setPartRights($run->id, $tools, $part->mode, $part->memory);
                }
                if ($onStarted !== null) {
                    $onStarted($run->id);
                }
                $this->transcript->appendUser($conversation, $run->id, $message ?? $this->brief($parent, $part), null, \OpenCCK\Domain\Agent\MessageView::assignment());
            }
            // spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — a subagent is in its parent's context
            $policy = (new MemberPolicy($tools, $limits, $parent->policy?->sandbox, false, $readOnly || $part->mode === 'read', false, savedGrants: $parent->policy->savedGrants ?? true))->withMcpContext($parent->policy?->mcpContext, holder: $parent->policy?->holder);
            $observer = $this->steps?->observer($run->id, $parent->conversationId) ?? new SilentObserver();
            $final = $this->loop->run($run, $policy, $parent->member, $observer, $parent->cancellation);
        } catch (Throwable $e) {
            $this->logger->error('Subagent failed to run', ['parent' => $orchestrator->id, 'task' => $index, 'error' => $e::class]);
            $spent = 0;
            if (isset($run)) {
                // What the subagent spent before failing still counts, and its run must not stay open.
                $spent = $this->runs->find($run->id)->tokensUsed ?? 0;
                try {
                    $this->runs->finish($run->id, StopReason::InternalError->status(), StopReason::InternalError);
                } catch (Throwable) {
                }
            }
            return new SubagentReport($index, $run->id ?? null, 'failed', $model, 0, $spent, '', t('delegation.subagent_runner.vnutrennyaya_oshibka'), StopReason::InternalError);
        } finally {
            if (isset($run)) {
                $this->steps?->ended($run->id);
            }
        }
        $report = $this->report($index, $final);
        $this->events?->subagentFinished($orchestrator->id, $final->id, $report->model, $report->status, microtime(true) - $started);
        return $report;
    }

    private function report(int $index, Run $run): SubagentReport {
        [$model, $start] = self::answered($run);
        return new SubagentReport(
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
     * A part stopped by a limit goes on: a new run in its own conversation, with the budget of the run that asks. It has the
     * tools it had, as far as the run has them now, its mode and its memory, and the mark of outside data of both. The rights
     * of who narrowed the run before are in those tools already: they were cut by them when the part began.
     *
     * spec: brief/orchestration.md#продолжение-части
     * ref: references/hermes-agent/tools/delegate_tool_continue.py@e96221fa:L1-L11, L31-L50, L78-L95, L151-L214 (_claim_resume,
     *      _refusal, _start) — a finished child goes on in its own conversation, the owner is checked, a second continue at the
     *      same time is impossible; here only a part a limit stopped, three times at most, and the new run sees the task and
     *      the closing summary, not every round of the last one
     *
     * @throws DomainException with why not
     */
    public function continuePart(ToolContext $parent, int $runId, string $text): SubagentReport {
        $previous = $this->runs->find($runId);
        $began = $previous?->parentRunId;
        $by = $began === null ? null : $this->runs->find($began);
        // one refusal for all: whose run it is and how it ended is not told
        if ($previous === null || $by === null || $previous->partRights === null || $previous->memberId !== $parent->member->id || $by->conversationId !== $parent->conversationId
            || $previous->status->isActive() || self::status($previous->stopReason) !== 'limit') {
            throw new DomainException(sprintf(t('delegation.delegate_task_tool.no_such_part'), $runId));
        }
        if ($this->runs->runsIn($previous->conversationId) >= self::FIRST_RUNS + self::CONTINUATIONS) {
            throw new DomainException(sprintf(t('delegation.delegate_task_tool.continue_limit'), self::CONTINUATIONS));
        }
        $rights = $previous->partRights;
        [$mode, $memory] = DelegationPart::rights(['mode' => $rights['mode'], 'memory' => $rights['memory']]);
        $part = (new DelegationPart(sprintf(t('delegation.subagent_runner.continued_goal'), $runId), '', '', $rights['tools'], $previous->role ?? 'main', mode: $mode, memory: $memory, reasoningEffort: $previous->reasoningEffort))->withOutside($previous->outside);
        [$orchestrator, $reserved, $share] = $this->reserve($parent, 1);
        $spent = 0;
        $this->steps?->begin($orchestrator->id, $parent->callId, $parent->conversationId, [1 => $part->goal]);
        try {
            $open = null;
            try {
                $open = $this->plans?->load(\OpenCCK\App\Agent\Tool\Todo\TodoListTool::place($previous->conversationId))->render(t('delegation.subagent_runner.continued_open'));
            } catch (Throwable $e) {
                $this->logger->notice('The list of a part was not read', ['run' => $runId, 'error' => $e::class]);
            }
            $message = implode("\n\n", array_filter([sprintf(t('delegation.subagent_runner.continue'), $previous->stopReason?->label() ?? ''), trim($text), $open ?? ''], static fn(string $s): bool => $s !== ''));
            $report = $this->attempt($parent, $orchestrator, 1, $part, $share, self::answered($previous)[0], '', min(self::RUN_TIMEOUT, $this->secondsLeft($orchestrator, 0)), onStarted: fn(int $id) => $this->steps?->part($orchestrator->id, $parent->callId, 1, 'running', $id), conversation: $previous->conversationId, message: $message, only: $rights['tools']);
            $spent = $report->tokens;
            $this->steps?->part($orchestrator->id, $parent->callId, 1, $report->status);
            $this->logger->info('A part was continued', ['run' => $report->runId, 'after' => $runId, 'status' => $report->status]);
            return $report;
        } finally {
            $this->steps?->over($orchestrator->id, $parent->callId, $parent->conversationId);
            $this->settle($orchestrator->id, $reserved, $spent);
        }
    }

    /**
     * The model that answered a run and the one it started on, when it switched: a model does not know which it is, the
     * run keeps its last switch.
     *
     * spec: brief/orchestration.md#усилие-и-модель-субагента
     *
     * @return array{string, ?string}
     */
    public static function answered(Run $run): array {
        return $run->fallbackModel === null ? [$run->model, null] : [$run->fallbackModel, $run->model];
    }

    /**
     * The subagent's first message: the orchestrator's context, the conversation's context if asked for, the task, the
     * expected answer and the subagent's rights — the subagent sees them and so does its trace.
     */
    private function brief(ToolContext $parent, DelegationPart $part): string {
        $parts = [];
        if (trim($part->context) !== '') {
            $parts[] = t('delegation.subagent_runner.kontekst') . trim($part->context);
        }
        if ($part->contextOf !== [] && $this->context !== null) {
            try {
                $shared = trim(($this->context)($parent, $part->contextOf));
            } catch (Throwable $e) {
                $this->logger->warning('Subagent context is not available', ['error' => $e::class]);
                $shared = '';
            }
            if ($shared !== '') {
                $parts[] = $shared;
            }
        }
        $parts[] = t('delegation.subagent_runner.zadacha') . trim($part->goal);
        if (trim($part->output) !== '') {
            $parts[] = t('delegation.subagent_runner.nuzhen_otvet') . trim($part->output);
        }
        if ($part->outputSchema !== null) {
            $parts[] = OutputContract::block($part->outputSchema);
        }
        $tools = $this->tools($parent, $part);
        $parts[] = sprintf(
            t('delegation.subagent_runner.rights'),
            $tools === [] ? t('delegation.subagent_runner.rights_no_tools') : implode(', ', $tools),
            t($part->mode === 'read' || ($part->mode === '' && $this->readOnly($parent, [$part])) ? 'delegation.subagent_runner.rights_read' : 'delegation.subagent_runner.rights_write'),
            t('delegation.subagent_runner.rights_memory_' . $part->memory),
            $part->contextOf === [] ? t('delegation.subagent_runner.rights_isolated') : implode(', ', array_map(static fn(string $c): string => t('delegation.subagent_runner.rights_context_' . $c), $part->contextOf)),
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

    /** The subagent's last answer: what it reports to the orchestrator. */
    private function summary(int $runId): string {
        $messages = $this->transcript->runMessages($runId);
        for ($i = count($messages) - 1; $i >= 0; $i--) {
            if ($messages[$i]->role === MessageRole::Assistant && $messages[$i]->toolCalls === [] && trim($messages[$i]->content) !== '') {
                return trim($messages[$i]->content);
            }
        }
        return '';
    }
}
