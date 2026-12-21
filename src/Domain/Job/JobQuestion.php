<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Job;

use DateTimeImmutable;

/**
 * A question a run of a job asked a person in the place of the job's report. The run does not wait: the conversation of
 * that place takes the answer and closes the question.
 *
 * spec: brief/scheduler.md#вопрос-задания
 */
final class JobQuestion {
    public const OPEN = 'open';
    public const ANSWERED = 'answered';
    public const EXPIRED = 'expired';
    public const WITHDRAWN = 'withdrawn';

    public function __construct(
        public readonly int $id,
        public readonly int $jobId,
        public readonly int $runNumber,
        public readonly string $messenger,
        public readonly string $chatId,
        public readonly string $threadId,
        public readonly string $messageId,
        public readonly string $text,
        /** what the conversation that takes the answer should do with it */
        public readonly string $then,
        /** the job runs again at once when the answer comes */
        public readonly bool $runAfter,
        /** null — it waits without a bound */
        public readonly ?DateTimeImmutable $deadline,
        public readonly string $status,
        public readonly ?int $answeredBy = null,
        public readonly string $answer = '',
        public readonly ?DateTimeImmutable $createdAt = null,
        /** the profile of the browser the handed tabs are in; '' — none handed */
        public readonly string $profile = '',
        /** @var list<string> the names of the tabs handed to the place */
        public readonly array $tabs = [],
    ) {}

    public function open(): bool {
        return $this->status === self::OPEN;
    }
}
