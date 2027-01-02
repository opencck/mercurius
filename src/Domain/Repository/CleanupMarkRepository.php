<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use OpenCCK\Domain\Ops\CleanupMark;

/** spec: brief/operations.md#суточные-чистки */
interface CleanupMarkRepository {
    /** @return list<CleanupMark> */
    public function all(): array;

    public function done(string $name, DateTimeImmutable $at): void;

    /** The work failed: when it succeeded last stays as it was. */
    public function failed(string $name, DateTimeImmutable $at, string $error): void;

    /**
     * Forgets the marks of works that are no more; returns how many.
     *
     * @param list<string> $names the works there are
     */
    public function keepOnly(array $names): int;
}
