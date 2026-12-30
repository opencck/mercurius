<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use Amp\Process\Process;
use Amp\TimeoutCancellation;
use OpenCCK\Domain\Agent\SandboxLimits;
use Throwable;

use function Amp\async;
use function Amp\ByteStream\buffer;
use function Amp\delay;
use function Mercurius\I18n\t;

/**
 * The daemons of the sandbox: long-lived processes of a context that the application starts, watches and stops. A
 * daemon runs as the user of the context in its folder, like a command, with no idle limit and a count of its own.
 * Its output goes to a log in its folder, written by a process of the same user that turns the file over at its size:
 * the executor itself never writes into a member's folder. Stopping sends SIGTERM to its whole session and SIGKILL
 * after a grace period, so everything it started goes with it.
 *
 * spec: brief/agent-loop.md#службы-песочницы
 * ref: references/hermes-agent/tools/process_registry.py@e96221fa — a registry of background processes with output,
 *      polling, kill and a cap; here a daemon is kept by the application and restarted, not owned by a session
 */
final class Daemons {
    /** the executor's own guard; the application keeps the limits of the agent below it */
    public const TOTAL = 64;
    public const NAME = '/^[a-z0-9][a-z0-9_-]{0,31}$/D';
    /** seconds a new daemon is watched until it listens on its ports, and between two looks */
    private const OPENING = 60.0;
    private const OPENING_STEP = 0.3;
    public const LOG_DIR = '.mercurius/daemons';
    private const GRACE = 10.0;
    private const TAIL_MAX = 200_000;
    /** turns the log over at its size: the file and one older copy */
    private const ROTATE = 'import sys,os
p,m=sys.argv[1],int(sys.argv[2])
f=open(p,"ab",0)
while True:
    b=sys.stdin.buffer.read1(65536)
    if not b:
        break
    f.write(b)
    if f.tell()>m:
        f.close()
        os.replace(p,p+".1")
        f=open(p,"ab",0)';

    /** @var array<string, array{holder: int, name: string, process: Process, started: int, exit: ?int, ports: list<int>}> */
    private array $daemons = [];

    public function __construct(
        private readonly CommandRunner $runner,
        private readonly Users $users,
        private readonly Workspace $workspace,
        private readonly ProcessTree $tree = new ProcessTree(),
        /** the ports of daemons; null — sockets only */
        private readonly ?DaemonPorts $ports = null,
    ) {}

    private ?DaemonEntrance $entrance = null;

    /** spec: brief/agent-loop.md#точка-входа-служб — each daemon gets the socket of the entrance */
    public function useEntrance(DaemonEntrance $entrance): void {
        $this->entrance = $entrance;
    }

    /** The pid of the root process of a running daemon. */
    public function rootOf(int $holder, string $name): ?int {
        $daemon = $this->daemons[$holder . ':' . $name] ?? null;
        return $daemon !== null && $daemon['process']->isRunning() ? $daemon['process']->getPid() : null;
    }

    /** Whether a daemon can get a port here (nftables works), not only a socket. */
    public function ports(): bool {
        return $this->ports?->works() ?? false;
    }

