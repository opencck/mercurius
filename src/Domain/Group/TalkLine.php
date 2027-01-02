<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Group;

/** A line of the group talk. */
final class TalkLine {
    public function __construct(
        public readonly int $id,
        public readonly string $line,
        /** who wrote it, as the messenger names them; '' — not known */
        public readonly string $userId = '',
    ) {}
}
