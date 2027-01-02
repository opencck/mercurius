<?php

declare(strict_types=1);

namespace OpenCCK\App\Job;

use Amp\Future;
use Amp\NullCancellation;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Mercurius\Llm\MessageRole;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\ParseMode;
use OpenCCK\App\Agent\AgentLoop;
use OpenCCK\App\Agent\ChatlessRuns;
use OpenCCK\App\Agent\PromptBuilder;
use OpenCCK\App\Agent\SilentObserver;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Agent\Tool\ToolRegistry;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\Domain\Agent\EffortScope;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Job\HeldReport;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Job\JobRun;
use OpenCCK\Domain\Repository\JobRunRepository;
use OpenCCK\Domain\Job\Schedule;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\JobRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\RunRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\async;

use function Mercurius\I18n\t;

/**
 * Runs the jobs that are due: the next run is moved first, so a crash does not repeat it; each run is a fresh
 * conversation that cannot set new jobs, knows its number and the last result, and asks the owner by a card for an
 * irreversible step (a saved grant needs no card); the
 * scheduler, not the agent, delivers the result — after the quiet hours if it came during them. A job run spends at most
 * $tokenBudget tokens; a job by event runs on a webhook with the event given as data.
 *
 * spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов
 * ref: references/hermes-agent/cron/jobs.py@e96221fa:L2642-L2676 (advance_next_runs) — the next run advanced before the
 *      run; references/hermes-agent/cron/scheduler.py@e96221fa:L2540 (run_job) — a fresh session per job, delivery by the
 *      scheduler; here missed runs during a downtime catch up once and a job run has no irreversible steps
 */
final class Scheduler implements ChatlessRuns {
    /** A run sets up no other job; job_manage is there to read the list, job_finish to end the run's own job. */
    public const JOB_TOOLS = ['job_create', 'job_finish'];
    /** spec: brief/scheduler.md#завершение-задания-из-запуска */
    private const FINISH = 'job_finish';
    /** spec: brief/scheduler.md#разрешения-задания — nobody answers a card in a job run: no tool is asked for there */
    private const NOT_ASKED = ['request_tool'];
    /**
     * The only tools of the self-review job: it reads traces, spend, history and skills and proposes changes.
     *
     * spec: brief/self-improvement.md#самоулучшение — the self-review has a white list of tools
     */
    public const SELF_REVIEW_TOOLS = ['trace_review', 'spending', 'self_info', 'history_search', 'experience_search', 'memory_search', 'skill_view', 'improvement_propose'];
    /** The answer of a run when there is nothing to tell: the result is kept, nothing is delivered. */
    public const SILENT = \OpenCCK\App\Agent\Silence::MARKER;
    public const MESSENGER = 'job';
    private const BATCH = 5;
    private const REPORT_MAX = 3500;
    /** characters of one skill and of all the skills of a job in the first message */
    private const SKILL_MAX = 20_000;
    private const SKILLS_MAX = 40_000;

    /** @var Closure(): DateTimeImmutable */
    private readonly Closure $now;
    /** @var array<int, true> jobs whose next run the owner asked for right now */
    private array $askedNow = [];

    /**
     * @param array{int, int}|null $quiet quiet hours [from, to) in the owner's zone; null — none
     * @param (Closure(): DateTimeImmutable)|null $now
     * @param positive-int $tokenBudget tokens per job run, below the owner's run budget
     */
    public function __construct(
        private readonly JobRepository $jobs,
        private readonly AgentLoop $loop,
        private readonly RunRepository $runs,
        private readonly TranscriptRepository $transcript,
        private readonly ConversationRepository $conversations,
        private readonly MemberRepository $members,
        private readonly PolicyService $policies,
        private readonly ToolRegistry $registry,
        private readonly Messenger $messenger,
        private readonly string $model,
        private readonly DateTimeZone $zone,
        private readonly ?array $quiet,
        private readonly LoggerInterface $logger,
        ?Closure $now = null,
        private readonly int $tokenBudget = 300_000,
        /** @var (Closure(string): string)|null the text an address gives now (through the guard of internal addresses) */
        private readonly ?Closure $fetch = null,
        /** the daily cap of reports the owner did not ask for right now; null — no cap */
        private readonly ?ProactiveBudget $budget = null,
        /** a member's own time zone and quiet hours; null — the owner's for everyone */
        private readonly ?MemberClock $clock = null,
    ) {
        $this->now = $now ?? static fn(): DateTimeImmutable => new DateTimeImmutable();
    }

    /** The zone a member's jobs run by: their own, else the owner's (spec: brief/members.md#несколько-пользователей). */
    public function zone(?int $memberId = null): DateTimeZone {
        return $this->clock === null || $memberId === null ? $this->zone : $this->clock->zone($memberId);
    }

    /**
     * The zone a job keeps: its project's, else its member's.
     *
     * spec: brief/scheduler.md#часовой-пояс-проекта
     * ref: references/hermes-agent/cron/jobs.py@e96221fa:L1815-L1816 (create_job, timezone) — a zone pinning the wall
     *      clock of a schedule; here the zone belongs to the place of the job, not to the job
     */
    public function zoneOf(Job $job): DateTimeZone {
        return $this->clock === null ? $this->zone : $this->clock->zoneFor($job->memberId, $job->projectId);
    }

    /** A project's clock changed: its active jobs by a schedule count their next runs by the new one. */
    public function rescheduleProject(int $projectId): void {
        foreach ($this->jobs->ofProjects([$projectId]) as $job) {
            if ($job->byEvent() || $job->byMessage() || $job->status !== Job::ACTIVE) {
                continue;
            }
            try {
                $next = Schedule::parse($job->schedule)->next(($this->now)(), $this->zoneOf($job), true);
            } catch (Throwable) {
                continue;
            }
            if ($next !== null) {
                $this->jobs->setNext($job->id, $next);
            }
        }
    }

    /** Whether a moment falls in the quiet hours of a job's place. */
    public function quietFor(DateTimeImmutable $at, Job $job): bool {
        $quiet = $this->clock === null ? $this->quiet : $this->clock->quietFor($job->memberId, $job->projectId);
        return self::within((int) $at->setTimezone($this->zoneOf($job))->format('G'), $quiet);
    }

