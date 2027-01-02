<?php

declare(strict_types=1);

namespace OpenCCK\App\Job;

use Closure;
use DateTimeImmutable;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Repository\JobRepository;

/**
 * The repository of jobs that tells who watches when a job changes: a run claimed or finished, a pause, a new text —
 * the client app shows the list of jobs as it is now without asking again and again.
 *
 * spec: brief/client-app.md#задания-и-службы-в-приложении
 */
final class WatchedJobs implements JobRepository {
    /** @var list<Closure(Job): void> */
    private array $watchers = [];

    public function __construct(private readonly JobRepository $inner) {}

    /** @param Closure(Job): void $watcher told with the job as it is after the change */
    public function watch(Closure $watcher): void {
        $this->watchers[] = $watcher;
    }

    /** Tells the watchers; a watcher that fails never breaks the change. */
    public function told(int $id): void {
        if ($this->watchers === []) {
            return;
        }
        $job = $this->inner->find($id);
        if ($job === null) {
            return;
        }
        foreach ($this->watchers as $watcher) {
            try {
                $watcher($job);
            } catch (\Throwable) {
                // the list of an app is a view: the change itself is done
            }
        }
    }

    public function create(int $memberId, string $messenger, string $chatId, string $title, string $prompt, string $schedule, ?DateTimeImmutable $nextRunAt, ?string $origin = null, string $threadId = ''): Job {
        $job = $this->inner->create($memberId, $messenger, $chatId, $title, $prompt, $schedule, $nextRunAt, $origin, $threadId);
        $this->told($job->id);
        return $job;
    }

    public function setTrusted(int $id, bool $trusted): bool {
        $done = $this->inner->setTrusted($id, $trusted);
        $this->told($id);
        return $done;
    }

    public function setHookFilter(int $id, string $filter): bool {
        $done = $this->inner->setHookFilter($id, $filter);
        $this->told($id);
        return $done;
    }

    public function setModelRole(int $id, string $role): bool {
        $done = $this->inner->setModelRole($id, $role);
        $this->told($id);
        return $done;
    }

    public function setProject(int $id, ?int $projectId): bool {
        $done = $this->inner->setProject($id, $projectId);
        $this->told($id);
        return $done;
    }

    public function setRunOptions(int $id, string $check, int $tokenBudget, bool $noModel = false, bool $onChange = false): bool {
        $done = $this->inner->setRunOptions($id, $check, $tokenBudget, $noModel, $onChange);
        $this->told($id);
        return $done;
    }

    public function setCheckHash(int $id, string $hash): void {
        $this->inner->setCheckHash($id, $hash);
    }

    public function setToolset(int $id, ?array $tools, array $skills): bool {
        $done = $this->inner->setToolset($id, $tools, $skills);
        $this->told($id);
        return $done;
    }

    public function setMessageFilter(int $id, string $filter): bool {
        $done = $this->inner->setMessageFilter($id, $filter);
        $this->told($id);
        return $done;
    }

    public function byMessagePlace(string $messenger, string $chatId, string $threadId): array {
        return $this->inner->byMessagePlace($messenger, $chatId, $threadId);
    }

    public function setDelivery(int $id, string $deliver, string $chat, string $thread): bool {
        $done = $this->inner->setDelivery($id, $deliver, $chat, $thread);
        $this->told($id);
        return $done;
    }

    public function ofProjects(array $projectIds): array {
        return $this->inner->ofProjects($projectIds);
    }

    public function find(int $id): ?Job {
        return $this->inner->find($id);
    }

    public function finished(?int $memberId, array $projectIds, DateTimeImmutable $since): array {
        return $this->inner->finished($memberId, $projectIds, $since);
    }

    public function list(?int $memberId): array {
        return $this->inner->list($memberId);
    }

    public function due(DateTimeImmutable $now, int $limit): array {
        return $this->inner->due($now, $limit);
    }

    public function claim(int $id, DateTimeImmutable $now, ?DateTimeImmutable $next): bool {
        $done = $this->inner->claim($id, $now, $next);
        $this->told($id);
        return $done;
    }

    public function finish(int $id, string $result): void {
        $this->inner->finish($id, $result);
        $this->told($id);
    }

    public function setWatch(int $id, ?string $url): bool {
        $done = $this->inner->setWatch($id, $url);
        $this->told($id);
        return $done;
    }

    public function setWatchHash(int $id, string $hash): void {
        $this->inner->setWatchHash($id, $hash);
    }

    public function hold(int $id, int $number, string $report, string $reason, string $note = ''): void {
        $this->inner->hold($id, $number, $report, $reason, $note);
        $this->told($id);
    }

    public function held(): array {
        return $this->inner->held();
    }

    public function dropHeld(int $jobId, array $ids): void {
        $this->inner->dropHeld($jobId, $ids);
        $this->told($jobId);
    }

    public function heldCounts(array $jobIds): array {
        return $this->inner->heldCounts($jobIds);
    }

    public function noteResult(int $id, string $line): void {
        $this->inner->noteResult($id, $line);
        $this->told($id);
    }

    public function setStatus(int $id, string $status): bool {
        $done = $this->inner->setStatus($id, $status);
        $this->told($id);
        return $done;
    }

    public function setNext(int $id, ?DateTimeImmutable $next): bool {
        $done = $this->inner->setNext($id, $next);
        $this->told($id);
        return $done;
    }

    public function rewrite(int $id, string $title, string $prompt, ?string $origin): bool {
        $done = $this->inner->rewrite($id, $title, $prompt, $origin);
        $this->told($id);
        return $done;
    }

    public function setSchedule(int $id, string $schedule, ?DateTimeImmutable $next): bool {
        $done = $this->inner->setSchedule($id, $schedule, $next);
        $this->told($id);
        return $done;
    }

    public function resetRunning(): int {
        return $this->inner->resetRunning();
    }

    public function bindHook(int $id, ?string $secret): bool {
        $done = $this->inner->bindHook($id, $secret);
        $this->told($id);
        return $done;
    }

    public function claimEvent(int $id): bool {
        $done = $this->inner->claimEvent($id);
        $this->told($id);
        return $done;
    }

    public function release(int $id): void {
        $this->inner->release($id);
        $this->told($id);
    }

    public function recordDelivery(int $jobId, string $deliveryId): bool {
        return $this->inner->recordDelivery($jobId, $deliveryId);
    }

    public function deliveriesSince(int $jobId, DateTimeImmutable $since): int {
        return $this->inner->deliveriesSince($jobId, $since);
    }
}
