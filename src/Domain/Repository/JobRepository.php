<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use OpenCCK\Domain\Job\Job;

/**
 * spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов
 */
interface JobRepository {
    /** @param string|null $origin the outside data the run that sets the job up had read */
    public function create(int $memberId, string $messenger, string $chatId, string $title, string $prompt, string $schedule, ?DateTimeImmutable $nextRunAt, ?string $origin = null, string $threadId = ''): Job;

    /** The owner trusts the source of the job, or no longer does. */
    public function setTrusted(int $id, bool $trusted): bool;

    /** spec: brief/scheduler.md#как-сделано-задания-по-событию-и-проекты — the filter of webhook events of a job */
    public function setHookFilter(int $id, string $filter): bool;

    /** spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов — the model role of a job's runs: '' or 'cheap' */
    public function setModelRole(int $id, string $role): bool;

    /**
     * Puts a job into a project, or takes it out (null).
     *
     * spec: brief/scheduler.md#задания-проекта
     */
    public function setProject(int $id, ?int $projectId): bool;

    /**
     * The check before a run ('' — none), the job's own ceiling of tokens a run (0 — the ceiling of every job), whether
     * the output of the check is the report, and whether only a changed output starts a run. Another check, or the watch
     * turned on, starts from a new baseline.
     *
     * spec: brief/scheduler.md#проверка-перед-запуском-и-лимит-задания
     */
    public function setRunOptions(int $id, string $check, int $tokenBudget, bool $noModel = false, bool $onChange = false): bool;

    /** The fingerprint of the output of the check, kept before the run it starts. */
    public function setCheckHash(int $id, string $hash): void;

    /**
     * spec: brief/scheduler.md#инструменты-задания
     *
     * @param list<string>|null $tools null — every tool of the policy
     * @param list<string> $skills
     */
    public function setToolset(int $id, ?array $tools, array $skills): bool;

    /** spec: brief/scheduler.md#задание-по-сообщению — who writes and which words start the job */
    public function setMessageFilter(int $id, string $filter): bool;

    /**
     * Active jobs run by a message in this place.
     *
     * spec: brief/scheduler.md#задание-по-сообщению
     *
     * @return list<Job>
     */
    public function byMessagePlace(string $messenger, string $chatId, string $threadId): array;

    /** spec: brief/scheduler.md#место-итога-задания — where the report of a job goes */
    public function setDelivery(int $id, string $deliver, string $chat, string $thread): bool;

    /**
     * @param list<int> $projectIds
     * @return list<Job> the jobs of these projects that are not done, newest first
     */
    public function ofProjects(array $projectIds): array;

    public function find(int $id): ?Job;

    /**
     * Jobs that ran and are over (a one-off job after its run), newest first: they stay visible for a while, so nobody
     * takes a finished job for one that never was.
     *
     * @param ?int $memberId null — of everyone
     * @param list<int> $projectIds also the jobs of these projects
     * @return list<Job>
     */
    public function finished(?int $memberId, array $projectIds, DateTimeImmutable $since): array;

    /** @return list<Job> active and paused jobs of a member (all of them for null), newest first */
    public function list(?int $memberId): array;

    /** @return list<Job> active jobs due by $now that are not running */
    public function due(DateTimeImmutable $now, int $limit): array;

    /**
     * Claims a due job: moves its next run (null — a one-off is done after this run) and marks it running, only if it
     * is still due and not running. False — someone else has it.
     */
    public function claim(int $id, DateTimeImmutable $now, ?DateTimeImmutable $next): bool;

    /** The run ended: its result, running no more. */
    public function finish(int $id, string $result): void;

    /** Sets or clears (null) the address the job watches; its fingerprint starts anew. */
    public function setWatch(int $id, ?string $url): bool;

    /** Remembers the fingerprint of what the watched address gave. */
    public function setWatchHash(int $id, string $hash): void;

    /**
     * A report waits its turn; above HeldReport::PER_JOB the oldest of the job goes.
     *
     * spec: brief/scheduler.md#очередь-итогов
     */
    public function hold(int $id, int $number, string $report, string $reason, string $note = ''): void;

    /** @return list<\OpenCCK\Domain\Job\HeldReport> in the order they were held */
    public function held(): array;

    /**
     * These reports of a job wait no more.
     *
     * @param list<int> $ids
     */
    public function dropHeld(int $jobId, array $ids): void;

    /**
     * @param list<int> $jobIds
     * @return array<int, array{count: int, reason: string}> job => how many wait and why the last one does
     */
    public function heldCounts(array $jobIds): array;

    /** The last result of a job gets a line: why its report could not be delivered. */
    public function noteResult(int $id, string $line): void;

    public function setStatus(int $id, string $status): bool;

    /** Moves the next run: resuming counts it from now, a run now puts it at now. */
    public function setNext(int $id, ?DateTimeImmutable $next): bool;

    /**
     * A new title and text; a text written after outside data carries its mark ($origin) and loses the trust.
     * False when there is no such job.
     */
    public function rewrite(int $id, string $title, string $prompt, ?string $origin): bool;

    /** A new schedule and its next run; false when there is no such job. */
    public function setSchedule(int $id, string $schedule, ?DateTimeImmutable $next): bool;

    /** After a restart nothing runs. */
    public function resetRunning(): int;

    /** Names the vault secret that signs the webhook of a job by event; null stops taking the webhook. */
    public function bindHook(int $id, ?string $secret): bool;

    /** Claims an active job by event that is not running: marks it running and counts the run. */
    public function claimEvent(int $id): bool;

    /** Running no more, without a result: a claimed event turned out to be a repeat. */
    public function release(int $id): void;

    /** Records a webhook delivery; false — this delivery was taken before. */
    public function recordDelivery(int $jobId, string $deliveryId): bool;

    public function deliveriesSince(int $jobId, DateTimeImmutable $since): int;
}