    /** One pass: held reports out of the quiet hours, then the due jobs, each in its own fiber. */
    public function tick(bool $wait = false): void {
        $now = ($this->now)();
        // spec: brief/scheduler.md#вопрос-задания — a question past its time closes, the job runs again by its schedule
        try {
            $this->questions?->expire();
        } catch (Throwable $e) {
            $this->logger->warning('Job questions were not expired', ['error' => $e::class]);
        }
        $this->prune($now);
        $this->sendHeld($now);
        $futures = [];
        foreach ($this->jobs->due($now, self::BATCH) as $job) {
            try {
                $next = Schedule::parse($job->schedule)->next($now, $this->zoneOf($job));
            } catch (Throwable) {
                $this->jobs->setStatus($job->id, Job::PAUSED);
                continue;
            }
            if (!$this->jobs->claim($job->id, $now, $next)) {
                continue;
            }
            $futures[] = async(fn() => $this->run($job));
        }
        if ($wait) {
            foreach ($futures as $future) {
                $future->await();
            }
        }
    }

    /**
     * The reports that wait, those of one job in one message: the day's cap counts messages, and a person reads three
     * results of a job better together. The jobs go by their oldest report.
     *
     * spec: brief/scheduler.md#очередь-итогов
     */
    private function sendHeld(DateTimeImmutable $now): void {
        $byJob = [];
        $old = $now->modify('-' . HeldReport::DAYS . ' days');
        foreach ($this->jobs->held() as $held) {
            if ($held->heldAt < $old) {
                $this->jobs->dropHeld($held->jobId, [$held->id]);
                $this->logger->notice('A held job report was dropped: too old', ['job' => $held->jobId, 'run' => $held->number]);
                continue;
            }
            $byJob[$held->jobId][] = $held;
        }
        foreach ($byJob as $id => $reports) {
            $job = $this->jobs->find($id);
            if ($job === null || $this->quietFor($now, $job)) {
                continue;
            }
            if ($this->budget !== null && !$this->budget->take()) {
                break;
            }
            $failure = $this->deliver($job, self::together($reports));
            if ($failure !== null && !$failure['permanent']) {
                continue;
            }
            $this->jobs->dropHeld($id, array_map(static fn(HeldReport $h): int => $h->id, $reports));
            if ($failure !== null) {
                $this->jobs->noteResult($id, sprintf(t('job.job_scheduler.delivery_refused'), $failure['reason']));
            }
        }
    }

    /**
     * Reports in the order of their runs; when they do not fit one message, the oldest stay in the log of runs.
     *
     * @param non-empty-list<HeldReport> $reports
     */
    private static function together(array $reports): string {
        $parts = [];
        $room = self::REPORT_MAX;
        foreach (array_reverse($reports) as $held) {
            $part = $held->report . ($held->note === '' ? '' : "\n\n" . $held->note);
            $room -= mb_strlen($part);
            if ($room < 0 && $parts !== []) {
                break;
            }
            array_unshift($parts, $part);
        }
        $left = count($reports) - count($parts);
        return ($left === 0 ? '' : sprintf(t('job.held.more'), $left) . "\n\n") . implode("\n\n", $parts);
    }

    /**
     * The owner named an hour inside the quiet hours for this job (daily:05:00, a one-off at night): its report
     * goes then. A run that catches up a missed one at night still waits for the morning.
     */
    public function namedQuietHour(Job $job): bool {
        try {
            $schedule = Schedule::parse($job->schedule);
        } catch (Throwable) {
            return false;
        }
        $hour = match ($schedule->kind) {
            'daily', 'weekly' => preg_match('~(\d{2}):\d{2}$~', $schedule->value, $m) === 1 ? (int) $m[1] : null,
            'once' => (int) (new DateTimeImmutable($schedule->value))->setTimezone($this->zoneOf($job))->format('G'),
            default => null,
        };
        return $hour !== null && self::within($hour, $this->clock === null ? $this->quiet : $this->clock->quietFor($job->memberId, $job->projectId));
    }

    /**
     * The next run of the job is asked for right now (run_now): its report goes at once, quiet hours or not.
     *
     * spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов
     */
    public function askNow(int $jobId): bool {
        $this->askedNow[$jobId] = true;
        return $this->jobs->setNext($jobId, new DateTimeImmutable());
    }

    public function isQuiet(DateTimeImmutable $at, ?int $memberId = null): bool {
        return $this->quietHour((int) $at->setTimezone($this->zone($memberId))->format('G'), $memberId);
    }

    private function quietHour(int $hour, ?int $memberId): bool {
        return self::within($hour, $this->clock === null || $memberId === null ? $this->quiet : $this->clock->quiet($memberId));
    }

    /** @param array{int, int}|null $quiet */
    private static function within(int $hour, ?array $quiet): bool {
        if ($quiet === null) {
            return false;
        }
        [$from, $to] = $quiet;
        return $from > $to ? ($hour >= $from || $hour < $to) : ($hour >= $from && $hour < $to);
    }

    /**
     * Runs a job by event that the caller has claimed; the event is data, not instructions.
     *
     * @return Future<null>
     */
    public function runEvent(Job $job, string $event): Future {
        return async(fn() => $this->run($job, $event));
    }

    /**
     * Runs a job by a message that the caller has claimed; the messages are data, not instructions.
     *
     * spec: brief/scheduler.md#задание-по-сообщению
     *
     * @return Future<null>
     */
    public function runMessage(Job $job, string $messages): Future {
        return async(fn() => $this->run($job, $messages, 'message'));
    }

    /** A run of a job: its conversation is on the channel "job". */
    /** The job whose run speaks in a conversation; null — the conversation is not a run of a job. */
    public static function jobOf(\OpenCCK\Domain\Agent\ConversationMeta $meta): ?int {
        return $meta->messenger === self::MESSENGER && preg_match('~^job-(\d+)-\d+$~', $meta->chatId, $m) === 1 ? (int) $m[1] : null;
    }

    /** @var array<int, string> jobs that end after their current run, and why */
    private array $finishing = [];

    /**
     * The current run of the job asked to end it: the job is over once the run has reported. Kept in memory — a restart
     * in between leaves the job going, never ends it without a word.
     *
     * spec: brief/scheduler.md#завершение-задания-из-запуска
     */
    public function finishAfterRun(int $jobId, string $reason): void {
        $this->finishing[$jobId] = SecretMasker::mask($reason);
    }

    /** Whether a run may end its job: a one-off ends by itself, the agent's own jobs are settings of its owner. */
    private static function mayFinish(Job $job): bool {
        return !str_starts_with($job->schedule, 'once:') && !in_array($job->title, [Initiative::TITLE, 'self-review'], true);
    }

    public function owns(Run $run): bool {
        return $this->conversations->meta($run->conversationId)?->messenger === self::MESSENGER;
    }

