<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Job;

use DateTimeImmutable;

/** A report of a job that has not gone out yet. spec: brief/scheduler.md#очередь-итогов */
final class HeldReport {
    /** the quiet hours of its place */
    public const QUIET = 'quiet';
    /** the cap of messages by initiative for the day */
    public const CAP = 'cap';
    /** the messenger did not take it */
    public const DELIVERY = 'delivery';
    /** reports of one job kept at most: the oldest goes first */
    public const PER_JOB = 5;
    public const DAYS = 3;

    public function __construct(
        public readonly int $id,
        public readonly int $jobId,
        public readonly int $number,
        public readonly string $report,
        public readonly string $reason,
        /** why it is late, said with it */
        public readonly string $note,
        public readonly DateTimeImmutable $heldAt,
    ) {}
}
