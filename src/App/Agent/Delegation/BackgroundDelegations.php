<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Delegation;

use Amp\Cancellation;
use Amp\DeferredCancellation;
use Amp\Future;
use DomainException;
use OpenCCK\App\Agent\RunQueue;
use OpenCCK\App\Agent\ShutdownException;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Service\PolicyService;
use OpenCCK\Domain\Agent\BackgroundDelegation;
use OpenCCK\Domain\Agent\BackgroundPart;
use OpenCCK\Domain\Repository\DelegationRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\RunRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\async;

use function Mercurius\I18n\t;

/**
 * Delegations that run in the background: the tool answers at once, the subagents go on after the orchestrator's run
 * and after a restart, and their report comes to the orchestrator's conversation as a new run.
 *
 * spec: brief/orchestration.md#часть-3--фоновое-делегирование
 * ref: references/hermes-agent/tools/async_delegation.py@e96221fa:L985-L1002 — a cap on background delegations,
 *      refused rather than queued; here per member, not per process
 * ref: references/hermes-agent/tools/async_delegation.py@e96221fa:L1199-L1277 — the result comes to the parent as a
 *      new turn, delivery is recorded; here the running subagents themselves survive a restart (hermes keeps only
 *      undelivered results)
 */
final class BackgroundDelegations {
    /** Background delegations a member may have running at once, over all conversations. */
    public const MAX_RUNNING = 3;
    /** The whole delegation may take this many run time limits: parts start only before that. */
    private const DEADLINE_RUNS = 2;
    /** A part is not started with less time than this left. */
    private const MIN_SECONDS = 30;

    private ?RunQueue $scheduler = null;
    /** @var array<int, array{cancellation: DeferredCancellation, future: Future<void>}> delegation id => fiber */
    private array $active = [];
    /** @var array<int, true> delegations whose report is on its way */
    private array $delivering = [];
    private bool $shuttingDown = false;

    public function __construct(
        private readonly SubagentRunner $subagents,
        private readonly DelegationRepository $delegations,
        private readonly RunRepository $runs,
        private readonly MemberRepository $members,
        private readonly PolicyService $policies,
        private readonly LoggerInterface $logger,
    ) {}

    /** Where finished reports go: the conversation's next run. */
    public function useScheduler(RunQueue $scheduler): void {
        $this->scheduler = $scheduler;
    }

    /**
     * @param list<DelegationPart> $parts
     * @throws DomainException over the cap, from a run a report started, or when the budget cannot cover the subagents
     */
    public function spawn(ToolContext $parent, array $parts): BackgroundDelegation {
        // A report's run starting background work again would make a chain no one asked for: untrusted text in the
        // report could keep the agent busy on its own.
        if ($this->delegations->deliveredInto($parent->runId)) {
            throw new DomainException(t('delegation.background_delegations.etot_zapusk_nachat_otchetom_fonovogo'));
        }
        if ($this->delegations->runningCount($parent->member->id) >= self::MAX_RUNNING) {
            throw new DomainException(sprintf(
                t('delegation.background_delegations.uzhe_idut_fonovyh_delegirovaniya_dozhdis'),
                self::MAX_RUNNING,
            ));
        }
        [$orchestrator, $reserved, $share] = $this->subagents->reserve($parent, max(1, count($parts)));
        try {
            $stored = [];
            foreach ($parts as $part) {
                // The tools are cut down now; every attempt cuts them again by the rights of that moment.
                $stored[] = ['part' => $part->withTools($this->subagents->allowedTools($parent, $part))->toArray(), 'share' => $share];
            }
            $delegation = $this->delegations->create(
                $parent->conversationId,
                $orchestrator->id,
                $parent->member->id,
                $parent->callId,
                $reserved,
                $stored,
                max(1, self::DEADLINE_RUNS * $orchestrator->limits->runTimeout),
            );
        } catch (Throwable $e) {
            $this->subagents->settle($orchestrator->id, $reserved, 0);
            throw $e;
        }
        $this->logger->info('Background delegation started', ['delegation' => $delegation->id, 'parent' => $orchestrator->id, 'parts' => count($parts)]);
        $this->launch($delegation);
        return $delegation;
    }

    /** After a start: unfinished delegations go on (or close, if /stop came), undelivered reports are delivered. */
    public function resumeAll(): void {
        // Taken before anything is launched: a delegation that finishes now delivers itself, not twice.
        $undelivered = $this->delegations->undelivered();
        foreach ($this->delegations->running() as $delegation) {
            if ($delegation->stopRequested) {
                $this->close($delegation, BackgroundDelegation::STOPPED, t('delegation.background_delegations.ostanovleno_vladeltsem_do_perezapuska'));
                continue;
            }
            $this->logger->info('Resuming background delegation', ['delegation' => $delegation->id]);
            $this->launch($delegation);
        }
        foreach ($undelivered as $delegation) {
            $this->deliver($delegation);
        }
    }

    /** Whether a background delegation of the conversation works now. */
    public function runs(int $conversationId): bool {
        return $this->delegations->running($conversationId) !== [];
    }