    /**
     * Goes on with a job run: after the owner's decision ($decided) or after a restart.
     *
     * spec: brief/members.md#решения-владельца-о-правах — an action that needs approval sends the card, a saved grant lets
     *       it run without one
     */
    public function continueRun(Run $run, bool $decided): void {
        $meta = $this->conversations->meta($run->conversationId);
        if ($meta === null || preg_match('~^job-(\d+)-(\d+)$~', $meta->chatId, $m) !== 1) {
            return;
        }
        $job = $this->jobs->find((int) $m[1]);
        $member = $this->members->find($run->memberId);
        if ($job === null || $member === null) {
            $this->logger->warning('Job run cannot go on: the job or its owner is gone', ['run' => $run->id]);
            return;
        }
        if ($decided) {
            $run = $this->runs->transition($run->id, RunStatus::WaitingApproval, RunStatus::Running);
            if ($run === null) {
                return;
            }
        }
        $number = (int) $m[2];
        async(function () use ($job, $member, $run, $number): void {
            $started = ($this->now)();
            $failed = false;
            try {
                $text = $this->complete($job, $number, $this->loop->run($run, $this->policy($member, $job, $this->projectOf($job)), $member, new SilentObserver(), new NullCancellation()));
            } catch (Throwable $e) {
                $this->logger->error('Job run failed', ['job' => $job->id, 'error' => $e::class]);
                $text = t('job.job_scheduler.zapusk_ne_udalsya_vnutrennyaya_oshibka');
                $failed = true;
            }
            $this->report($job, $number, $text, $job->byEvent() || $job->byMessage(), $started, $failed);
            // a job that ended itself loses its grants, as after an ordinary run
            $ended = $this->jobs->find($job->id);
            if ($ended !== null && $ended->status === Job::DONE && $this->needs !== null) {
                ($this->needs)($ended);
            }
        });
    }

    private function run(Job $job, ?string $event = null, string $source = 'webhook'): void {
        $number = $job->runs + 1;
        $started = ($this->now)();
        unset($this->finishing[$job->id]);
        // spec: brief/scheduler.md#вопрос-задания — while a person has not answered, the job does not run
        if ($this->questions?->waits($job->id) !== null) {
            $this->logger->info('Job run skipped: its question waits for an answer', ['job' => $job->id]);
            $this->jobs->finish($job->id, $job->lastResult ?? '');
            $this->logRun($job, $number, $started, JobRun::WAITS, '');
            return;
        }
        // spec: brief/scheduler.md#наблюдение-за-страницей — a watched address: the model only when what it gives changed
        // ref: references/hermes-agent/cron/scheduler.py@e96221fa — hermes runs a pre-check script and skips the agent when
        //      it says nothing changed; here the check is the fingerprint of the page, kept in the job
        if ($event === null && $job->watchUrl !== null && $this->fetch !== null) {
            try {
                $page = ($this->fetch)($job->watchUrl);
            } catch (Throwable $e) {
                $this->report($job, $number, sprintf(t('job.job_scheduler.watch_failed'), $job->watchUrl, mb_substr($e->getMessage(), 0, 200)), false, $started, true);
                return;
            }
            $hash = hash('sha256', $page);
            if ($hash === $job->watchHash) {
                $this->jobs->finish($job->id, $job->lastResult ?? '');
                $this->logRun($job, $number, $started, JobRun::UNCHANGED, '');
                return;
            }
            $this->jobs->setWatchHash($job->id, $hash);
            $event = mb_substr($page, 0, 20_000);
            $source = 'watch:' . $job->watchUrl;
        }
        // spec: brief/scheduler.md#проверка-перед-запуском-и-лимит-задания — no work, no model: an empty output skips the
        //       run, a failure of the check is reported, an output goes into the run as data
        if ($event === null && $job->check !== '' && $this->check !== null) {
            try {
                $project = $this->projectOf($job);
                $member = $this->runnerOf($job, $project);
                $scopes = $project === null ? ['job:' . $job->id] : ['job:' . $job->id, 'project:' . $project->id];
                $checked = $this->check->run($job, $member, $this->policy($member, $job, $project), $scopes, !$job->trusted && $job->origin !== null, new NullCancellation());
            } catch (Throwable $e) {
                $this->logger->error('Job check failed', ['job' => $job->id, 'error' => $e::class]);
                $checked = ['skip' => false, 'output' => '', 'error' => t('job.job_scheduler.zapusk_ne_udalsya_vnutrennyaya_oshibka'), 'hash' => ''];
            }
            if ($checked['error'] !== null) {
                $alarm = sprintf(t('job.check.failed'), $checked['error']);
                // spec: brief/scheduler.md#сторож-изменений — the same failure again is no news: a job every five minutes
                //       would fill the night with one sentence
                $last = $this->log?->last($job->id);
                if ($last !== null && $last->outcome === JobRun::FAILED && $last->result === mb_substr($alarm, 0, JobRun::RESULT_MAX)) {
                    $this->jobs->finish($job->id, $job->lastResult ?? '');
                    $this->logRun($job, $number, $started, JobRun::FAILED, $alarm);
                    return;
                }
                $this->report($job, $number, $alarm, false, $started, true);
                if ($this->needs !== null) {
                    ($this->needs)($this->jobs->find($job->id) ?? $job);
                }
                return;
            }
            // spec: brief/scheduler.md#сторож-изменений — the same output: neither the model nor a word; a person who
            //       asked for the run now gets it
            // ref: references/hermes-agent/cron/monitor.py@e96221fa:L155-L199 (check_monitor) — the exact output by its
            //      hash, the first look is a change, the state is written when the change is found, a failure leaves it;
            //      the last output itself is not kept here, and no diff is given
            if ($job->onChange) {
                if ($checked['hash'] === $job->checkHash && !isset($this->askedNow[$job->id])) {
                    $this->jobs->finish($job->id, $job->lastResult ?? '');
                    $this->logRun($job, $number, $started, JobRun::UNCHANGED, '');
                    return;
                }
                $this->jobs->setCheckHash($job->id, $checked['hash']);
            }
            if ($checked['skip']) {
                $this->logger->info('Job run skipped by its check', ['job' => $job->id]);
                $this->jobs->finish($job->id, $job->lastResult ?? '');
                $this->logRun($job, $number, $started, JobRun::SKIPPED, '');
                return;
            }
            // spec: brief/scheduler.md#задание-без-модели — the output is the report
            // ref: references/hermes-agent/cron/scheduler.py@e96221fa:L1505-L1557 (_run_no_agent_job) — the output goes out
            //      as it is, an empty one is silence, a failure is told; here masked, bounded and never as markup
            if ($job->noModel) {
                $this->report($job, $number, $checked['output'], false, $started, literal: true);
                return;
            }
            $event = mb_substr($checked['output'], 0, JobCheck::OUTPUT_MAX);
            $source = 'check';
        }
        $failed = false;
        try {
            $text = $this->execute($job, $number, $event, $source);
        } catch (Throwable $e) {
            $this->logger->error('Job run failed', ['job' => $job->id, 'error' => $e::class]);
            $text = t('job.job_scheduler.zapusk_ne_udalsya_vnutrennyaya_oshibka');
            $failed = true;
        }
        $this->report($job, $number, $text, $event !== null && ($source === 'webhook' || $source === 'message'), $started, $failed);
        // spec: brief/scheduler.md#разрешения-задания — what the run lacked goes to the owner as one card
        if ($this->needs !== null) {
            ($this->needs)($this->jobs->find($job->id) ?? $job);
        }
    }

