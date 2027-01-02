<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\TimeoutCancellation;
use OpenCCK\Domain\Agent\SandboxLimits;

use function Mercurius\I18n\t;

/**
 * Runs a shell command as the member: prlimit sets the per-command limits (processes of the user, CPU seconds,
 * address space), setpriv drops to the member's uid with no supplementary groups, env -i leaves only a minimal
 * environment, setsid gives the command its own session so a timeout kills everything it started.
 *
 * spec: brief/agent-loop.md#участники-и-лимиты-в-песочнице — commands as the member, limits, clean environment, kill on timeout
 * ref: references/hermes-agent/tools/environments/docker.py@e96221fa:L328-L410 (_BASE_SECURITY_ARGS,
 *      _build_security_args) — least privilege; hermes isolates per container, we isolate per Unix user inside one
 */
final class CommandRunner implements Runner {
    public const PATH = '/usr/local/go/bin:/usr/local/bin:/usr/bin:/bin';

    /** @var array<int, int> running commands per member */
    private array $running = [];

    /**
     * Bytes of the beginning and of the end of each stream: the application keeps the whole answer in a file and shows a part
     * of it, so a window as small as what is shown made the file a part too, with lines numbered past a hole.
     *
     * spec: brief/agent-loop.md#файлы-результатов
     */
    private const OUTPUT_WINDOW = 1_000_000;

    public function __construct(
        private readonly Workspace $workspace,
        private readonly Users $users,
        private readonly FileStore $files,
        private readonly Proc $proc = new Proc(windowBytes: self::OUTPUT_WINDOW),
    ) {}

    public function run(
        int $memberId,
        SandboxLimits $limits,
        string $command,
        string $cwd,
        int $timeoutSeconds,
        ?string $stdin,
        Cancellation $cancellation,
        array $env = [],
    ): CommandResult {
        $live = $this->open($memberId, $limits, $command, $cwd, $stdin, $env);
        try {
            $ended = $live->wait(new CompositeCancellation($cancellation, new TimeoutCancellation($timeoutSeconds)));
            $result = $ended ? $live->end() : $live->end(timedOut: !$cancellation->isRequested(), cancelled: $cancellation->isRequested());
        } finally {
            $this->release($memberId);
        }
        return $result->withOverQuota($this->over($memberId, $limits));
    }

    /**
     * Starts a command of the member and takes one of their places for commands; release() gives it back.
     *
     * @param array<string, string> $env
     * @throws SandboxError
     */
    public function open(int $memberId, SandboxLimits $limits, string $command, string $cwd, ?string $stdin, array $env): LiveProcess {
        self::checkEnv($env);
        $input = self::input($command, $stdin);
        $this->users->ensure($memberId);
        if (($this->running[$memberId] ?? 0) >= $limits->concurrentCommands) {
            throw new SandboxError(sprintf(t('sandbox.command_runner.slishkom_mnogo_odnovremennyh_komand_ne'), $limits->concurrentCommands), 429);
        }
        // The process starts in the home (as root, before the privilege drop); the requested directory is entered
        // by the member's shell, so a symlink into another home is refused by the kernel.
        // With an environment of its own the command gets it from the process, not from `env -i` arguments, which
        // other users could read in /proc.
        $live = $env === []
            ? $this->proc->open($this->argv($memberId, $limits, $cwd), $this->workspace->home($memberId), $input)
            : $this->proc->open($this->streamArgv($memberId, $limits, $cwd), $this->workspace->home($memberId), $input, $this->baseEnv($memberId) + $env, array_values($env));
        $this->running[$memberId] = ($this->running[$memberId] ?? 0) + 1;
        return $live;
    }

    public function release(int $memberId): void {
        $this->running[$memberId] = max(0, ($this->running[$memberId] ?? 0) - 1);
    }

    /** Whether the folder of the member has outgrown its limit. */
    public function over(int $memberId, SandboxLimits $limits): bool {
        // the area of the owners has no quota of its own: its files lie in the members' folders and in the root
        return $memberId !== Workspace::AGENT_OWNERS && $this->files->usage($memberId) > $limits->diskBytes;
    }

    /** Names and values the executor accepts: no loader or shell variables, short values, at most a few. */
    public const ENV_MAX = 8;
    /** What the loader and the C library read, besides the family LD_*. */
    private const LOADER = ['GLIBC_TUNABLES', 'GCONV_PATH', 'GETCONF_DIR', 'LOCPATH', 'NLSPATH'];

    /**
     * A variable the loader or the C library reads in every program. The environment is given to the whole wrapper, and
     * its first programs (prlimit, setpriv) still run as root: with LD_DEBUG_OUTPUT they write a file as root. What
     * interpreters read (NODE_OPTIONS, PYTHONPATH) acts only after the change of the user and is not refused.
     *
     * spec: brief/agent-loop.md#переменные-окружения-процесса
     * ref: references/hermes-agent/hermes_cli/config.py@e96221fa:L98-L126 (_ENV_VAR_NAME_DENYLIST) — the family by its
     *      prefix is taken; the names of interpreters and package managers are not: here the process is isolated
     */
    public static function isLoaderVariable(string $name): bool {
        return str_starts_with($name, 'LD_') || in_array($name, self::LOADER, true);
    }

