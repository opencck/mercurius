<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

use Amp\Cancellation;
use OpenCCK\Domain\Agent\SandboxLimits;

/**
 * A sandbox that knows commands by a key: one goes on after its call, and after a restart of the application.
 *
 * spec: brief/agent-loop.md#фоновые-команды
 */
interface KeepsCommands {
    /**
     * @param array<string, string> $env
     * @param positive-int $timeoutSeconds how long the call waits
     * @param bool $detach at that term the command goes on in the background
     * @throws SandboxFailure
     */
    public function execKept(int $holder, SandboxLimits $limits, string $callId, string $key, string $command, string $cwd, int $timeoutSeconds, array $env, bool $detach, int $lifeSeconds, Cancellation $cancellation): CommandOutcome;

    /**
     * @param int $bytes of the end of each stream; 0 — all that is kept
     * @param bool $adopt a command still in a call nobody waits for goes to the background
     * @throws SandboxFailure
     */
    public function commandState(int $holder, SandboxLimits $limits, string $key, int $wait, int $bytes, bool $adopt, Cancellation $cancellation): CommandState;

    /**
     * @return list<array{holder: int, key: string}> background commands that ended and were not forgotten
     * @throws SandboxFailure
     */
    public function commandsEnded(int $wait, Cancellation $cancellation): array;

    /** @throws SandboxFailure */
    public function commandStop(int $holder, SandboxLimits $limits, string $key, Cancellation $cancellation): bool;

    /** @throws SandboxFailure */
    public function commandForget(int $holder, SandboxLimits $limits, string $key, Cancellation $cancellation): void;
}