    private ?JobRunRepository $log = null;
    private int $keepDays = 90;
    private ?DateTimeImmutable $pruned = null;
    /** @var array<int, Run> the last model run of each job, until the log takes it */
    private array $spent = [];
    /** @var array<int, int> tokens of a run the log already counted: a run that waited for a decision goes on later */
    private array $counted = [];

    /**
     * spec: brief/scheduler.md#журнал-запусков-заданий
     *
     * @param positive-int $keepDays how long the runs are kept
     */
    public function useRunLog(JobRunRepository $log, int $keepDays): void {
        $this->log = $log;
        $this->keepDays = $keepDays;
    }

    /** the outcomes a person may want to look at: a silent or a skipped run is not one */
    private const TOLD = [JobRun::DONE, JobRun::FAILED, JobRun::APPROVAL];
    /** @var (\Closure(Job): void)|null */
    private ?\Closure $ended = null;

    /**
     * spec: brief/client-app.md#отметки-проектов
     *
     * @param \Closure(Job): void $ended told when a run ended with something to look at
     */
    public function onEnded(\Closure $ended): void {
        $this->ended = $ended;
    }

    /**
     * Keeps a run in the log: its outcome, the tokens of its model run (once each) and its result. The log is a record:
     * a failure to keep it never breaks the run.
     *
     * spec: brief/scheduler.md#журнал-запусков-заданий
     */
    private function logRun(Job $job, int $number, DateTimeImmutable $started, string $outcome, string $result): void {
        if ($this->ended !== null && in_array($outcome, self::TOLD, true)) {
            ($this->ended)($job);
        }
        $run = $this->spent[$job->id] ?? null;
        unset($this->spent[$job->id]);
        if ($this->log === null) {
            return;
        }
        $tokens = 0;
        if ($run !== null) {
            $tokens = max(0, $run->tokensUsed - ($this->counted[$run->id] ?? 0));
            if ($outcome === JobRun::APPROVAL) {
                $this->counted[$run->id] = $run->tokensUsed;
            } else {
                unset($this->counted[$run->id]);
            }
        }
        try {
            $this->log->add($job->id, $number, $job->projectId, $started, $outcome, $tokens, $result, $run?->id, ($run->outside ?? '') !== '', $this->actionsOf($run));
        } catch (Throwable $e) {
            $this->logger->warning('Job run was not logged', ['job' => $job->id, 'error' => $e::class]);
        }
    }

    /**
     * What the run and its subagents did outside, by the calls the store holds.
     *
     * spec: brief/scheduler.md#молчание-задания
     */
    private function actionsOf(?Run $run): string {
        if ($run === null) {
            return '';
        }
        try {
            return \OpenCCK\App\Agent\ActionsNote::outward($this->transcript->callsOfTree($run->id), fn(string $name): ?\OpenCCK\App\Agent\Tool\Tool => $this->registry->get($name));
        } catch (Throwable $e) {
            $this->logger->warning('The actions of a job run were not listed', ['run' => $run->id, 'error' => $e::class]);
            return '';
        }
    }

    /**
     * The last results of the jobs this job names, each in a frame of untrusted data, and whether any came from a run
     * that read outside data. Only jobs of the same project count: a job moved out of the project is left out.
     *
     * spec: brief/scheduler.md#журнал-запусков-заданий
     * ref: references/hermes-agent/cron/jobs.py@e96221fa (context_from) — the output of named jobs goes into the prompt;
     *      here from the log, by project, framed as untrusted
     *
     * @return array{string, bool}
     */
    private function sourcesOf(Job $job): array {
        if ($this->log === null || $job->projectId === null) {
            return ['', false];
        }
        $zone = $this->zoneOf($job);
        $parts = [];
        $marked = false;
        foreach (array_slice($this->log->sources($job->id), 0, 5) as $id) {
            $source = $this->jobs->find($id);
            if ($source === null || $source->projectId !== $job->projectId) {
                continue;
            }
            $run = $this->log->latest($id);
            if ($run === null) {
                $parts[] = sprintf(t('job.sources.none'), $id, $source->title);
                continue;
            }
            $marked = $marked || $run->outside;
            $parts[] = sprintf(t('job.sources.line'), $id, $source->title, $run->number, $run->startedAt->setTimezone($zone)->format('Y-m-d H:i'))
                . "\n" . UntrustedWrapper::wrap('job:' . $id, $run->result);
        }
        return [$parts === [] ? '' : "\n\n" . t('job.sources.head') . "\n" . implode("\n\n", $parts), $marked];
    }

    /** Forgets the runs older than the log keeps, once a day. */
    private function prune(DateTimeImmutable $now): void {
        if ($this->log === null || ($this->pruned !== null && $now < $this->pruned->modify('+1 day'))) {
            return;
        }
        $this->pruned = $now;
        try {
            $gone = $this->log->prune($now->modify('-' . $this->keepDays . ' days'));
            if ($gone > 0) {
                $this->logger->info('Job runs forgotten', ['runs' => $gone]);
            }
        } catch (Throwable $e) {
            $this->logger->warning('Job runs were not pruned', ['error' => $e::class]);
        }
    }

    /** @var (Closure(Job): void)|null */
    private ?Closure $needs = null;
    private ?JobCheck $check = null;
    private ?JobQuestions $questions = null;

    /** spec: brief/scheduler.md#вопрос-задания */
    public function useQuestions(JobQuestions $questions): void {
        $this->questions = $questions;
    }

    /** spec: brief/scheduler.md#проверка-перед-запуском-и-лимит-задания */
    public function useCheck(JobCheck $check): void {
        $this->check = $check;
    }

    /** @param Closure(Job): void $needs shows the owner the grants the last run of the job lacked */
    public function useNeeds(Closure $needs): void {
        $this->needs = $needs;
    }

