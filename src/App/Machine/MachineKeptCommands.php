<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\Cancellation;
use Mercurius\Device\RpcError;
use Mercurius\Device\SessionClosed;
use OpenCCK\App\Agent\Sandbox\CommandState;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\Domain\Agent\BackgroundCommand;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

use function Mercurius\I18n\t;

/**
 * The commands of connected machines that go on after their call, asked for by their key. The client of the machine holds
 * them: a lost link and a restart of the application leave them running.
 *
 * spec: brief/connections.md#фоновая-команда-на-машине
 * ref: references/hermes-agent/tools/process_registry.py@e96221fa:L66-L67 — hermes keeps the finished processes of its own
 *      host; here the client of the machine does, and the server asks
 */
final class MachineKeptCommands {
    /** seconds a machine off the line is waited for after the life of its command */
    private const GRACE = 900;

    public function __construct(private readonly MachineRepository $machines, private readonly MachineHub $hub) {}

    /** Whether the client of the machine keeps a command after its call. */
    public static function can(Machine $machine): bool {
        return in_array('exec.keep', $machine->capabilities, true);
    }

    /** The key of a call for the client: 32 hex digits, made of the run and the call. */
    public static function key(int $runId, string $callId): string {
        return substr(hash('sha256', $runId . ':' . $callId), 0, 32);
    }

    /** Whether the machine is still the one the command was allowed on; a machine taken away ends its commands itself. */
    public function holds(BackgroundCommand $command): bool {
        $machine = $command->machineId === null ? null : $this->machines->byId($command->machineId);
        return $machine !== null && $machine->status === Machine::ACTIVE && $machine->memberId === $command->holder;
    }

    public function nameOf(int $machineId): string {
        return $this->machines->byId($machineId)->name ?? '#' . $machineId;
    }

    /**
     * What the machine knows of the command. Off the line it is taken for running until its life is over: the client keeps the
     * result for a day.
     *
     * @throws SandboxFailure
     */
    public function state(BackgroundCommand $command, int $wait, int $bytes, Cancellation $cancellation): CommandState {
        $seconds = $command->seconds();
        $running = new CommandState(CommandState::RUNNING, 0, durationMs: $seconds * 1000);
        if (!$this->holds($command)) {
            return new CommandState(CommandState::UNKNOWN, 0);
        }
        $session = $this->hub->await((int) $command->machineId, min(5.0, (float) $wait), $cancellation);
        if ($session === null) {
            return $seconds > $command->lifeSeconds + self::GRACE ? new CommandState(CommandState::UNKNOWN, 0) : $running;
        }
        try {
            /** @var mixed $answer */
            $answer = $session->request('exec.peek', ['key' => $command->key, 'wait' => max(0, min(25, $wait)), 'bytes' => max(0, min(MachineConsole::OUTPUT_MAX, $bytes === 0 ? MachineConsole::OUTPUT_MAX : $bytes))], (float) max(0, min(25, $wait)) + 15.0, $cancellation);
        } catch (SessionClosed) {
            return $running;
        } catch (RpcError $e) {
            throw new SandboxFailure(sprintf(t('machine.console.failed'), mb_substr($e->getMessage(), 0, 200)));
        }
        return self::read($answer, $seconds);
    }

    /** What the machine said, as far as it is well-formed. */
    private static function read(mixed $answer, int $seconds): CommandState {
        $unknown = new CommandState(CommandState::UNKNOWN, 0);
        if (!is_array($answer) || ($answer['known'] ?? null) !== true || ($answer['gone'] ?? false) === true) {
            return $unknown;
        }
        if (($answer['running'] ?? null) === true) {
            return new CommandState(CommandState::RUNNING, 0, stdout: self::text($answer, 'stdout'), stderr: self::text($answer, 'stderr'), durationMs: $seconds * 1000);
        }
        /** @var mixed $error */
        $error = $answer['error'] ?? null;
        if (is_array($error)) {
            // ended by exec.cancel, or refused by the machine before it ran
            return ($error['code'] ?? null) === MachineConsole::CANCELLED
                ? new CommandState(CommandState::ENDED, 0, 'stopped', 137, durationMs: $seconds * 1000)
                : new CommandState(CommandState::ENDED, 0, 'exited', 1, stderr: mb_substr(self::text($error, 'message'), 0, 500), durationMs: $seconds * 1000);
        }
        $result = MachineConsole::result($answer['result'] ?? null);
        return $result === null ? $unknown : new CommandState(
            CommandState::ENDED,
            0,
            $result['timedOut'] ? 'life' : 'exited',
            $result['exit'] ?? 137,
            $result['stdout'],
            $result['stderr'],
            $result['ms'],
        );
    }

    /** @param array<array-key, mixed> $of */
    private static function text(array $of, string $key): string {
        /** @var mixed $value */
        $value = $of[$key] ?? null;
        return is_string($value) ? mb_scrub($value, 'UTF-8') : '';
    }

    /** @throws SandboxFailure the machine is not on the line: the command runs on until its life is over */
    public function stop(BackgroundCommand $command, Cancellation $cancellation): void {
        $this->ask($command, 'exec.cancel', $cancellation);
        // its end is taken by whoever settles it
        $this->state($command, 5, 0, $cancellation);
    }

    public function forget(BackgroundCommand $command, Cancellation $cancellation): void {
        try {
            $this->ask($command, 'exec.forget', $cancellation);
        } catch (SandboxFailure) {
            // the client lets it go in a day
        }
    }

    /** @throws SandboxFailure */
    private function ask(BackgroundCommand $command, string $method, Cancellation $cancellation): void {
        $session = $this->hub->await((int) $command->machineId, 5.0, $cancellation);
        if ($session === null) {
            throw new SandboxFailure(sprintf(t('machine.console.not_online'), $this->nameOf((int) $command->machineId), (int) $command->machineId));
        }
        try {
            $session->request($method, ['key' => $command->key], 15.0, $cancellation);
        } catch (SessionClosed | RpcError $e) {
            throw new SandboxFailure(sprintf(t('machine.console.failed'), mb_substr($e->getMessage(), 0, 200)));
        }
    }
}
