<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

use Amp\Cancellation;
use OpenCCK\Domain\Agent\SandboxLimits;
use SensitiveParameter;

/**
 * A sandbox that keeps the daemons of the contexts: long-lived processes the application starts and watches.
 *
 * spec: brief/agent-loop.md#службы-песочницы
 */
interface RunsDaemons {
    /**
     * @param array<string, string> $env secrets and the socket, into the environment of the process
     * @param list<int> $ports the ports of the daemon of the closed range
     * @throws SandboxFailure
     */
    public function daemonStart(int $holder, SandboxLimits $limits, string $name, string $command, string $cwd, #[SensitiveParameter] array $env, int $logBytes, int $memoryBytes, array $ports, Cancellation $cancellation): int;

    /** false — it was not running */
    public function daemonStop(int $holder, SandboxLimits $limits, string $name, Cancellation $cancellation): bool;

    /**
     * The daemons the sandbox keeps: of a holder, or of all of them. port_state: own — its user listens and the port is
     * open to it, none — nobody listens yet, foreign — another user took the port.
     *
     * @return list<array{holder: int, name: string, pid: int, running: bool, exit_code: ?int, started: int, port_state: string}>
     * @throws SandboxFailure
     */
    public function daemonList(?int $holder, SandboxLimits $limits, Cancellation $cancellation): array;

    /**
     * The calls daemons made at the entrance, waiting up to $wait seconds for one.
     *
     * spec: brief/agent-loop.md#точка-входа-служб
     * @return list<array{id: string, holder: int, name: string, method: string, params: array<string, mixed>}>
     */
    public function daemonCalls(int $wait, Cancellation $cancellation): array;

    /** @param array<string, mixed> $answer what the daemon gets back */
    public function daemonAnswer(string $call, array $answer, Cancellation $cancellation): void;

    /** The end of the log of a daemon. */
    public function daemonLog(int $holder, SandboxLimits $limits, string $name, int $bytes, Cancellation $cancellation): string;
}
