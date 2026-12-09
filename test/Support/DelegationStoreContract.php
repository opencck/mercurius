<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Agent\BackgroundDelegation;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Repository\DelegationRepository;
use OpenCCK\Domain\Repository\RunRepository;

/**
 * Behaviour every delegation store must have: the in-memory fake locally, PostgreSQL on the server.
 */
abstract class DelegationStoreContract extends AsyncTestCase {
    protected DelegationRepository $delegations;
    protected RunRepository $runs;
    protected int $memberId;
    protected int $conversationId;

    private function orchestrator(): int {
        $run = $this->runs->start($this->conversationId, $this->memberId, 'm/x', new RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($run);
        return $run->id;
    }

    private function create(int $runId): BackgroundDelegation {
        return $this->delegations->create($this->conversationId, $runId, $this->memberId, 'call-1', 20_000, [
            ['part' => ['goal' => 'раз', 'tools' => ['read']], 'share' => 10_000],
            ['part' => ['goal' => 'два', 'profile' => ['code' => 7]], 'share' => 10_000],
        ], 600);
    }

    public function testCreatedDelegationRunsWithItsParts(): void {
        $delegation = $this->create($this->orchestrator());

        self::assertSame(BackgroundDelegation::RUNNING, $delegation->status);
        self::assertSame(20_000, $delegation->reserved);
        self::assertSame(1, $this->delegations->runningCount($this->memberId));
        self::assertSame(0, $this->delegations->runningCount($this->memberId + 1000));
        self::assertGreaterThan(590, $delegation->secondsLeft);
        self::assertLessThanOrEqual(600, $delegation->secondsLeft);
        self::assertFalse($delegation->stopRequested);
        $parts = $this->delegations->parts($delegation->id);
        self::assertCount(2, $parts);
        self::assertSame(1, $parts[0]->position);
        self::assertSame(['goal' => 'два', 'profile' => ['code' => 7]], $parts[1]->part);
        self::assertNull($parts[0]->runId);
        self::assertNull($parts[0]->report);
    }

    public function testPartRunsAndReportsAreKept(): void {
        $orchestrator = $this->orchestrator();
        $delegation = $this->create($orchestrator);
        $this->runs->finish($orchestrator, \OpenCCK\Domain\Agent\RunStatus::Done, \OpenCCK\Domain\Agent\StopReason::Answered);
        $subagent = $this->runs->start($this->conversationId, $this->memberId, 'm/w', new RunLimits(15, 10_000, 900, 120), $orchestrator);
        self::assertNotNull($subagent);

        $this->delegations->setPartRun($delegation->id, 1, 1, $subagent->id);
        $this->delegations->finishPart($delegation->id, 1, ['status' => 'done', 'summary' => 'итог']);

        $part = $this->delegations->parts($delegation->id)[0];
        self::assertSame($subagent->id, $part->runId);
        self::assertNull($part->retryRunId);
        self::assertSame(['status' => 'done', 'summary' => 'итог'], $part->report);
        self::assertTrue($this->delegations->ownsRun($subagent->id));
        self::assertFalse($this->delegations->ownsRun($orchestrator));

        // The cascade's retry is a subagent of the delegation too: the scheduler must leave it to the delegation.
        $this->runs->finish($subagent->id, \OpenCCK\Domain\Agent\RunStatus::Failed, \OpenCCK\Domain\Agent\StopReason::ModelFailed);
        $retry = $this->runs->start($this->conversationId, $this->memberId, 'm/s', new RunLimits(15, 10_000, 900, 120), $orchestrator);
        self::assertNotNull($retry);
        $this->delegations->setPartRun($delegation->id, 1, 2, $retry->id);
        self::assertSame($retry->id, $this->delegations->parts($delegation->id)[0]->retryRunId);
        self::assertSame($subagent->id, $this->delegations->parts($delegation->id)[0]->runId);
        self::assertTrue($this->delegations->ownsRun($retry->id));

        $this->runs->finish($retry->id, \OpenCCK\Domain\Agent\RunStatus::Done, \OpenCCK\Domain\Agent\StopReason::Answered);
        $reviewer = $this->runs->start($this->conversationId, $this->memberId, 'm/v', new RunLimits(15, 10_000, 900, 120), $orchestrator);
        self::assertNotNull($reviewer);
        $this->delegations->setPartRun($delegation->id, 1, 3, $reviewer->id);
        self::assertSame($reviewer->id, $this->delegations->parts($delegation->id)[0]->reviewRunId);
        self::assertSame($retry->id, $this->delegations->parts($delegation->id)[0]->retryRunId);
        self::assertTrue($this->delegations->ownsRun($reviewer->id));
    }

    public function testStopRequestIsKept(): void {
        $delegation = $this->create($this->orchestrator());

        $this->delegations->requestStop($delegation->id);

        self::assertTrue($this->delegations->find($delegation->id)?->stopRequested);
    }

    public function testStoppedOnesAreNotDelivered(): void {
        $delegation = $this->create($this->orchestrator());

        $this->delegations->finish($delegation->id, BackgroundDelegation::STOPPED, 'частично');

        self::assertSame([], $this->delegations->undelivered());
    }

    public function testFinishIsOnceAndDeliveryIsTracked(): void {
        $delegation = $this->create($this->orchestrator());

        self::assertTrue($this->delegations->finish($delegation->id, BackgroundDelegation::DONE, 'отчёт'));
        self::assertFalse($this->delegations->finish($delegation->id, BackgroundDelegation::STOPPED, null), 'already closed');

        self::assertSame(0, $this->delegations->runningCount($this->conversationId));
        $undelivered = $this->delegations->undelivered();
        self::assertSame([$delegation->id], array_map(static fn(BackgroundDelegation $d): int => $d->id, $undelivered));
        self::assertSame('отчёт', $undelivered[0]->report);

        $orchestrator = $this->delegations->find($delegation->id)->runId ?? 0;
        $this->runs->finish($orchestrator, \OpenCCK\Domain\Agent\RunStatus::Done, \OpenCCK\Domain\Agent\StopReason::Answered);
        $next = $this->runs->start($this->conversationId, $this->memberId, 'm/x', new RunLimits(30, 100_000, 900, 120));
        self::assertNotNull($next);
        $this->delegations->markDelivered($delegation->id, $next->id);

        self::assertSame([], $this->delegations->undelivered());
        self::assertTrue($this->delegations->find($delegation->id)?->delivered);
        self::assertTrue($this->delegations->deliveredInto($next->id));
        self::assertFalse($this->delegations->deliveredInto($orchestrator));
    }

    public function testRunningListIsByConversation(): void {
        $first = $this->create($this->orchestrator());

        self::assertSame([$first->id], array_map(static fn(BackgroundDelegation $d): int => $d->id, $this->delegations->running($this->conversationId)));
        self::assertSame([], $this->delegations->running($this->conversationId + 1000));
        self::assertContains($first->id, array_map(static fn(BackgroundDelegation $d): int => $d->id, $this->delegations->running()));
    }
}