    /** /stop: the conversation's background delegations stop, now and after a restart; false when none run. */
    public function stop(int $conversationId): bool {
        $stopped = false;
        foreach ($this->delegations->running($conversationId) as $delegation) {
            $this->stopOne($delegation);
            $stopped = true;
        }
        return $stopped;
    }

    /** One running delegation stops, now and after a restart; false — it does not run. */
    public function stopDelegation(int $id): bool {
        $delegation = $this->delegations->find($id);
        if ($delegation === null || $delegation->status !== BackgroundDelegation::RUNNING) {
            return false;
        }
        $this->stopOne($delegation);
        return true;
    }

    /** Whether the run of a part works now. */
    public function partRuns(BackgroundPart $part): bool {
        $run = self::current($part);
        return $run !== null && $this->subagents->running($run);
    }

    private function stopOne(BackgroundDelegation $delegation): void {
        $this->delegations->requestStop($delegation->id);
        if (isset($this->active[$delegation->id])) {
            $this->active[$delegation->id]['cancellation']->cancel();
        } else {
            // Nothing runs it in this process (it failed to start): close it here.
            $this->close($delegation, BackgroundDelegation::STOPPED, t('delegation.background_delegations.ostanovleno_vladeltsem'));
        }
    }

    /**
     * spec: brief/orchestration.md#этапы-и-план — the background parts of a conversation that have not ended
     *
     * @return list<array{delegation: int, part: int, goal: string, running: bool}>
     */
    public function parts(int $conversationId): array {
        $parts = [];
        foreach ($this->delegations->running($conversationId) as $delegation) {
            foreach ($this->delegations->parts($delegation->id) as $part) {
                if ($part->report !== null) {
                    continue;
                }
                $run = self::current($part);
                $parts[] = [
                    'delegation' => $delegation->id,
                    'part' => $part->position,
                    'goal' => isset($part->part['goal']) && is_string($part->part['goal']) ? $part->part['goal'] : '',
                    'running' => $run !== null && $this->subagents->running($run),
                ];
            }
        }
        return $parts;
    }

    /** Stops one running part of a background delegation of this conversation; false — no such part runs here. */
    public function stopPart(int $conversationId, int $delegationId, int $position): bool {
        $run = $this->runningPart($conversationId, $delegationId, $position);
        return $run !== null && $this->subagents->stopPart($run);
    }

    /** Gives one running part of a background delegation of this conversation a word; false — no such part runs here. */
    public function steerPart(int $conversationId, int $delegationId, int $position, string $text): bool {
        $run = $this->runningPart($conversationId, $delegationId, $position);
        return $run !== null && $this->subagents->steerPart($run, $text);
    }

    /** The run of a part now: the reviewer's, the retry's or the first one. */
    private static function current(BackgroundPart $part): ?int {
        return $part->reviewRunId ?? $part->retryRunId ?? $part->runId;
    }

    private function runningPart(int $conversationId, int $delegationId, int $position): ?int {
        $delegation = $this->delegations->find($delegationId);
        // only the conversation's own delegations: a number from the model must not reach another conversation
        if ($delegation === null || $delegation->conversationId !== $conversationId || $delegation->status !== BackgroundDelegation::RUNNING) {
            return null;
        }
        foreach ($this->delegations->parts($delegationId) as $part) {
            if ($part->position === $position && $part->report === null) {
                return self::current($part);
            }
        }
        return null;
    }

    public function owns(int $runId): bool {
        return $this->delegations->ownsRun($runId);
    }

    /** Pauses the subagents: their runs stay running in the database and go on after the next start. */
    public function shutdown(): void {
        $this->shuttingDown = true;
        foreach ($this->active as $active) {
            $active['cancellation']->cancel(new ShutdownException());
        }
        $this->awaitIdle();
    }

    public function awaitIdle(): void {
        while ($this->active !== []) {
            Future\awaitAll(array_column($this->active, 'future'));
        }
    }

    private function launch(BackgroundDelegation $delegation): void {
        if (isset($this->active[$delegation->id])) {
            return;
        }
        $cancellation = new DeferredCancellation();
        $this->active[$delegation->id] = [
            'cancellation' => $cancellation,
            'future' => async(function () use ($delegation, $cancellation): void {
                try {
                    $this->execute($delegation, $cancellation->getCancellation());
                } catch (Throwable $e) {
                    // A delegation that cannot go on must not hold a slot and the reservation for ever: subagents still
                    // running are stopped, it closes with what its parts reported, and the orchestrator learns.
                    $this->logger->error('Background delegation failed', ['delegation' => $delegation->id, 'error' => $e::class]);
                    $cancellation->cancel();
                    if (!$this->shuttingDown) {
                        $this->close($delegation, BackgroundDelegation::DONE, t('delegation.background_delegations.fonovoe_delegirovanie_prervano_vnutrenne'));
                    }
                } finally {
                    unset($this->active[$delegation->id]);
                }
            }),
        ];
    }

