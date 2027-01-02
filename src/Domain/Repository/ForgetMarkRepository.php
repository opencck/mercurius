<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * Up to which message the talk is not read for new facts: what was said before a forgetting would bring it back.
 *
 * spec: brief/memory.md#забывание
 */
interface ForgetMarkRepository {
    /** Everything stored up to now is before the mark of this scope. */
    public function mark(string $scope): void;

    /**
     * @param list<string> $scopes
     * @return int the last message before the newest mark of these scopes; 0 — nothing was forgotten there
     */
    public function last(array $scopes): int;
}
