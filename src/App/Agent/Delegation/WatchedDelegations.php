<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Delegation;

use Closure;
use OpenCCK\Domain\Agent\BackgroundDelegation;
use OpenCCK\Domain\Repository\DelegationRepository;
use Throwable;

/**
 * The store of background delegations that tells, after each change of a delegation or of one of its parts, whose
 * conversation it belongs to: the panels of subagents of the client app read their list again.
 *
 * spec: brief/client-app.md#события-панелей
 */
final class WatchedDelegations implements DelegationRepository {
    /** @var list<Closure(int, int): void> */
    private array $watchers = [];

    public function __construct(private readonly DelegationRepository $inner) {}

    /** @param Closure(int, int): void $watcher told the conversation and the member of a changed delegation */
    public function watch(Closure $watcher): void {
        $this->watchers[] = $watcher;
    }

    public function create(int $conversationId, int $runId, int $memberId, string $callId, int $reserved, array $parts, int $seconds): BackgroundDelegation {
        $made = $this->inner->create($conversationId, $runId, $memberId, $callId, $reserved, $parts, $seconds);
        $this->told($made);
        return $made;
    }

    public function find(int $id): ?BackgroundDelegation {
        return $this->inner->find($id);
    }

    public function parts(int $delegationId): array {
        return $this->inner->parts($delegationId);
    }

    public function runningCount(int $memberId): int {
        return $this->inner->runningCount($memberId);
    }

    public function running(?int $conversationId = null): array {
        return $this->inner->running($conversationId);
    }

    public function inContext(string $context, int $limit): array {
        return $this->inner->inContext($context, $limit);
    }

    public function undelivered(): array {
        return $this->inner->undelivered();
    }

    public function setPartRun(int $delegationId, int $position, int $attempt, int $runId): void {
        $this->inner->setPartRun($delegationId, $position, $attempt, $runId);
        $this->toldOf($delegationId);
    }

    public function finishPart(int $delegationId, int $position, array $report): void {
        $this->inner->finishPart($delegationId, $position, $report);
        $this->toldOf($delegationId);
    }

    public function finish(int $id, string $status, ?string $report): bool {
        $done = $this->inner->finish($id, $status, $report);
        if ($done) {
            $this->toldOf($id);
        }
        return $done;
    }

    public function requestStop(int $id): void {
        $this->inner->requestStop($id);
        $this->toldOf($id);
    }

    public function markDelivered(int $id, int $runId): void {
        $this->inner->markDelivered($id, $runId);
    }

    public function deliveredInto(int $runId): bool {
        return $this->inner->deliveredInto($runId);
    }

    public function ownsRun(int $runId): bool {
        return $this->inner->ownsRun($runId);
    }

    private function toldOf(int $id): void {
        $delegation = $this->inner->find($id);
        if ($delegation !== null) {
            $this->told($delegation);
        }
    }

    /** A watcher that fails never breaks the change. */
    private function told(BackgroundDelegation $delegation): void {
        foreach ($this->watchers as $watcher) {
            try {
                $watcher($delegation->conversationId, $delegation->memberId);
            } catch (Throwable) {
                // the change is made; only the telling failed
            }
        }
    }
}