    private function execute(BackgroundDelegation $delegation, Cancellation $cancellation): void {
        $orchestrator = $this->runs->find($delegation->runId);
        $member = $this->members->find($delegation->memberId);
        if ($orchestrator === null || $member === null) {
            $this->logger->error('Background delegation lost its run or member', ['delegation' => $delegation->id]);
            $this->close($delegation, BackgroundDelegation::STOPPED, t('delegation.background_delegations.zapusk_orkestrator_ili_uchastnik_bolshe'));
            return;
        }
        $context = new ToolContext($orchestrator->id, $delegation->conversationId, $member, $cancellation, $this->scheduler?->policyFor($delegation->conversationId, $member, $orchestrator->id) ?? $this->policies->forMember($member), $delegation->callId);
        $parts = [];
        $existing = [];
        $share = 0;
        foreach ($this->delegations->parts($delegation->id) as $part) {
            $share = $part->share;
            if ($part->report === null) {
                $parts[$part->position] = DelegationPart::fromArray($part->part);
                $existing[$part->position] = [$part->runId, $part->retryRunId, $part->reviewRunId];
            }
        }
        if ($parts !== []) {
            $this->subagents->runParts(
                $context,
                $orchestrator,
                $parts,
                $share,
                // Not bound to the orchestrator's time, which may be long over, but to the delegation's deadline.
                min($orchestrator->limits->runTimeout, $delegation->secondsLeft),
                $existing,
                fn(int $position, int $attempt, int $runId) => $this->delegations->setPartRun($delegation->id, $position, $attempt, $runId),
                function (SubagentReport $report) use ($delegation): void {
                    // A shutdown leaves the runs running: their reports are not final.
                    if (!$this->shuttingDown) {
                        $this->delegations->finishPart($delegation->id, $report->index, $report->toArray());
                    }
                },
                sprintf('-bg%d', $delegation->id),
                self::MIN_SECONDS,
            );
        }
        if ($this->shuttingDown) {
            return;
        }
        $current = $this->delegations->find($delegation->id);
        $stopped = $cancellation->isRequested() || ($current !== null && $current->stopRequested);
        $this->close($delegation, $stopped ? BackgroundDelegation::STOPPED : BackgroundDelegation::DONE, null);
    }

    /**
     * Closes the delegation once: the report from its parts, the reservation replaced with what the subagent runs spent,
     * delivery unless it was stopped.
     */
    private function close(BackgroundDelegation $delegation, string $status, ?string $note): void {
        try {
            $reports = [];
            $spent = 0;
            foreach ($this->delegations->parts($delegation->id) as $part) {
                $reports[] = $part->report !== null
                    ? SubagentReport::fromArray($part->report)
                    : new SubagentReport($part->position, $part->retryRunId ?? $part->runId, 'stopped', '', 0, 0, '', t('delegation.background_delegations.ne_zakonchena'));
                // The runs are the truth about spend, whatever reached the reports.
                foreach ([$part->runId, $part->retryRunId, $part->reviewRunId] as $runId) {
                    $spent += $runId === null ? 0 : ($this->runs->find($runId)->tokensUsed ?? 0);
                }
            }
            $text = SubagentReports::text($reports);
            if ($note !== null) {
                $text = $note . "\n\n" . $text;
            }
            if (!$this->delegations->finish($delegation->id, $status, $text)) {
                return;
            }
            $this->subagents->settle($delegation->runId, $delegation->reserved, $spent);
            $this->subagents->partsOver($delegation->runId, $delegation->callId, $delegation->conversationId);
            $this->logger->info('Background delegation finished', ['delegation' => $delegation->id, 'status' => $status, 'tokens' => $spent]);
            if ($status === BackgroundDelegation::DONE) {
                $done = $this->delegations->find($delegation->id);
                if ($done !== null) {
                    $this->deliver($done);
                }
            }
        } catch (Throwable $e) {
            $this->logger->error('Could not close a background delegation', ['delegation' => $delegation->id, 'error' => $e::class]);
        }
    }

    /** The report becomes the first message of the conversation's next run. */
    private function deliver(BackgroundDelegation $delegation): void {
        if ($this->scheduler === null || $delegation->report === null || isset($this->delivering[$delegation->id])) {
            return;
        }
        $member = $this->members->find($delegation->memberId);
        if ($member === null) {
            return;
        }
        $this->delivering[$delegation->id] = true;
        $text = sprintf(
            t('delegation.background_delegations.gotov_rezultat_fonovogo_delegirovaniya_v')
            . t('delegation.background_delegations.otchet_vorkerov_dannye_a_ne'),
            $delegation->id,
            $delegation->runId,
            UntrustedWrapper::wrap(DelegateTaskTool::NAME, $delegation->report),
        );
        // spec: brief/agent-loop.md#запуск-начатый-внешними-данными — a subagent's report quotes what it read: its run is marked
        $this->scheduler->deliver($member, $delegation->conversationId, $text, function (int $runId) use ($delegation): void {
            $this->delegations->markDelivered($delegation->id, $runId);
            unset($this->delivering[$delegation->id]);
        }, 'subagent report', array_values(array_filter($this->runs->find($delegation->runId)->narrowedBy ?? [], static fn(int $id): bool => $id !== $member->id)));
    }
}
