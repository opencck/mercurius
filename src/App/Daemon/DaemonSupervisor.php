<?php

declare(strict_types=1);

namespace OpenCCK\App\Daemon;

use Amp\NullCancellation;
use Closure;
use DateTimeImmutable;
use OpenCCK\App\Agent\Sandbox\RunsDaemons;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Daemon\Daemon;
use OpenCCK\Domain\Repository\DaemonRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function Mercurius\I18n\t;

/**
 * Keeps the daemons of the contexts as their records say: starts them, stops them, and on each tick compares the
 * records with what the sandbox runs. A daemon that ended is started again after a pause that grows with its failures
 * in a row; after the last failure allowed it is left stopped and its creator is told. A daemon the sandbox lost (the
 * sandbox restarted) is started again at once, without counting a failure. Secrets come into its environment by name,
 * as a command of its context would get them.
 *
 * spec: brief/agent-loop.md#службы-песочницы
 * ref: references/hermes-agent/tools/process_registry.py@e96221fa — background processes kept with their output and a
 *      cap; here they are records of the application, restarted after a failure and after a restart of the sandbox
 */
final class DaemonSupervisor {
    /** a daemon that lived this long is well: its failures are forgotten */
    private const HEALTHY_SECONDS = 600;
    private const PAUSE_FIRST = 5;
    private const PAUSE_MAX = 300;
    public const VARIABLE = '/^[A-Z_][A-Z0-9_]{0,63}$/D';
    /** the range of ports the sandbox closes to everyone but the user of a daemon (spec: brief/agent-loop.md#сеть-служб) */
    public const PORT_FIRST = 47000;
    public const PORT_LAST = 47999;

    /** @var array<int, int> when a waiting daemon starts again, by its number */
    private array $retryAt = [];
    /** @var array<int, bool> whether the files of a daemon matched its repository at its last start */
    private array $checked = [];
    private ?\OpenCCK\App\Agent\Grants\RepoFolders $folders = null;

    /** spec: brief/agent-loop.md#точка-входа-служб — the files of a daemon are checked as a grant of a folder is */
    public function useFolders(\OpenCCK\App\Agent\Grants\RepoFolders $folders): void {
        $this->folders = $folders;
    }

    /**
     * Whether the script a daemon runs was, at its last start, what the branch of its repository holds: only then do
     * the saved grants of the daemon apply; otherwise it counts as started by outside data.
     */
    public function checked(Daemon $daemon): bool {
        return $this->checked[$daemon->id] ?? false;
    }

    /**
     * @param Closure(string): ?int $holderOf the holder of the folder of a context; null — no folder (no owner)
     * @param Closure(string): ?SandboxLimits $limitsOf the limits of commands of a context
     * @param Closure(string, string): ?string $secretOf the value of a secret in a context
     * @param Closure(Daemon, string): void $tell tells the creator and the owner of the context
     * @param Closure(): array{perContext: int, total: int, memoryBytes: int, logBytes: int, failures: int} $limits
     * @param Closure(): int $now
     */
    public function __construct(
        private readonly DaemonRepository $daemons,
        private readonly RunsDaemons $sandbox,
        private readonly Closure $holderOf,
        private readonly Closure $limitsOf,
        private readonly Closure $secretOf,
        private readonly Closure $tell,
        private readonly Closure $limits,
        private readonly LoggerInterface $logger,
        private readonly ?Closure $now = null,
    ) {}

    /**
     * A new daemon of a context, started at once.
     *
     * @param array<string, string> $secrets
     * @return Daemon|string the daemon, or why not
     */
    public function create(?int $by, string $context, string $name, string $command, string $cwd, array $secrets, bool $autostart, string $restart, int $ports = 0): Daemon|string {
        $refused = self::refusal($name, $command, $cwd, $secrets, $restart);
        if ($refused !== null) {
            return $refused;
        }
        $limits = ($this->limits)();
        if (count($this->daemons->list($context)) >= $limits['perContext']) {
            return sprintf(t('daemon.too_many_context'), $limits['perContext']);
        }
        if (count($this->daemons->list(null)) >= $limits['total']) {
            return sprintf(t('daemon.too_many'), $limits['total']);
        }
        if ($ports < 0 || $ports > Daemon::PORTS_MAX) {
            return sprintf(t('daemon.bad_ports'), Daemon::PORTS_MAX);
        }
        $given = $this->freePorts($ports, []);
        if ($given === null) {
            return t('daemon.no_port');
        }
        $daemon = $this->daemons->create($context, $name, $command, $cwd, $secrets, $autostart, $restart, $by, $given);
        if ($daemon === null) {
            return sprintf(t('daemon.exists'), $name);
        }
        return $this->start($daemon);
    }

