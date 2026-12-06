<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Machine;

/**
 * Credentials of the machine door: a route for MCP (any open direction of its context) or one forward (one direction).
 *
 * spec: brief/connections.md#сеть-через-машину
 */
final class MachineDoorKey {
    public const ROUTE = 'route';
    public const FORWARD = 'forward';

    public function __construct(
        public readonly int $id,
        public readonly string $hash,
        public readonly int $principalId,
        public readonly string $context,
        public readonly int $machineId,
        public readonly string $kind,
        public readonly ?string $host,
        public readonly ?int $port,
        public readonly string $label,
        public readonly ?int $expiresAt,
        public readonly bool $revoked,
    ) {}

    public function live(int $now): bool {
        return !$this->revoked && ($this->expiresAt === null || $this->expiresAt > $now);
    }
}
