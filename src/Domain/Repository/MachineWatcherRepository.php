<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * Whom the holder of a machine lets see its screen or hear its sound live for good, or never.
 *
 * spec: brief/connections.md#живой-экран-и-звук
 */
interface MachineWatcherRepository {
    /** @return 'always'|'never'|null */
    public function decision(int $machineId, int $memberId, string $kind): ?string;

    /** @param 'always'|'never' $decision */
    public function decide(int $machineId, int $memberId, string $kind, string $decision): void;

    public function forget(int $machineId, int $memberId, string $kind): bool;

    /** @return list<array{member: int, kind: string, decision: string}> */
    public function of(int $machineId): array;
}