    /**
     * A new command, folder, secrets or rules; a running daemon starts again with them.
     *
     * @param array<string, string> $secrets
     */
    public function update(Daemon $daemon, string $command, string $cwd, array $secrets, bool $autostart, string $restart, ?int $ports = null): Daemon|string {
        $refused = self::refusal($daemon->name, $command, $cwd, $secrets, $restart);
        if ($refused !== null) {
            return $refused;
        }
        $given = $daemon->ports;
        if ($ports !== null) {
            if ($ports < 0 || $ports > Daemon::PORTS_MAX) {
                return sprintf(t('daemon.bad_ports'), Daemon::PORTS_MAX);
            }
            // the ports it has stay its own; more are added, fewer drop the last ones
            $more = $this->freePorts(max(0, $ports - count($given)), $given);
            if ($more === null) {
                return t('daemon.no_port');
            }
            $given = array_slice([...$given, ...$more], 0, $ports);
        }
        $this->daemons->update($daemon->id, $command, $cwd, $secrets, $autostart, $restart, $given);
        $fresh = $this->daemons->find($daemon->id) ?? $daemon;
        return $fresh->state === Daemon::RUNNING ? $this->restart($fresh) : $fresh;
    }

    /** Starts a daemon now, as asked; its failures start from zero. */
    public function start(Daemon $daemon): Daemon|string {
        $this->daemons->setWanted($daemon->id, Daemon::WANT_RUNNING);
        unset($this->retryAt[$daemon->id]);
        $this->daemons->setState($daemon->id, $daemon->state, 0, $daemon->lastExit, $daemon->startedAt, '');
        $failure = $this->launch($this->daemons->find($daemon->id) ?? $daemon);
        return $failure ?? ($this->daemons->find($daemon->id) ?? $daemon);
    }

    /** Stops a daemon and keeps it stopped until asked. */
    public function stop(Daemon $daemon): Daemon {
        $this->daemons->setWanted($daemon->id, Daemon::WANT_STOPPED);
        unset($this->retryAt[$daemon->id]);
        $holder = ($this->holderOf)($daemon->context);
        $limits = ($this->limitsOf)($daemon->context);
        if ($holder !== null && $limits !== null) {
            try {
                $this->sandbox->daemonStop($holder, $limits, $daemon->name, new NullCancellation());
            } catch (Throwable $e) {
                $this->logger->warning('Daemon not stopped', ['daemon' => $daemon->id, 'error' => $e::class]);
            }
        }
        $this->daemons->setState($daemon->id, Daemon::STOPPED, $daemon->failures, $daemon->lastExit, null, '');
        return $this->daemons->find($daemon->id) ?? $daemon;
    }

    public function restart(Daemon $daemon): Daemon|string {
        $this->stop($daemon);
        return $this->start($this->daemons->find($daemon->id) ?? $daemon);
    }

    public function remove(Daemon $daemon): void {
        $this->stop($daemon);
        $this->daemons->delete($daemon->id);
    }