    /**
     * @param array<string, string> $env
     * @throws SandboxError
     */
    public static function checkEnv(array $env): void {
        if (count($env) > self::ENV_MAX) {
            throw new SandboxError(sprintf(t('sandbox.streams.many_env'), self::ENV_MAX));
        }
        foreach ($env as $name => $value) {
            if (preg_match('~^[A-Z_][A-Z0-9_]{0,63}$~D', $name) !== 1 || in_array($name, ['PATH', 'HOME', 'USER', 'SHELL', 'BASH_ENV', 'ENV', 'IFS', 'GIT_CONFIG_SYSTEM'], true) || self::isLoaderVariable($name)
                || strlen($value) > 8192 || str_contains($value, "\0")) {
                throw new SandboxError(sprintf(t('sandbox.streams.bad_env'), (string) preg_replace('~[^\x20-\x7e]~', '?', substr($name, 0, 64))));
            }
        }
    }

    /** @return array<string, string> the minimal environment every command of the member starts with */
    public function baseEnv(int $memberId): array {
        $git = $this->workspace->gitConfig($memberId);
        return [
            'HOME' => $this->workspace->home($memberId),
            'USER' => $this->workspace->user($memberId),
            'PATH' => self::PATH,
            'LANG' => 'C.UTF-8',
            ...($git === null ? [] : ['GIT_CONFIG_SYSTEM' => $git]),
        ];
    }

    /**
     * The same wrapper for a long-lived process, without `env -i`: its environment is given to the process itself
     * (a token must not show up in the arguments, which other users can read in /proc).
     *
     * @return list<string>
     */
    public function streamArgv(int $memberId, SandboxLimits $limits, string $cwd): array {
        $argv = $this->argv($memberId, $limits, $cwd);
        $env = array_search('env', $argv, true);
        $setsid = array_search('setsid', $argv, true);
        if (!is_int($env) || !is_int($setsid)) {
            return $argv;
        }
        return [...array_slice($argv, 0, $env), ...array_slice($argv, $setsid)];
    }

    /**
     * The wrapper of a daemon: as a long-lived process, without a ceiling of CPU time (a daemon lives for days) and with
     * its own ceiling of memory. The ceiling counts addresses and is a soft one: Node reserves far more addresses than
     * it uses and falls under it, so the wrapper of `node` lifts it and Node has the memory of the sandbox.
     *
     * spec: brief/agent-loop.md#версии-nodejs
     * spec: brief/agent-loop.md#службы-песочницы
     * @return list<string>
     */
    public function daemonArgv(int $memberId, SandboxLimits $limits, string $cwd, int $memoryBytes): array {
        return array_map(static fn(string $part): string => match (true) {
            str_starts_with($part, '--cpu=') => '--cpu=unlimited',
            str_starts_with($part, '--as=') => '--as=' . ($memoryBytes > 0 ? $memoryBytes . ':unlimited' : 'unlimited'),
            default => $part,
        }, $this->streamArgv($memberId, $limits, $cwd));
    }

    /**
     * What the shell of the wrapper reads first: the command up to a NUL, then the stdin of the command itself. The
     * command is not an argument: arguments of every process are seen by other users in /proc.
     *
     * spec: brief/agent-loop.md#исполнитель — the command goes to the shell on stdin
     * @throws SandboxError a command with a NUL in it
     */
    public static function input(string $command, ?string $stdin = null): string {
        if (str_contains($command, "\0")) {
            throw new SandboxError(t('sandbox.command_runner.nul'), 400);
        }
        return $command . "\0" . ($stdin ?? '');
    }

    /**
     * The wrapper: the member's shell reads the command from its stdin (see input()), enters $cwd and runs it.
     *
     * @param string $cwd directory the member's shell enters before the command (umask 077: new files are private)
     * @return list<string>
     */
    public function argv(int $memberId, SandboxLimits $limits, string $cwd): array {
        $uid = (string) $this->workspace->uid($memberId);
        $git = $this->workspace->gitConfig($memberId);
        return [
            'prlimit',
            '--nproc=' . $limits->processes,
            '--cpu=' . $limits->cpuSeconds,
            '--as=' . ($limits->memoryBytes === 0 ? 'unlimited' : $limits->memoryBytes),
            // No single file may outgrow the member's disk limit while a command runs.
            '--fsize=' . $limits->diskBytes,
            '--',
            'setpriv', '--reuid=' . $uid, '--regid=' . $uid, '--clear-groups', '--',
            'env', '-i',
            'HOME=' . $this->workspace->home($memberId),
            'USER=' . $this->workspace->user($memberId),
            'PATH=' . self::PATH,
            'LANG=C.UTF-8',
            ...($git === null ? [] : ['GIT_CONFIG_SYSTEM=' . $git]),
            'setsid', '--wait',
            'bash', '-c', t('sandbox.command_runner.umask_077_cd_1_echo'),
            'mercurius', $cwd,
        ];
    }
}
