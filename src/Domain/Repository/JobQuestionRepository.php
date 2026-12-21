<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use OpenCCK\Domain\Job\JobQuestion;

/**
 * spec: brief/scheduler.md#вопрос-задания
 */
interface JobQuestionRepository {
    /** A new open question; null — the job has an open one already. */
    public function ask(int $jobId, int $runNumber, string $messenger, string $chatId, string $threadId, string $text, string $then, bool $runAfter, ?DateTimeImmutable $deadline): ?JobQuestion;

    /**
     * The tabs of the browser the question hands to its place.
     *
     * @param list<string> $tabs
     */
    public function setTabs(int $id, string $profile, array $tabs): void;

    /** The message that carries the question in its place. */
    public function setMessage(int $id, string $messageId): void;

    public function find(int $id): ?JobQuestion;

    public function openFor(int $jobId): ?JobQuestion;

    /**
     * Open questions asked in a place, oldest first.
     *
     * @return list<JobQuestion>
     */
    public function openAt(string $chatId, string $threadId): array;

    /**
     * Open questions whose time is over.
     *
     * @return list<JobQuestion>
     */
    public function due(DateTimeImmutable $now): array;

    /** Closes an open question; false — it was not open. */
    public function close(int $id, string $status, ?int $answeredBy = null, string $answer = ''): bool;
}
