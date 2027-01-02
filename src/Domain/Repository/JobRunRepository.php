<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use OpenCCK\Domain\Job\JobRun;

/**
 * spec: brief/scheduler.md#журнал-запусков-заданий
 */
interface JobRunRepository {
    /** Keeps one run; the result is cut to JobRun::RESULT_MAX. */
    public function add(int $jobId, int $number, ?int $projectId, DateTimeImmutable $startedAt, string $outcome, int $tokens, string $result, ?int $runId, bool $outside, string $actions = ''): void;

    /**
     * The runs of the jobs that began within [from, to), newest first.
     *
     * @param list<int> $jobIds
     * @return list<JobRun>
     */
    public function list(array $jobIds, DateTimeImmutable $from, DateTimeImmutable $to, int $limit): array;

    /** The last run of a job that said something (done or silent); null — none kept. */
    public function latest(int $jobId): ?JobRun;

    /** The last run of a job whatever came of it; null — none kept. */
    public function last(int $jobId): ?JobRun;

    /**
     * What the jobs did since a moment: runs, those with a model among them, and tokens.
     *
     * spec: brief/scheduler.md#журнал-запусков-заданий
     *
     * @param list<int> $jobIds
     * @return array<int, array{runs: int, model: int, tokens: int}> only the jobs that ran
     */
    public function day(array $jobIds, DateTimeImmutable $since): array;

    /** The tokens of every run of the agent since a moment, of jobs or not. */
    public function agentTokens(DateTimeImmutable $since): int;

    /** Forgets the runs that began before the moment; how many went. */
    public function prune(DateTimeImmutable $before): int;

    /**
     * The jobs whose last result a job takes into its run.
     *
     * @return list<int>
     */
    public function sources(int $jobId): array;

    /** @param list<int> $sourceIds */
    public function setSources(int $jobId, array $sourceIds): void;
}
