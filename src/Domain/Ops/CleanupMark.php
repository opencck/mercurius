<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Ops;

use DateTimeImmutable;

/**
 * When a daily cleanup ran last.
 *
 * spec: brief/operations.md#суточные-чистки
 */
final readonly class CleanupMark {
    public function __construct(
        public string $name,
        /** null — it has not succeeded yet */
        public ?DateTimeImmutable $doneAt,
        public DateTimeImmutable $triedAt,
        /** the class of the last error; null — the last try succeeded */
        public ?string $error = null,
    ) {}
}
