<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Job;

use DateTimeImmutable;

/**
 * One run of a job as the log keeps it: what came of it, what it spent and what it said.
 *
 * spec: brief/scheduler.md#журнал-запусков-заданий
 */
final class JobRun {
    /** the model answered; its result went to the place of the job */
    public const DONE = 'done';
    /** the model answered with the marker of silence: nothing went out */
    public const SILENT = 'silent';
    /** the check before the run said there is no work: no model */
    public const SKIPPED = 'skipped';
    /** the watched page did not change: no model */
    public const UNCHANGED = 'unchanged';
    /** the question of the job waits for a person: no run */
    public const WAITS = 'waits';
    /** the run waits for the owner's decision on a card */
    public const APPROVAL = 'approval';
    /** the run, its check or its page failed */
    public const FAILED = 'failed';
    public const OUTCOMES = [self::DONE, self::SILENT, self::SKIPPED, self::UNCHANGED, self::WAITS, self::APPROVAL, self::FAILED];
    public const RESULT_MAX = 2000;
    public const ACTIONS_MAX = 2000;

    public function __construct(
        public readonly int $id,
        public readonly int $jobId,
        public readonly int $number,
        public readonly ?int $projectId,
        public readonly DateTimeImmutable $startedAt,
        public readonly DateTimeImmutable $finishedAt,
        public readonly string $outcome,
        public readonly int $tokens,
        public readonly string $result,
        public readonly ?int $runId,
        /** the run read outside data: its result is not to be taken on trust */
        public readonly bool $outside,
        /** what the run did outside, in words of the application; '' — nothing; spec: brief/scheduler.md#молчание-задания */
        public readonly string $actions = '',
    ) {}
}