    /**
     * @param string|null $text null — the run waits for the owner's decision
     * @param bool $failed the run, its check or its page failed: the text says how
     * @param bool $literal the text is the output of a command: shown as it is, nothing in it is markup
     */
    private function report(Job $job, int $number, ?string $text, bool $byEvent, ?DateTimeImmutable $started = null, bool $failed = false, bool $literal = false): void {
        // spec: brief/scheduler.md#завершение-задания-из-запуска — the end is always told, silence does not hide it
        $ending = $text === null ? null : ($this->finishing[$job->id] ?? null);
        if ($text !== null && $ending !== null) {
            unset($this->finishing[$job->id]);
            $said = \OpenCCK\App\Agent\Silence::autonomous($text) ? '' : mb_substr($text, 0, self::REPORT_MAX) . "\n\n";
            $text = $said . sprintf(t('job.finish.note'), $ending, $job->id);
        }
        $this->logRun($job, $number, $started ?? ($this->now)(), match (true) {
            $failed => JobRun::FAILED,
            $text === null => JobRun::APPROVAL,
            $ending !== null => JobRun::DONE,
            \OpenCCK\App\Agent\Silence::autonomous($text) => JobRun::SILENT,
            default => JobRun::DONE,
        }, $text ?? '');
        if ($text === null) {
            // The card went to the owner; the run goes on after the decision and reports then.
            $this->jobs->finish($job->id, t('job.job_scheduler.zhdet_podtverzhdeniya_vladeltsa'));
            $this->deliver($job, sprintf(t('job.job_scheduler.zadanie_zhdet_vashego_podtverzhdeniya'), $job->id, $job->title, $byEvent ? t('job.job_scheduler.sobytie') : t('job.job_scheduler.zapusk'), $number));
            return;
        }
        // spec: brief/scheduler.md#молчание-задания — the marker at the start, at the end or alone on a line
        if ($ending === null && \OpenCCK\App\Agent\Silence::autonomous($text)) {
            // ref: references/hermes-agent/cron/scheduler.py@e96221fa:L543-L575 — [SILENT] is not delivered
            $this->jobs->finish($job->id, mb_substr($text, 0, 2000));
            return;
        }
        $report = sprintf(t('job.job_scheduler.report'), $byEvent ? '⚡' : '⏰', $job->id, $job->title, $byEvent ? t('job.job_scheduler.sobytie') : t('job.job_scheduler.zapusk'), $number, match (true) {
            $literal => self::literal($text),
            $ending === null => mb_substr($text, 0, self::REPORT_MAX),
            default => $text,
        });
        // spec: brief/scheduler.md#инициатива-агента — quiet hours and the daily cap of initiative messages
        // spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов — a job at an hour the owner named reports then,
        // quiet hours or not: the owner asked for it at that time
        $asked = isset($this->askedNow[$job->id]);
        unset($this->askedNow[$job->id]);
        $quiet = !$asked && $this->quietFor(($this->now)(), $job) && !$this->namedQuietHour($job);
        $held = match (true) {
            $quiet => HeldReport::QUIET,
            $this->budget !== null && !$this->budget->take() => HeldReport::CAP,
            default => null,
        };
        $this->jobs->finish($job->id, mb_substr($text, 0, 2000));
        if ($ending !== null) {
            $this->questions?->withdraw($job->id);
            $this->jobs->setStatus($job->id, Job::DONE);
        }
        if ($held !== null) {
            $this->jobs->hold($job->id, $number, $report, $held);
            return;
        }
        $failure = $this->deliver($job, $report);
        if ($failure === null) {
            return;
        }
        if ($failure['permanent']) {
            $this->jobs->noteResult($job->id, sprintf(t('job.job_scheduler.delivery_refused'), $failure['reason']));
            return;
        }
        $this->jobs->hold($job->id, $number, $report, HeldReport::DELIVERY, sprintf(t('job.job_scheduler.delivered_late'), $failure['reason']));
    }

    /** The output of a command as a block of code: whole lines, as many as fit, and no markup of its own. */
    private static function literal(string $output): string {
        $output = str_replace('```', "\u{2019}\u{2019}\u{2019}", $output);
        $left = mb_strlen($output) - self::REPORT_MAX;
        if ($left > 0) {
            $head = mb_substr($output, 0, self::REPORT_MAX);
            $line = strrpos($head, "\n");
            $head = $line === false ? $head : substr($head, 0, $line);
            return "```\n" . $head . "\n```\n" . sprintf(t('job.report.cut'), mb_strlen($output) - mb_strlen($head));
        }
        return "```\n" . $output . "\n```";
    }

    private ?\OpenCCK\App\Skill\SkillLibrary $skills = null;
    /** @var (\Closure(string): ?string)|null the model of a role; null — the role has none */
    private ?\Closure $modelOf = null;

    /**
     * spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов — a job marked cheap runs on the model of the cheap role
     *
     * @param \Closure(string): ?string $modelOf
     */
    public function useModels(\Closure $modelOf): void {
        $this->modelOf = $modelOf;
    }

    /** @var (\Closure(Member, Job): string)|null the memory core for a job's run; '' where it must not go */
    private ?\Closure $core = null;
    /** @var (\Closure(Member, string, string): array{string, string})|null the rules and notes blocks of the place's MEMORY.md */
    private ?\Closure $placeMemory = null;

    /**
     * The MEMORY.md of the project a job works for: a job of a project gets the project's file as a chat of the project
     * does — its rules as instructions, its notes as reference data.
     *
     * spec: brief/memory.md#файл-памяти-места — a job of a project
     *
     * @param \Closure(Member, string, string): array{string, string} $read the runner, the channel and chat of the run
     */
    public function usePlaceMemory(\Closure $read): void {
        $this->placeMemory = $read;
    }

    /**
     * spec: brief/members.md#контекст-по-месту-и-аудитории — a job run knows its owner's memory core only when its report goes
     *       to the owner's private chat
     *
     * @param \Closure(Member, Job): string $core
     */
    public function useCore(\Closure $core): void {
        $this->core = $core;
    }

    /** spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — the index of skills goes to the runs of jobs too */
    public function useSkills(\OpenCCK\App\Skill\SkillLibrary $skills): void {
        $this->skills = $skills;
    }

    private ?\OpenCCK\Domain\Repository\ProjectRepository $projects = null;
    /** @var (\Closure(Member, string): bool)|null tells a member in their private place; false — not reachable now */
    private ?\Closure $inbox = null;

    /** spec: brief/scheduler.md#задания-проекта — a job of a project runs in the name of the project's owner, inside the project */
    public function useProjects(\OpenCCK\Domain\Repository\ProjectRepository $projects): void {
        $this->projects = $projects;
    }

    /** spec: brief/channels.md#домашний-мессенджер — the messenger of a member's private chat */
    private string $home = \OpenCCK\App\Service\HomeMessenger::PREFERRED;

    public function useHomeMessenger(string $home): void {
        $this->home = $home;
    }

    /** @var (\Closure(int, string, string, string): mixed)|null */
    private ?\Closure $mirror = null;

    /**
     * spec: brief/channels.md#поток-проекта-в-нескольких-местах — the outcome of a job goes to every place of its project
     *
     * @param \Closure(int, string, string, string): mixed $mirror the project, the chat, the topic and the report written there
     */
    public function useMirror(\Closure $mirror): void {
        $this->mirror = $mirror;
    }