    /**
     * @param array<string, string> $env extra variables (secrets, the socket): into the environment, never the arguments
     * @param list<int> $ports ports of the closed range the daemon listens on
     * @return array{pid: int}
     * @throws SandboxError
     */
    public function start(int $holder, SandboxLimits $limits, string $name, string $command, string $cwd, array $env, int $logBytes, int $memoryBytes, array $ports = []): array {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new SandboxError(t('sandbox.daemons.bad_name'), 400);
        }
        if ($ports !== []) {
            // spec: brief/agent-loop.md#сеть-служб — ports of the closed range, none another daemon has
            if (!$this->ports() || count($ports) > 8) {
                throw new SandboxError(t('sandbox.daemons.no_ports'), 409);
            }
            foreach ($ports as $port) {
                if ($port < DaemonPorts::FIRST || $port > DaemonPorts::LAST) {
                    throw new SandboxError(t('sandbox.daemons.no_ports'), 409);
                }
                foreach ($this->daemons as $other) {
                    if (in_array($port, $other['ports'], true) && !($other['holder'] === $holder && $other['name'] === $name) && $other['process']->isRunning()) {
                        throw new SandboxError(t('sandbox.daemons.port_taken'), 409);
                    }
                }
            }
            $env['MERCURIUS_DAEMON_PORT'] = (string) $ports[0];
            $env['MERCURIUS_DAEMON_PORTS'] = implode(',', $ports);
        }
        $key = $holder . ':' . $name;
        if (isset($this->daemons[$key]) && $this->daemons[$key]['process']->isRunning()) {
            return ['pid' => $this->daemons[$key]['process']->getPid()];
        }
        $running = count(array_filter($this->daemons, static fn(array $d): bool => $d['process']->isRunning()));
        if ($running >= self::TOTAL) {
            throw new SandboxError(sprintf(t('sandbox.streams.too_many'), self::TOTAL), 429);
        }
        CommandRunner::checkEnv($env);
        $this->users->ensure($holder);
        if ($this->entrance !== null) {
            try {
                $env['MERCURIUS_ENTRY'] = $this->entrance->open($holder, $name);
            } catch (Throwable) {
                // without the entrance the daemon still runs: it may only wake a job
            }
        }
        $log = '"$HOME/' . self::LOG_DIR . '/' . $name . '.log"';
        $logBytes = max(10_000, min($logBytes, 100_000_000));
        // the log is written by the user's own process; the shell of the daemon replaces itself with the command
        $wrapped = 'mkdir -p "$HOME/' . self::LOG_DIR . '" && chmod 700 "$HOME/' . self::LOG_DIR . '" && '
            . 'exec > >(exec python3 -u -c ' . self::quote(self::ROTATE) . ' ' . $log . ' ' . $logBytes . ') 2>&1 < /dev/null; '
            . 'export MERCURIUS_DAEMON_SOCKET="$HOME/' . self::LOG_DIR . '/' . $name . '.sock"; '
            . 'printf "\n== %s start ==\n" "$(date -u +%FT%TZ)"; ' . $command;
        $process = Process::start($this->runner->daemonArgv($holder, $limits, $cwd, $memoryBytes), $this->workspace->home($holder), $this->runner->baseEnv($holder) + $env);
        $process->getStdin()->write(CommandRunner::input($wrapped));
        $process->getStdin()->close();
        async(static fn() => buffer($process->getStdout()))->ignore();
        async(static fn() => buffer($process->getStderr()))->ignore();
        $this->daemons[$key] = ['holder' => $holder, 'name' => $name, 'process' => $process, 'started' => time(), 'exit' => null, 'ports' => $ports];
        async(function () use ($key, $process): void {
            $code = $process->join();
            if (isset($this->daemons[$key]) && $this->daemons[$key]['process'] === $process) {
                $this->daemons[$key]['exit'] = $code;
            }
        })->ignore();
        if ($ports !== []) {
            async(fn() => $this->openPorts($key, $process))->ignore();
        }
        return ['pid' => $process->getPid()];
    }

    /**
     * Opens the ports of a daemon that has just started as soon as it listens: who started it connects at once, and the
     * next reading of the list may be a pass of the application away. Later the list keeps the ports by who listens.
     *
     * spec: brief/agent-loop.md#сеть-служб
     */
    private function openPorts(string $key, Process $process): void {
        $ports = $this->daemons[$key]['ports'] ?? [];
        $open = false;
        for ($waited = 0.0; $waited < self::OPENING; $waited += self::OPENING_STEP) {
            delay(self::OPENING_STEP);
            $daemon = $this->daemons[$key] ?? null;
            if ($daemon === null) {
                // stopped, maybe while a rule was being written
                foreach ($ports as $port) {
                    $this->ports?->close($port);
                }
                return;
            }
            if ($open || $daemon['process'] !== $process || !$process->isRunning()) {
                return;
            }
            $states = [];
            foreach ($ports as $port) {
                $states[] = $this->ports?->check($port, $this->workspace->uid($daemon['holder']));
            }
            $open = array_unique($states) === ['own'];
        }
    }

    /** SIGTERM to the session, SIGKILL after the grace period; false — no such daemon running. */
    public function stop(int $holder, string $name): bool {
        $key = $holder . ':' . $name;
        $daemon = $this->daemons[$key] ?? null;
        if ($daemon === null) {
            return false;
        }
        unset($this->daemons[$key]);
        $this->entrance?->close($holder, $name);
        foreach ($daemon['ports'] as $port) {
            $this->ports?->close($port);
        }
        $process = $daemon['process'];
        if (!$process->isRunning()) {
            return false;
        }
        try {
            $this->tree->killSession($process->getPid(), 15);
            try {
                $process->join(new TimeoutCancellation(self::GRACE));
            } catch (Throwable) {
                // did not end in time
            }
            $this->tree->killSession($process->getPid());
            // the process may have ended between the two calls: kill() of an ended one throws, and that is fine
            $process->kill();
        } catch (Throwable) {
            // already gone
        }
        return true;
    }

    /**
     * The daemons the executor keeps for a holder (every holder for null).
     *
     * The port of each is checked on the way: open while a process of its user listens on it, closed otherwise.
     *
     * port_state: foreign when another user listens on any of its ports, own when it listens on all, none otherwise.
     *
     * @return list<array{holder: int, name: string, pid: int, running: bool, exit_code: ?int, started: int, ports: list<int>, port_state: string}>
     */
    public function list(?int $holder): array {
        $found = [];
        foreach ($this->daemons as $d) {
            if ($holder !== null && $d['holder'] !== $holder) {
                continue;
            }
            $running = $d['process']->isRunning();
            $states = [];
            $ports = $this->ports;
            foreach ($ports === null ? [] : $d['ports'] as $port) {
                if ($ports === null) {
                    break;
                }
                if ($running) {
                    $states[] = $ports->check($port, $this->workspace->uid($d['holder']));
                } else {
                    $ports->close($port);
                }
            }
            $state = match (true) {
                in_array('foreign', $states, true) => 'foreign',
                $states !== [] && array_unique($states) === ['own'] => 'own',
                default => 'none',
            };
            $found[] = ['holder' => $d['holder'], 'name' => $d['name'], 'pid' => $d['process']->getPid(), 'running' => $running, 'exit_code' => $d['exit'], 'started' => $d['started'], 'ports' => $d['ports'], 'port_state' => $state];
        }
        return $found;
    }

    /**
     * The end of the log of a daemon, read as the user of its context.
     *
     * @throws SandboxError
     */
    public function tail(int $holder, SandboxLimits $limits, string $name, int $bytes): string {
        if (preg_match(self::NAME, $name) !== 1) {
            throw new SandboxError(t('sandbox.daemons.bad_name'), 400);
        }
        $bytes = max(1, min($bytes, self::TAIL_MAX));
        $file = '"$HOME/' . self::LOG_DIR . '/' . $name . '.log"';
        $result = $this->runner->run($holder, $limits, 'if [ -f ' . $file . ' ]; then tail -c ' . $bytes . ' ' . $file . '; fi', $this->workspace->home($holder), 20, null, new \Amp\NullCancellation());
        return $result->stdout;
    }

    public function stopAll(): void {
        foreach ($this->daemons as $d) {
            $this->stop($d['holder'], $d['name']);
        }
    }

    private static function quote(string $value): string {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}
