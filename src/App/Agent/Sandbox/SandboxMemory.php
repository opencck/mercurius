<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

use Amp\Cancellation;
use OpenCCK\Domain\Agent\SandboxLimits;

/**
 * The memory of the container all commands share, for the agent to choose how many threads a heavy work gets.
 *
 * spec: brief/agent-loop.md#ресурсы-сервера-и-песочницы
 */
interface SandboxMemory {
    /**
     * @return array{used: int, limit: ?int}|null limit: null — none is set; null — not known
     * @throws SandboxFailure
     */
    public function memory(int $holder, SandboxLimits $limits, Cancellation $cancellation): ?array;
}
