<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Job\HeldReport;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Domain\Repository\JobRepository;

final class InMemoryJobRepository implements JobRepository {
    /** @var array<int, Job> */
    public array $jobs = [];
    /** @var array<int, bool> */
    public array $running = [];
    /** @var array<int, array<string, DateTimeImmutable>> */
    public array $deliveries = [];

    public function create(int $memberId, string $messenger, string $chatId, string $title, string $prompt, string $schedule, ?DateTimeImmutable $nextRunAt, ?string $origin = null, string $threadId = ''): Job {
        $id = count($this->jobs) + 1;
        return $this->jobs[$id] = new Job($id, $memberId, $messenger, $chatId, $title, $prompt, $schedule, $nextRunAt, 0, null, Job::ACTIVE, origin: $origin, threadId: $threadId);
    }

    public function setHookFilter(int $id, string $filter): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, hookFilter: $filter);
        return true;
    }

    public function setDelivery(int $id, string $deliver, string $chat, string $thread): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, deliver: $deliver, deliverChat: $chat, deliverThread: $thread);
        return true;
    }

    public function setCheckHash(int $id, string $hash): void {
        $this->jobs[$id] = self::with($this->jobs[$id], checkHash: $hash);
    }

    public function setToolset(int $id, ?array $tools, array $skills): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, tools: $tools, skills: $skills);
        return true;
    }

    public function setRunOptions(int $id, string $check, int $tokenBudget, bool $noModel = false, bool $onChange = false): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, check: $check, tokenBudget: max(0, $tokenBudget), noModel: $noModel, onChange: $onChange, checkHash: $check === $j->check && $onChange === $j->onChange ? $j->checkHash : null);
        return true;
    }

    public function setMessageFilter(int $id, string $filter): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, messageFilter: $filter);
        return true;
    }

    public function byMessagePlace(string $messenger, string $chatId, string $threadId): array {
        return array_values(array_filter($this->jobs, static fn(Job $j): bool => $j->byMessage() && $j->status === Job::ACTIVE && $j->messenger === $messenger && $j->chatId === $chatId && $j->threadId === $threadId));
    }

    public function setModelRole(int $id, string $role): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, modelRole: $role);
        return true;
    }

    public function setTrusted(int $id, bool $trusted): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, trusted: $trusted);
        return true;
    }

    public function find(int $id): ?Job {
        return $this->jobs[$id] ?? null;
    }

    public function setProject(int $id, ?int $projectId): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, projectId: $projectId);
        return true;
    }

    public function ofProjects(array $projectIds): array {
        return array_values(array_reverse(array_filter($this->jobs, static fn(Job $j): bool => $j->status !== Job::DONE && $j->projectId !== null && in_array($j->projectId, $projectIds, true))));
    }

    public function finished(?int $memberId, array $projectIds, \DateTimeImmutable $since): array {
        return array_values(array_reverse(array_filter($this->jobs, static fn(Job $j): bool => $j->status === Job::DONE && $j->runs > 0
            && ($memberId === null || $j->memberId === $memberId || ($j->projectId !== null && in_array($j->projectId, $projectIds, true))))));
    }

    public function list(?int $memberId): array {
        return array_values(array_reverse(array_filter($this->jobs, static fn(Job $j): bool => $j->status !== Job::DONE && ($memberId === null || $j->memberId === $memberId))));
    }

    public function due(DateTimeImmutable $now, int $limit): array {
        return array_slice(array_values(array_filter($this->jobs, fn(Job $j): bool => $j->status === Job::ACTIVE && !($this->running[$j->id] ?? false) && $j->nextRunAt !== null && $j->nextRunAt <= $now)), 0, $limit);
    }

    public function claim(int $id, DateTimeImmutable $now, ?DateTimeImmutable $next): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null || ($this->running[$id] ?? false) || $j->status !== Job::ACTIVE || $j->nextRunAt === null || $j->nextRunAt > $now) {
            return false;
        }
        $this->running[$id] = true;
        $this->jobs[$id] = self::with($j, nextRunAt: $next, runs: $j->runs + 1);
        return true;
    }

    public function finish(int $id, string $result): void {
        $j = $this->jobs[$id];
        $this->running[$id] = false;
        $this->jobs[$id] = self::with($j, lastResult: $result, status: $j->nextRunAt === null && !$j->byEvent() && !$j->byMessage() ? Job::DONE : $j->status);
    }

    /** @var list<HeldReport> */
    public array $waiting = [];
    private int $nextHeld = 1;
    /** the moment the reports are held at */
    public ?DateTimeImmutable $clock = null;

    public function hold(int $id, int $number, string $report, string $reason, string $note = ''): void {
        $this->waiting[] = new HeldReport($this->nextHeld++, $id, $number, $report, $reason, $note, $this->clock ?? new DateTimeImmutable());
        $ids = array_map(static fn(HeldReport $h): int => $h->id, array_values(array_filter($this->waiting, static fn(HeldReport $h): bool => $h->jobId === $id)));
        $this->dropHeld($id, array_slice($ids, 0, max(0, count($ids) - HeldReport::PER_JOB)));
    }

    public function held(): array {
        return $this->waiting;
    }

    public function dropHeld(int $jobId, array $ids): void {
        $this->waiting = array_values(array_filter($this->waiting, static fn(HeldReport $h): bool => $h->jobId !== $jobId || !in_array($h->id, $ids, true)));
    }

    public function heldCounts(array $jobIds): array {
        $counts = [];
        foreach ($this->waiting as $h) {
            if (in_array($h->jobId, $jobIds, true)) {
                $counts[$h->jobId] = ['count' => ($counts[$h->jobId]['count'] ?? 0) + 1, 'reason' => $h->reason];
            }
        }
        return $counts;
    }

    public function noteResult(int $id, string $line): void {
        $this->jobs[$id] = self::with($this->jobs[$id], lastResult: ($this->jobs[$id]->lastResult ?? '') . "\n" . $line);
    }

    public function setStatus(int $id, string $status): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, status: $status);
        return true;
    }

    public function rewrite(int $id, string $title, string $prompt, ?string $origin): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, title: $title, prompt: $prompt, origin: $origin ?? $j->origin, trusted: $origin === null && $j->trusted);
        return true;
    }

    public function setSchedule(int $id, string $schedule, ?DateTimeImmutable $next): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, schedule: $schedule, nextRunAt: $next);
        return true;
    }

    public function setNext(int $id, ?DateTimeImmutable $next): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, nextRunAt: $next);
        return true;
    }

    public function resetRunning(): int {
        $count = count(array_filter($this->running));
        $this->running = [];
        return $count;
    }

    public function setWatch(int $id, ?string $url): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null) {
            return false;
        }
        $this->jobs[$id] = self::with($j, watchUrl: $url, watchHash: null);
        return true;
    }

    public function setWatchHash(int $id, string $hash): void {
        $j = $this->jobs[$id] ?? null;
        if ($j !== null) {
            $this->jobs[$id] = self::with($j, watchHash: $hash);
        }
    }

    public function bindHook(int $id, ?string $secret): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null || !$j->byEvent()) {
            return false;
        }
        $this->jobs[$id] = self::with($j, hookSecret: $secret);
        return true;
    }

    public function claimEvent(int $id): bool {
        $j = $this->jobs[$id] ?? null;
        if ($j === null || (!$j->byEvent() && !$j->byMessage()) || $j->status !== Job::ACTIVE || ($this->running[$id] ?? false)) {
            return false;
        }
        $this->running[$id] = true;
        $this->jobs[$id] = self::with($j, runs: $j->runs + 1);
        return true;
    }

    public function release(int $id): void {
        if ($this->running[$id] ?? false) {
            $this->running[$id] = false;
            $this->jobs[$id] = self::with($this->jobs[$id], runs: max(0, $this->jobs[$id]->runs - 1));
        }
    }

    public function recordDelivery(int $jobId, string $deliveryId): bool {
        if (isset($this->deliveries[$jobId][$deliveryId])) {
            return false;
        }
        $this->deliveries[$jobId][$deliveryId] = new DateTimeImmutable();
        return true;
    }

    public function deliveriesSince(int $jobId, DateTimeImmutable $since): int {
        return count(array_filter($this->deliveries[$jobId] ?? [], static fn(DateTimeImmutable $at): bool => $at >= $since));
    }

    /**
     * The same job with some of its fields changed, by their names.
     */
    private static function with(Job $j, mixed ...$changes): Job {
        /** @var array{id: int, memberId: int, messenger: string, chatId: string, title: string, prompt: string, schedule: string, nextRunAt: ?DateTimeImmutable, runs: int, lastResult: ?string, status: string} $fields */
        $fields = $changes + get_object_vars($j);
        return new Job(...$fields);
    }
}
