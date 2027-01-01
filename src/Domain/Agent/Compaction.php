<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

use DateTimeImmutable;

/**
 * Compaction state of a conversation: the summary of its early part, where that part ends, failed attempts.
 *
 * spec: brief/agent-loop.md#сжатие-контекста
 */
final class Compaction {
    public function __construct(
        public readonly ?string $summary,
        /** id of the last message the summary covers; the model gets only messages after it */
        public readonly int $uptoId,
        public readonly int $failures,
        public readonly ?DateTimeImmutable $cooldownUntil,
        /** the message with the summary as the model gets it; null — not built yet (spec: brief/agent-loop.md#готовое-сообщение-резюме) */
        public readonly ?string $message = null,
        /** the history begins after this message and only a compaction moves it; null — the last messages (spec: brief/agent-loop.md#начало-истории) */
        public readonly ?int $historyStart = null,
    ) {}

    /** More messages than this are not read at once: with a pinned start it is a reason to compact, not a window. */
    public const HISTORY_CAP = 2000;

    /**
     * The model gets the messages after this one.
     *
     * ref: references/hermes-agent/agent/turn_context.py@e96221fa:L1429-L1435 — the history is repeated byte for byte and only
     *      a compaction moves its beginning; there it is the memory of one session, here rows of many runs, so the
     *      conversation keeps where it begins
     */
    public function after(): int {
        return max($this->uptoId, $this->historyStart ?? 0);
    }

    /**
     * @param positive-int $window
     * @return positive-int
     */
    public function limit(int $window): int {
        return $this->historyStart === null ? $window : self::HISTORY_CAP;
    }
}
