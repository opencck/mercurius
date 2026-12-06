<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use OpenCCK\Domain\Machine\MachineDoorKey;

/**
 * Directions a holder opened on a machine for a context, and the credentials of the machine door.
 *
 * spec: brief/connections.md#сеть-через-машину
 */
interface MachineNetRepository {
    public function allow(int $machineId, string $context, string $host, int $port, ?int $by): void;

    public function deny(int $machineId, string $context, string $host, int $port): bool;

    public function allowed(int $machineId, string $context, string $host, int $port): bool;

    /** @return list<array{host: string, port: int}> */
    public function directions(int $machineId, string $context): array;

    /** @return int the number of the credentials */
    public function addKey(string $hash, int $principalId, string $context, int $machineId, string $kind, ?string $host, ?int $port, string $label, ?int $ttlSeconds): int;

    public function key(int $id): ?MachineDoorKey;

    public function revokeKey(int $id): bool;

    public function setLabel(int $id, string $label): void;

    /**
     * Live credentials of a participant, of one kind; null kind — every kind.
     *
     * @return list<MachineDoorKey>
     */
    public function keysOf(int $principalId, ?string $kind = null): array;

    /** @return list<MachineDoorKey> live credentials leading to a machine */
    public function keysTo(int $machineId): array;
}