    /**
     * spec: brief/scheduler.md#задания-проекта — a report goes to the owner of the project, a person or an agent
     *
     * @param \Closure(Member, string): bool $inbox
     */
    public function useInbox(\Closure $inbox): void {
        $this->inbox = $inbox;
    }

    /** The project of a job; null — the job belongs to its member alone. */
    private function projectOf(Job $job): ?\OpenCCK\Domain\Project\Project {
        if ($job->projectId === null) {
            return null;
        }
        return $this->projects?->find($job->projectId) ?? throw new \RuntimeException('the project of the job is gone');
    }

    /** In whose name a job runs: the owner of its project, else whoever set it. */
    private function runnerOf(Job $job, ?\OpenCCK\Domain\Project\Project $project): Member {
        if ($project !== null) {
            return ($project->ownerId === null ? $this->members->agentOwner() : $this->members->find($project->ownerId)) ?? throw new \RuntimeException('the owner of the project is gone');
        }
        return $this->members->find($job->memberId) ?? throw new \RuntimeException('member is gone');
    }

    private ?\OpenCCK\App\Service\ProjectPolicy $projectPolicy = null;

    /** spec: brief/members.md#политика-проекта — a job of a project runs with the project's rights */
    public function useProjectPolicy(\OpenCCK\App\Service\ProjectPolicy $policies): void {
        $this->projectPolicy = $policies;
    }

    /** A job cannot set jobs; irreversible steps ask the owner by a card or go by a saved grant. */
    private ?\OpenCCK\App\Service\SandboxHolders $holders = null;

    /** spec: brief/agent-loop.md#папка-контекста — a job of a project works in the project's folder */
    public function useSandboxHolders(\OpenCCK\App\Service\SandboxHolders $holders): void {
        $this->holders = $holders;
    }

    private function policy(Member $member, Job $job, ?\OpenCCK\Domain\Project\Project $project = null): MemberPolicy {
        $basePolicy = $project !== null && $this->projectPolicy !== null ? $this->projectPolicy->of($project) : $this->policies->forMember($member);
        // spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — a job of a project gets the project's
        //       connections, any other job its member's own
        // spec: brief/self-improvement.md#самоулучшение — the self-review has its white list and no connections
        $basePolicy = $job->title === 'self-review' ? $basePolicy->withMcpContext(null) : $basePolicy->withMcpContext($project !== null ? \OpenCCK\Domain\Agent\WorkContext::project($project->id) : \OpenCCK\Domain\Agent\WorkContext::member($member->id), open: true, holder: $project === null ? null : $this->holders?->forProject($project));
        $tools = array_values(array_diff($this->registry->names($basePolicy), self::JOB_TOOLS, self::NOT_ASKED));
        // spec: brief/scheduler.md#инструменты-задания — the job's own list only narrows: it is met with the policy at every run
        // ref: references/hermes-agent/cron/scheduler.py@e96221fa:L469-L500 (_resolve_cron_enabled_toolsets) — an empty list is
        //      «nothing», not «as by default»; names of tools here, not of sets
        if ($job->tools !== null) {
            // a command that outlives its call is waited for by a tool of its own
            $own = in_array('run_command', $job->tools, true) ? [...$job->tools, 'background_command'] : $job->tools;
            $tools = array_values(array_intersect($tools, $own));
        }
        if (self::mayFinish($job) && $this->registry->get(self::FINISH) !== null) {
            $tools[] = self::FINISH;
        }
        if ($job->title === 'self-review') {
            $tools = array_values(array_intersect($tools, self::SELF_REVIEW_TOOLS));
        }
        // spec: brief/scheduler.md#проверка-перед-запуском-и-лимит-задания — a job's own ceiling, never above every job's
        $budget = $job->tokenBudget > 0 ? min($job->tokenBudget, $this->tokenBudget) : $this->tokenBudget;
        $limits = $basePolicy->run->min(new RunLimits($basePolicy->run->maxTurns, max(1, $budget), $basePolicy->run->runTimeout, $basePolicy->run->toolTimeout));
        // spec: brief/agent-loop.md#папка-контекста — the folder of the project goes with the rest of the policy: without
        //       it the job worked in the owner's own folder and did not find what the chat of the project left
        return new MemberPolicy($tools, $limits, $basePolicy->sandbox, $basePolicy->mayRequestApproval, false, $basePolicy->irreversible, mcpContext: $basePolicy->mcpContext, mcpOpen: $basePolicy->mcpOpen, holder: $basePolicy->holder);
    }

    /**
     * The tools a run of the job may have by the policy now, whatever its own list says.
     *
     * @return list<string>
     */
    public function toolsFor(Job $job): array {
        try {
            $project = $this->projectOf($job);
            $member = $this->runnerOf($job, $project);
            $policy = $project !== null && $this->projectPolicy !== null ? $this->projectPolicy->of($project) : $this->policies->forMember($member);
            $policy = $policy->withMcpContext($project !== null ? \OpenCCK\Domain\Agent\WorkContext::project($project->id) : \OpenCCK\Domain\Agent\WorkContext::member($member->id), open: true);
        } catch (\RuntimeException) {
            return [];
        }
        return array_values(array_diff($this->registry->names($policy), self::JOB_TOOLS, self::NOT_ASKED));
    }

    /**
     * The text of the skills of a job for the first message of its run, and how many were found.
     *
     * spec: brief/scheduler.md#инструменты-задания
     *
     * @param list<string> $names
     */
    public function skillsOf(Job $job, array $names): string {
        if ($names === [] || $this->skills === null) {
            return '';
        }
        $project = $this->projectOf($job);
        $member = $this->runnerOf($job, $project);
        $parts = [];
        $room = self::SKILLS_MAX;
        foreach ($names as $name) {
            $skill = $this->skills->view($member, $project, $name, null, new \Amp\TimeoutCancellation(30));
            if ($skill === null) {
                $parts[] = sprintf(t('job.skills.missing'), $name);
                continue;
            }
            $text = mb_substr($skill['text'], 0, min(self::SKILL_MAX, max(0, $room)));
            $room -= mb_strlen($text);
            $parts[] = '## ' . $name . "\n" . $text . (mb_strlen($text) < mb_strlen($skill['text']) ? "\n" . sprintf(t('job.skills.cut'), $name) : '');
        }
        return "\n\n" . t('job.skills.head') . "\n\n" . implode("\n\n", $parts);
    }

