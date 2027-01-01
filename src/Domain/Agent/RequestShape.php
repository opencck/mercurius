<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * How the loop put a request together, which the request itself does not tell.
 *
 * spec: brief/operations.md#наблюдение-запроса-и-причина-промаха-кеша
 */
final class RequestShape {
    /**
     * @param non-negative-int $head messages after the system one that come before the run: a summary and the history
     * @param non-negative-int $tail messages at the end that only this request has
     * @param bool $summary whether the first of the head is a summary
     * @param int|null $predicted tokens the loop expected the request to take; null — not estimated
     * @param bool|null $anchored whether the estimate was counted from what the last call took
     */
    public function __construct(
        public readonly RequestKind $kind = RequestKind::Turn,
        public readonly int $head = 0,
        public readonly int $tail = 0,
        public readonly bool $summary = false,
        public readonly ?int $predicted = null,
        public readonly ?bool $anchored = null,
    ) {}
}