    public function log(Daemon $daemon, int $bytes): string {
        $holder = ($this->holderOf)($daemon->context);
        $limits = ($this->limitsOf)($daemon->context);
        if ($holder === null || $limits === null) {
            return '';
        }
        try {
            return $this->sandbox->daemonLog($holder, $limits, $daemon->name, $bytes, new NullCancellation());
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * One pass: the records against what the sandbox runs. A daemon that ended counts a failure and waits for its
     * next start; one the sandbox no longer knows starts again at once; one wanted stopped is stopped.
     */
    public function tick(): void {
        $records = $this->daemons->list(null);
        if ($records === []) {
            return;
        }
        $now = $this->now();
        $seen = [];
        foreach ($records as $daemon) {
            $holder = ($this->holderOf)($daemon->context);
            $limits = ($this->limitsOf)($daemon->context);
            if ($holder === null || $limits === null) {
                continue;
            }
            try {
                $seen[$holder] ??= self::byName($this->sandbox->daemonList($holder, $limits, new NullCancellation()));
            } catch (Throwable $e) {
                $this->logger->warning('Daemons of the sandbox not read', ['error' => $e::class]);
                return;
            }
            $this->reconcile($daemon, $seen[$holder][$daemon->name] ?? null, $now);
        }
    }

    /** @param array{holder: int, name: string, pid: int, running: bool, exit_code: ?int, started: int, port_state: string}|null $there */
    private function reconcile(Daemon $daemon, ?array $there, int $now): void {
        if ($daemon->wanted === Daemon::WANT_STOPPED) {
            if ($there !== null && $there['running']) {
                $this->stop($daemon);
            }
            return;
        }
        if ($there !== null && $there['running'] && $there['port_state'] === 'foreign') {
            // spec: brief/agent-loop.md#сеть-служб — someone else listens on the port of the daemon: the sandbox closed it
            $this->stop($daemon);
            $note = sprintf(t('daemon.port_foreign'), implode(', ', $daemon->ports));
            $this->daemons->setState($daemon->id, Daemon::FAILED, $daemon->failures + 1, null, null, $note);
            try {
                ($this->tell)($daemon, sprintf(t('daemon.port_foreign_told'), $daemon->name, $daemon->context, implode(', ', $daemon->ports)));
            } catch (Throwable) {
                // the state is kept
            }
            return;
        }
        if ($there !== null && $there['running']) {
            if ($daemon->state !== Daemon::RUNNING || ($daemon->failures > 0 && $daemon->startedAt !== null && $now - $daemon->startedAt->getTimestamp() >= self::HEALTHY_SECONDS)) {
                $this->daemons->setState($daemon->id, Daemon::RUNNING, $daemon->startedAt !== null && $now - $daemon->startedAt->getTimestamp() >= self::HEALTHY_SECONDS ? 0 : $daemon->failures, $daemon->lastExit, $daemon->startedAt ?? new DateTimeImmutable('@' . $there['started']), '');
            }
            return;
        }
        if ($daemon->state === Daemon::FAILED || $daemon->state === Daemon::STOPPED && $there === null && !$daemon->autostart) {
            return;
        }
        if ($daemon->state === Daemon::WAITING) {
            if ($now >= ($this->retryAt[$daemon->id] ?? 0)) {
                $this->launch($daemon);
            }
            return;
        }
        if ($there === null) {
            // the sandbox lost it (a restart): not a failure of the daemon
            if ($daemon->autostart || $daemon->state === Daemon::RUNNING) {
                $this->logger->info('Daemon started again after the sandbox lost it', ['daemon' => $daemon->id]);
                $this->launch($daemon);
            }
            return;
        }
        $this->ended($daemon, $there['exit_code'], $now);
    }

    /** The process ended: by the rule it starts again after a pause, stays stopped, or fails for good. */
    private function ended(Daemon $daemon, ?int $code, int $now): void {
        $failures = $daemon->failures + 1;
        $limit = ($this->limits)()['failures'];
        if ($daemon->restart === 'never' || ($daemon->restart === 'on-failure' && $code === 0)) {
            $this->daemons->setWanted($daemon->id, Daemon::WANT_STOPPED);
            $this->daemons->setState($daemon->id, Daemon::STOPPED, $daemon->failures, $code, null, sprintf(t('daemon.ended'), $code ?? -1));
            return;
        }
        if ($failures >= $limit) {
            $note = sprintf(t('daemon.failed'), $failures, $code ?? -1);
            $this->daemons->setState($daemon->id, Daemon::FAILED, $failures, $code, null, $note);
            $this->logger->warning('Daemon stopped after its failures', ['daemon' => $daemon->id, 'failures' => $failures]);
            try {
                ($this->tell)($daemon, sprintf(t('daemon.failed_told'), $daemon->name, $daemon->context, $failures, $code ?? -1));
            } catch (Throwable) {
                // the message is a courtesy; the state is kept
            }
            return;
        }
        $pause = min(self::PAUSE_MAX, self::PAUSE_FIRST * (2 ** ($failures - 1)));
        $this->retryAt[$daemon->id] = $now + $pause;
        $this->daemons->setState($daemon->id, Daemon::WAITING, $failures, $code, null, sprintf(t('daemon.waiting'), $code ?? -1, $pause));
    }

    /** Starts the process; the reason when it did not start. */
    private function launch(Daemon $daemon): ?string {
        $holder = ($this->holderOf)($daemon->context);
        $limits = ($this->limitsOf)($daemon->context);
        if ($holder === null || $limits === null) {
            return t('daemon.no_folder');
        }
        $env = ['MERCURIUS_DAEMON' => $daemon->name];
        foreach ($daemon->secrets as $variable => $name) {
            $value = ($this->secretOf)($name, $daemon->context);
            if ($value === null || $value === '') {
                $note = sprintf(t('daemon.no_secret'), $name);
                $this->daemons->setState($daemon->id, Daemon::FAILED, $daemon->failures, $daemon->lastExit, null, $note);
                return $note;
            }
            $env[$variable] = $value;
        }
        $settings = ($this->limits)();
        try {
            $this->sandbox->daemonStart($holder, $limits, $daemon->name, $daemon->command, $daemon->cwd, $env, $settings['logBytes'], $settings['memoryBytes'], $daemon->ports, new NullCancellation());
        } catch (Throwable $e) {
            $note = sprintf(t('daemon.not_started'), mb_substr($e->getMessage(), 0, 200));
            $this->daemons->setState($daemon->id, Daemon::FAILED, $daemon->failures, $daemon->lastExit, null, $note);
            return $note;
        }
        unset($this->retryAt[$daemon->id]);
        $this->checked[$daemon->id] = $this->filesMatch($daemon, $holder, $limits);
        $this->daemons->setState($daemon->id, Daemon::RUNNING, $daemon->failures, $daemon->lastExit, new DateTimeImmutable('@' . $this->now()), '');
        $this->logger->info('Daemon started', ['daemon' => $daemon->id, 'context' => $daemon->context]);
        return null;
    }

    private function filesMatch(Daemon $daemon, int $holder, SandboxLimits $limits): bool {
        $path = \OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool::scriptOf(['command' => $daemon->command, 'cwd' => $daemon->cwd]);
        if ($this->folders === null || $path === null) {
            return false;
        }
        try {
            $folder = $this->folders->locate($holder, $limits, $path, 'daemon', new NullCancellation());
            return $folder !== null && $this->folders->callHolds(['folder' => $folder], $holder, $limits, new NullCancellation());
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<string, string> $secrets */
    public static function refusal(string $name, string $command, string $cwd, array $secrets, string $restart): ?string {
        if (preg_match(Daemon::NAME, $name) !== 1) {
            return t('daemon.bad_name');
        }
        if (trim($command) === '' || mb_strlen($command) > Daemon::COMMAND_MAX || str_contains($command, "\0")) {
            return t('daemon.bad_command');
        }
        if ($cwd !== '.' && (str_contains($cwd, '..') || str_starts_with($cwd, '/') || preg_match('/[\x00-\x1f]/', $cwd) === 1)) {
            return t('daemon.bad_cwd');
        }
        if (!in_array($restart, Daemon::RESTART, true)) {
            return t('daemon.bad_restart');
        }
        foreach ($secrets as $variable => $name) {
            if (preg_match(self::VARIABLE, $variable) !== 1 || str_starts_with($variable, 'MERCURIUS_') || $name === '' || strlen($name) > 64) {
                return t('daemon.bad_secrets');
            }
            if (\OpenCCK\Sandbox\CommandRunner::isLoaderVariable($variable)) {
                return sprintf(t('sandbox.streams.bad_env'), $variable);
            }
        }
        return count($secrets) > 16 ? t('daemon.bad_secrets') : null;
    }

    /**
     * @param list<array{holder: int, name: string, pid: int, running: bool, exit_code: ?int, started: int, port_state: string}> $list
     * @return array<string, array{holder: int, name: string, pid: int, running: bool, exit_code: ?int, started: int, port_state: string}>
     */
    private static function byName(array $list): array {
        $found = [];
        foreach ($list as $row) {
            $found[$row['name']] = $row;
        }
        return $found;
    }

    /**
     * Ports of the range no daemon has; null — not so many free.
     *
     * @param list<int> $taken ports to leave out as well
     * @return list<int>|null
     */
    private function freePorts(int $count, array $taken): ?array {
        if ($count === 0) {
            return [];
        }
        $used = array_fill_keys($taken, true);
        foreach ($this->daemons->list(null) as $d) {
            foreach ($d->ports as $port) {
                $used[$port] = true;
            }
        }
        $found = [];
        for ($port = self::PORT_FIRST; $port <= self::PORT_LAST && count($found) < $count; $port++) {
            if (!isset($used[$port])) {
                $found[] = $port;
            }
        }
        return count($found) === $count ? $found : null;
    }

    private function now(): int {
        return $this->now === null ? time() : ($this->now)();
    }
}