    /** Whether a skill of this name is found in a run of the job. */
    public function knowsSkill(Job $job, string $name): bool {
        try {
            $project = $this->projectOf($job);
            return $this->skills?->view($this->runnerOf($job, $project), $project, $name, null, new \Amp\TimeoutCancellation(30), false) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    private function execute(Job $job, int $number, ?string $event, string $source = 'webhook'): ?string {
        $project = $this->projectOf($job);
        $member = $this->runnerOf($job, $project);
        $policy = $this->policy($member, $job, $project);
        $chat = sprintf('job-%d-%d', $job->id, $number);
        $conversation = $this->conversations->openConversation($member->id, self::MESSENGER, $chat);
        $block = '';
        if ($project !== null && $this->projects !== null) {
            // the run is bound to the project while it lasts: its card, skills and browser profile are found as in a chat of the project
            $this->projects->activate(self::MESSENGER, $chat, $project->id);
            $block = (new \OpenCCK\App\Agent\ProjectContext($this->projects))->block($member, self::MESSENGER, $chat);
        }
        // spec: brief/models.md#подписка-kimi-code-условия-и-лимиты — a job runs on the model of its role, main by default,
        //       as the roles answer now; without roles — the starting model
        $model = $this->modelOf !== null ? (($this->modelOf)($job->modelRole !== '' ? $job->modelRole : ModelRole::MAIN) ?? $this->model) : $this->model;
        [$rules, $notes] = $project !== null && $this->placeMemory !== null ? ($this->placeMemory)($member, self::MESSENGER, $chat) : ['', ''];
        $core = $this->core === null ? '' : ($this->core)($member, $job);
        $core = implode("\n\n", array_filter([$core, $notes], static fn(string $p): bool => $p !== ''));
        $this->conversations->setMeta($conversation, PromptBuilder::system($member, ($this->now)(), $core, project: $block, skills: $job->skills === [] ? $this->skills?->index($member, $project) ?? '' : '', rules: $rules), $model);
        // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — an event, a watched page or a job set up after outside data
        //       marks the run: no saved grant applies in it, unless the owner trusts the source of the job
        //       The output of the check is what a command of the run would print: it is data, not a mark
        // spec: brief/scheduler.md#журнал-запусков-заданий — the result of another job comes in as data; one that read
        //       outside data marks this run too, trusted job or not: the owner trusted this job, not what the other read
        [$others, $marked] = $this->sourcesOf($job);
        $outside = implode(', ', array_filter([
            $job->trusted || $event === null || $source === 'check' ? null : $source,
            $job->trusted ? null : $job->origin,
            $marked ? 'job-results' : null,
        ]));
        // spec: brief/models.md#усилие-мышления — a job answers in its role, with the effort of its project or of its author
        $scope = $project !== null ? EffortScope::project($project->id) : EffortScope::member($job->memberId);
        $run = $this->runs->start($conversation, $member->id, $model, $policy->run, null, $outside === '' ? null : $outside, $job->modelRole !== '' ? $job->modelRole : ModelRole::MAIN, null, $scope->toString()) ?? throw new \RuntimeException('run did not start');
        $last = $this->log?->last($job->id);
        // the result of a run without the model is the output of a command: it comes back as data
        $before = $job->lastResult !== null && $last !== null && $last->runId === null && $last->outcome === JobRun::DONE ? UntrustedWrapper::wrap('job:' . $job->id, $job->lastResult) : $job->lastResult;
        $this->transcript->appendUser($conversation, $run->id, sprintf(
            t('job.job_scheduler.zadanie_zapusk_zadanie_sdelay_ego'),
            $event === null || !in_array($source, ['webhook', 'message'], true) ? t('job.job_scheduler.po_raspisaniyu') : t('job.job_scheduler.po_sobytiyu'),
            $job->title,
            $number,
            ($this->now)()->setTimezone($this->zoneOf($job))->format('Y-m-d H:i T'),
            ($before === null ? '' : t('job.job_scheduler.itog_proshlogo_zapuska') . $before)
                // spec: brief/scheduler.md#молчание-задания — what the last run did is the word of the application, even if it kept silent
                . (($last->actions ?? '') === '' ? '' : sprintf(t('job.actions.last'), $last->actions ?? '')),
            $job->prompt,
            $event === null ? '' : t(match ($source) {
                'webhook' => 'job.job_scheduler.sobytie_prishlo_izvne_eto_dannye',
                'check' => 'job.check.said',
                'message' => 'job.message.said',
                default => 'job.job_scheduler.watch_changed',
            }) . UntrustedWrapper::wrap($source, $event),
        ) . $this->skillsOf($job, $job->skills) . $others . "\n\n" . t('job.job_scheduler.lacking') . (in_array(self::FINISH, $policy->tools ?? [], true) ? ' ' . t('job.finish.hint') : ''), null, \OpenCCK\Domain\Agent\MessageView::assignment());
        return $this->complete($job, $number, $this->loop->run($run, $policy, $member, new SilentObserver(), new NullCancellation()));
    }

    /** The final text of a run; null while it waits for the owner. */
    private function complete(Job $job, int $number, Run $final): ?string {
        $this->spent[$job->id] = $final;
        if ($final->status === RunStatus::WaitingApproval) {
            return null;
        }
        $this->conversations->close(self::MESSENGER, sprintf('job-%d-%d', $job->id, $number));
        $this->projects?->activate(self::MESSENGER, sprintf('job-%d-%d', $job->id, $number), null);
        foreach (array_reverse($this->transcript->runMessages($final->id)) as $message) {
            if ($message->role === MessageRole::Assistant && $message->toolCalls === [] && trim($message->content) !== '') {
                return trim($message->content);
            }
        }
        return t('job.job_scheduler.itoga_net') . ($final->stopReason?->label() ?? t('job.job_scheduler.zapusk_ne_zakonchen')) . ').';
    }

    /** The place of a job's report in words, when its setter chose one; '' — as by default. */
    public static function destination(Job $job): string {
        return match ($job->deliver) {
            Job::DELIVER_PRIVATE => t('job.deliver.private'),
            Job::DELIVER_CHAT => sprintf(t('job.deliver.chat'), $job->deliverChat . ($job->deliverThread === '' ? '' : '/' . $job->deliverThread)),
            default => '',
        };
    }

    /**
     * The chat and topic a run of a job writes to when it sends something "here": the topic of its project, else the
     * chat the job was set in; null when there is no such chat (the report goes to a member's inbox).
     *
     * spec: brief/scheduler.md#задания-проекта
     *
     * @param string $chat the chat of the run's conversation, "job-<id>-<run>"
     * @return array{string, ?string}|null
     */
    public function homeOf(string $chat): ?array {
        $job = preg_match('~^job-(\d+)-\d+$~', $chat, $m) === 1 ? $this->jobs->find((int) $m[1]) : null;
        return $job === null ? null : $this->chatOf($job);
    }

    /**
     * Where a job asks a person: the chat and topic of its report, else the private chat of the person it runs for.
     *
     * spec: brief/scheduler.md#вопрос-задания
     *
     * @return array{string, string, ?string}|null the messenger, the chat and the topic; null — nobody to ask
     */
    public function placeOf(Job $job): ?array {
        $chat = $this->chatOf($job);
        if ($chat !== null) {
            return [$job->deliver === Job::DELIVER_PRIVATE ? $this->home : $job->messenger, $chat[0], $chat[1]];
        }
        try {
            $person = $this->runnerOf($job, $this->projectOf($job));
        } catch (\RuntimeException) {
            return null;
        }
        if ($person->isAgent()) {
            return null;
        }
        $private = \OpenCCK\App\Service\HomeMessenger::chatOf($this->home, $this->members->externalId($person->id, $this->home));
        return $private === null ? null : [$this->home, $private, null];
    }

    /** @return array{string, ?string}|null */
    private function chatOf(Job $job): ?array {
        // spec: brief/scheduler.md#место-итога-задания — a place the setter chose wins
        if ($job->deliver === Job::DELIVER_CHAT && $job->deliverChat !== '') {
            return [$job->deliverChat, $job->deliverThread === '' ? null : $job->deliverThread];
        }
        if ($job->deliver === Job::DELIVER_PRIVATE) {
            $setter = $this->members->find($job->memberId);
            $private = $setter === null || $setter->isAgent() ? null : \OpenCCK\App\Service\HomeMessenger::chatOf($this->home, $this->members->externalId($setter->id, $this->home));
            return $private === null ? null : [$private, null];
        }
        try {
            $project = $this->projectOf($job);
        } catch (\RuntimeException) {
            return null;
        }
        $topic = $project === null ? null : ($this->projects?->topicsOf($project->id)[0] ?? null);
        if ($topic !== null) {
            return [$topic['chatId'], $topic['threadId'] === '' ? null : $topic['threadId']];
        }
        if ($project !== null || $job->messenger === \OpenCCK\App\Peer\A2aServer::MESSENGER) {
            return null;
        }
        return [$job->chatId, $job->threadId === '' ? null : $job->threadId];
    }

    /**
     * Sends a report; why it did not go, or null. A refusal of the chat (the bot was blocked, the chat is gone) is
     * permanent: sending again would not help.
     *
     * ref: references/hermes-agent/cron/delivery_outcome.py@e96221fa:L1-L13 — a failed delivery is written onto the
     *      job (last_delivery_error) instead of passing silently; here a passing failure is also sent again on the next
     *      tick, the report saying why it is late
     *
     * @return array{reason: string, permanent: bool}|null
     */
    private function deliver(Job $job, string $report): ?array {
        // spec: brief/scheduler.md#задания-проекта — a job of a project reports into the project's topic, else to its owner; a job
        //       an agent set for itself reports to that agent: a chat of the network of agents is not a chat of the channel
        $chatId = $job->chatId;
        $threadId = $job->threadId === '' ? null : $job->threadId;
        // spec: brief/scheduler.md#место-итога-задания — the setter's private place: a person's chat, an agent's network
        if ($job->deliver === Job::DELIVER_PRIVATE) {
            $setter = $this->members->find($job->memberId);
            if ($setter === null) {
                return ['reason' => 'nobody to report to', 'permanent' => true];
            }
            if ($this->inbox !== null && ($this->inbox)($setter, $report)) {
                return null;
            }
            $this->logger->warning('Job report was not delivered', ['job' => $job->id, 'reason' => 'the member is not reachable']);
            return ['reason' => 'the member is not reachable now', 'permanent' => false];
        }
        try {
            $project = $this->projectOf($job);
        } catch (\RuntimeException) {
            return ['reason' => 'the project of the job is gone', 'permanent' => true];
        }
        $topic = $project === null ? null : ($this->projects?->topicsOf($project->id)[0] ?? null);
        if ($job->deliver === Job::DELIVER_CHAT && $job->deliverChat !== '') {
            $chatId = $job->deliverChat;
            $threadId = $job->deliverThread === '' ? null : $job->deliverThread;
        } elseif ($topic !== null) {
            $chatId = $topic['chatId'];
            $threadId = $topic['threadId'] === '' ? null : $topic['threadId'];
            // an agent that set the job hears its outcome too: the topic is a chat of people, the agent is not in it
            $setter = $job->messenger === \OpenCCK\App\Peer\A2aServer::MESSENGER ? $this->members->find($job->memberId) : null;
            if ($setter !== null && $setter->isAgent() && $this->inbox !== null && !($this->inbox)($setter, $report)) {
                $this->logger->info('Job report did not reach the agent that set it', ['job' => $job->id]);
            }
        } elseif ($project !== null || $job->messenger === \OpenCCK\App\Peer\A2aServer::MESSENGER) {
            try {
                $to = $this->runnerOf($job, $project);
            } catch (\RuntimeException) {
                return ['reason' => 'nobody to report to', 'permanent' => true];
            }
            if ($this->inbox !== null && ($this->inbox)($to, $report)) {
                return null;
            }
            $this->logger->warning('Job report was not delivered', ['job' => $job->id, 'reason' => 'the member is not reachable']);
            return ['reason' => 'the member is not reachable now', 'permanent' => false];
        }
        // spec: brief/channels.md#форум-темы--проекты — the report goes back into the topic the job was set in
        // spec: brief/channels.md#поток-ответа-и-рендер — the model writes Markdown; the messenger shows a refused one as plain text
        $result = $this->messenger->send(new OutgoingMessage($chatId, SecretMasker::mask($report), parseMode: ParseMode::Markdown, threadId: $threadId));
        if ($result->success) {
            if ($project !== null && $this->mirror !== null) {
                // a copy never makes a delivered report fail: it would be sent again on the next tick
                try {
                    ($this->mirror)($project->id, $chatId, $threadId ?? '', $report);
                } catch (\Throwable $e) {
                    $this->logger->warning('Job report was not copied to the places of the project', ['job' => $job->id, 'error' => $e->getMessage()]);
                }
            }
            return null;
        }
        $kind = $result->errorKind ?? \Mercurius\Messenger\SendErrorKind::Unknown;
        $reason = mb_substr(SecretMasker::mask($kind->value . ($result->error === null ? '' : ': ' . $result->error)), 0, 200);
        $permanent = $kind === \Mercurius\Messenger\SendErrorKind::Forbidden || $kind === \Mercurius\Messenger\SendErrorKind::NotFound;
        $this->logger->warning('Job report was not delivered', ['job' => $job->id, 'reason' => $reason, 'permanent' => $permanent]);
        return ['reason' => $reason, 'permanent' => $permanent];
    }
}
