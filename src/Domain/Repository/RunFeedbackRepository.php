<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;

/**
 * Feedback on answers of the agent (👍/👎 under an answer): one vote of a participant per run.
 *
 * spec: brief/channels.md#slack-ответ-статус-и-стрим
 */
interface RunFeedbackRepository {
    /** The vote of a participant on a run; a second press changes it. */
    public function record(int $runId, int $principalId, bool $up, DateTimeImmutable $at): void;

    /** @return array{up: int, down: int} votes since then */
    public function summary(DateTimeImmutable $since): array;

    /**
     * Runs voted down since then, the newest first.
     *
     * @return list<array{run: int, at: DateTimeImmutable}>
     */
    public function downs(DateTimeImmutable $since, int $limit): array;
}
