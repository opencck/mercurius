<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

use Amp\Cancellation;
use OpenCCK\Domain\Agent\SandboxLimits;

/**
 * A sandbox that keeps forwards of machine ports: a relay of the participant on a Unix socket in their folder, going
 * through the machine door to one direction.
 *
 * spec: brief/connections.md#сеть-через-машину
 */
interface ForwardsPorts {
    /**
     * @param array{host: string, port: int, login: string, password: string} $door
     * @return array{id: string, socket: string} the forward and the path of its socket inside the participant's folder
     * @throws SandboxFailure
     */
    public function forwardOpen(int $principalId, SandboxLimits $limits, string $name, string $host, int $port, int $ttlSeconds, array $door, Cancellation $cancellation): array;

    public function forwardClose(int $principalId, SandboxLimits $limits, string $id): bool;
}
