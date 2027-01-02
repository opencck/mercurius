<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\NullCancellation;
use Mercurius\Device\RpcError;
use Mercurius\Device\Session;
use Mercurius\Device\SessionClosed;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\CommandPolicy\CommandClass;
use OpenCCK\CommandPolicy\CommandLimit;
use OpenCCK\CommandPolicy\CmdCommandClassifier;
use OpenCCK\CommandPolicy\PowerShellCommandClassifier;
use OpenCCK\CommandPolicy\SshCommandClassifier;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\CommandAuditRepository;
use OpenCCK\Domain\Repository\MachineRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use OpenCCK\App\Agent\Step\FileChange;

use function Amp\async;
use function Mercurius\I18n\t;

/**
 * One way to run a command on a machine, as ServerConsole is for servers: classify by the shell, journal the start,
 * ask the machine (method exec), journal the end, report masked within a window. A command of the "never" list runs
 * only by its holder's word; a journal that cannot record the start stops the command; the machine's own refusal (its
 * local policy) comes back as a refusal with its reason.
 *
 * spec: brief/connections.md#команды-на-машине
 * ref: references/ssh-mcp/src/tools/pipeline.ts@e04ebf2:L16-L30 — a failure after an allowed start is journalled with
 *      the real decision; as ServerConsole, the start itself is a record
 */
final class MachineConsole {
    public const SHELLS = ['bash', 'cmd', 'powershell'];
    /** bytes kept of each stream: the machine keeps its beginning and end, the console caps what it trusts (Б24) */
    public const OUTPUT_MAX = 32_768;
    private const JOINT = 16;
    public const TIMEOUT_MAX = 600;
    /** files a command changed, taken from one answer */
    private const CHANGES_MAX = 20;
    /** errors of exec, as the client names them */
    public const REFUSED = -32010;
    private const BUSY = -32011;
    private const NO_SHELL = -32012;
    public const CANCELLED = -32013;
    /** refusals of the client that are about the folder a command was to start in (clients/connect, shell.folder) */
    private const BAD_FOLDER = ['the folder does not exist', 'not a folder', 'the folder is outside the folders this machine allows'];
    /** seconds a call waits for a machine lost a moment ago before the command, and for its return after a loss */
    public const COME_BACK = 15;
    public const RETURN_WAIT = 120;

    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly CommandAuditRepository $audit,
        private readonly SshCommandClassifier $bash,
        private readonly CmdCommandClassifier $cmd,
        private readonly PowerShellCommandClassifier $powershell,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Why the command does not fit into its shell on this machine; null — it does. The words name the tools that carry a
     * large text.
     *
     * spec: brief/connections.md#предел-команды
     */
    public static function overlong(Machine $machine, string $shell, string $command): ?string {
        $long = in_array('exec.long', $machine->capabilities, true);
        $max = CommandLimit::of($shell, $long, $machine->info['os'] === 'windows');
        return strlen($command) <= $max ? null : sprintf(t('tool.machine_run.too_long'), strlen($command), $max, $shell) . ($long ? '' : ' ' . t('tool.machine_run.too_long_old'));
    }

    /**
     * The class of a command in its shell. Environment pairs and stdin turn a read into a change: they can make a
     * reader run code (LD_PRELOAD, BASH_ENV; a shell reading its program from stdin) — Б17, Б19.
     *
     * @param array<string, string> $env
     */
    public function classify(string $shell, string $command, array $env = [], ?string $stdin = null, ?string $cwd = null): CommandClass {
        $class = match ($shell) {
            'cmd' => $this->cmd->classify($command),
            'powershell' => $this->powershell->classify($command),
            default => $this->bash->classify($command),
        };
        if ($class->isRead() && ($env !== [] || $stdin !== null)) {
            return new CommandClass(CommandClass::CHANGE, t('machine.console.env_or_stdin'));
        }
        // a read in a place of secrets brings them without naming the place
        if ($class->class !== CommandClass::HARDLINE && $cwd !== null && MachinePaths::secret($cwd)) {
            return new CommandClass(CommandClass::HARDLINE, sprintf(t('machine.console.secret_read'), mb_substr($cwd, 0, 200)));
        }
        // a folder on another machine: even a read there sends the user's credentials
        if ($class->isRead() && $cwd !== null && \OpenCCK\CommandPolicy\WindowsRules::remote($cwd)) {
            return new CommandClass(CommandClass::CHANGE, t('commandpolicy.windows.remote_path'));
        }
        // spec: brief/connections.md#файлы-машины — a command on a secrets place brings the same bytes as machine_file
        //       get: it waits for a card of its own every time, as there (the "never" key is never granted for good),
        //       whatever class its shell gave it — a broad grant of changes does not cover it
        if ($class->class !== CommandClass::HARDLINE && ($secret = self::secretOperand($command)) !== null) {
            return new CommandClass(CommandClass::HARDLINE, sprintf(t('machine.console.secret_read'), $secret));
        }
        return $class;
    }

    /**
     * The first word of a command that names a secrets place. Quotes are dropped before the words are split, so
     * `~/.s''sh` reads as `~/.ssh`; variables of the home folder stay a prefix of the path. A glob is not expanded: a
     * read runs as the user of the machine anyway, the check catches the plain spellings.
     */
    private static function secretOperand(string $command): ?string {
        $bare = str_replace(['"', "'", '`'], '', $command);
        foreach (preg_split('~[\s;|&<>()=,]+~', $bare) ?: [] as $word) {
            if ($word !== '' && (str_contains($word, '/') || str_contains($word, '\\')) && MachinePaths::secret($word)) {
                return mb_substr($word, 0, 200);
            }
        }
        return null;
    }

    /** The version of the policy of a shell: a grant names it, a new version drops the grants. */
    public static function version(string $shell): int {
        return match ($shell) {
            'cmd' => CmdCommandClassifier::VERSION,
            'powershell' => PowerShellCommandClassifier::VERSION,
            default => SshCommandClassifier::VERSION,
        };
    }

    /**
     * @param array{shell: string, command: string, cwd: ?string, env: array<string, string>, stdin: ?string, timeout: int} $request
     * @param bool $approved the holder allowed this very call: only then a "never" command runs
     * @param array{key: string, wait: int}|null $keep the command may go on after $wait seconds, up to its timeout; only for a
     *        client that can (MachineKeptCommands::can)
     */
    public function run(Member $member, ?int $runId, Machine $machine, array $request, Cancellation $cancellation, bool $approved = false, ?array $keep = null): MachineOutcome {
        $long = self::overlong($machine, $request['shell'], $request['command']);
        $class = $this->classify($request['shell'], $request['command'], $request['env'], $request['stdin'], $request['cwd']);
        $record = ['member' => $member->id, 'run' => $runId, 'server' => 'machine:' . $machine->id, 'command' => SecretMasker::mask($request['shell'] . ': ' . $request['command']), 'class' => $class->class, 'exit' => null, 'ms' => null, 'error' => null];
        if ($class->class === CommandClass::HARDLINE && !$approved) {
            $this->journal(['event' => 'refused', 'error' => $class->reason] + $record);
            return new MachineOutcome(false, sprintf(t('server.server_console.eta_komanda_zapreschena_vsegda'), $class->reason));
        }
        if ($long !== null) {
            $this->journal(['event' => 'refused', 'error' => 'too long'] + $record);
            return new MachineOutcome(false, $long);
        }
        $session = $this->hub->await($machine->id, self::COME_BACK, $cancellation);
        $fresh = $this->machines->byId($machine->id);
        if ($session === null || $fresh === null || $fresh->type !== Machine::TYPE_MACHINE || $fresh->status !== Machine::ACTIVE) {
            return new MachineOutcome(false, sprintf(t('machine.console.not_online'), $machine->name, $machine->id));
        }
        try {
            $this->audit->append(['event' => 'start'] + $record);
        } catch (Throwable $e) {
            $this->logger->error('Command journal is down; the command did not run', ['machine' => $machine->id, 'error' => $e::class]);
            return new MachineOutcome(false, t('server.server_console.zhurnal_komand_nedostupen_komanda_ne'));
        }
        $timeout = max(1, min($keep === null ? self::TIMEOUT_MAX : \OpenCCK\App\Agent\Sandbox\BackgroundCommands::LIFE_MAX, $request['timeout']));
        $params = ['shell' => $request['shell'], 'command' => $request['command'], 'timeout' => $timeout, 'output' => self::OUTPUT_MAX];
        if ($request['cwd'] !== null) {
            $params['cwd'] = $request['cwd'];
        }
        if ($request['env'] !== []) {
            $params['env'] = $request['env'];
        }
        if ($request['stdin'] !== null) {
            $params['stdin'] = $request['stdin'];
        }
        // spec: brief/client-app.md#подробности-шага — the files a command changes in its folder; an older client refuses a
        //       field it does not know, so only one that says it can is asked
        if (!$class->isRead() && $request['cwd'] !== null && in_array('changes', $fresh->capabilities, true)) {
            $params['changes'] = true;
        }
        // spec: brief/connections.md#текущий-каталог-оболочки — CMD cannot tell it without changing the code of the command
        if (in_array('exec.folder', $fresh->capabilities, true) && $request['shell'] !== 'cmd') {
            $params['folder'] = true;
        }
        // a client that keeps the results gets a key: the command outlives a lost link
        $key = $keep['key'] ?? (in_array('resume', $fresh->capabilities, true) ? bin2hex(random_bytes(16)) : null);
        try {
            /** @var mixed $answer */
            $answer = $keep !== null
                ? $session->request('exec', ['key' => $keep['key'], 'keep' => true, 'wait' => $keep['wait']] + $params, (float) ($keep['wait'] + 15), $cancellation)
                : ($key === null
                ? $session->request('exec', $params, (float) ($timeout + 15), $cancellation)
                : $this->resumed($session, $machine->id, ['key' => $key] + $params, $key, $timeout, $class->isRead(), $cancellation));
        } catch (RpcError $e) {
            $reason = mb_substr(SecretMasker::mask($e->getMessage()), 0, 300);
            $this->journal(['event' => $e->getCode() === self::REFUSED ? 'refused' : 'failed', 'error' => $reason] + $record);
            return new MachineOutcome(false, match ($e->getCode()) {
                self::REFUSED => sprintf(t('machine.console.refused'), $reason),
                self::BUSY => t('machine.console.busy'),
                self::NO_SHELL => sprintf(t('machine.console.no_shell'), $request['shell']),
                default => sprintf(t('machine.console.failed'), $reason),
            }, noFolder: $e->getCode() === self::REFUSED && array_filter(self::BAD_FOLDER, static fn(string $words): bool => str_contains($reason, $words)) !== []);
        } catch (SessionClosed) {
            if ($keep !== null) {
                // the client holds it: it is asked for by its key when the machine is back
                $this->journal(['event' => 'background', 'error' => 'connection lost'] + $record);
                return new MachineOutcome(true, '', running: true);
            }
            $this->journal(['event' => 'failed', 'error' => 'connection lost'] + $record);
            return new MachineOutcome(false, sprintf(t('machine.console.dropped'), $machine->name));
        } catch (CancelledException $e) {
            if ($key !== null) {
                $this->stop($machine->id, $key);
            }
            $this->journal(['event' => 'failed', 'error' => 'cancelled'] + $record);
            throw $e;
        }
        if ($keep !== null && is_array($answer) && ($answer['running'] ?? null) === true) {
            $this->journal(['event' => 'background'] + $record);
            return new MachineOutcome(true, '', running: true);
        }
        $result = self::result($answer);
        if ($result === null) {
            $this->journal(['event' => 'failed', 'error' => 'bad answer'] + $record);
            return new MachineOutcome(false, t('machine.console.bad_answer'));
        }
        $journalled = $this->journal(['event' => 'done', 'exit' => $result['exit'], 'ms' => $result['ms']] + $record);
        /** @var mixed $folder */
        $folder = is_array($answer) ? ($answer['folder'] ?? null) : null;
        return new MachineOutcome(
            true,
            $this->report($result, $timeout, $journalled),
            self::changed($answer),
            is_string($folder) ? $folder : null,
            is_array($answer) && ($answer['folderOut'] ?? false) === true,
        );
    }

    /**
     * The answer of a command with a key, whatever happens to the link on the way: after a loss the machine is waited
     * for and the result is taken by the key. A command the machine never had is sent again when it is a read, or when
     * the client runs longer than since the first sending — the same program would know the key, so nothing ran. Else
     * whether it ran is unknown, and it is not repeated.
     *
     * spec: brief/connections.md#работа-при-обрывах-связи
     *
     * @param array<string, mixed> $params of exec, with the key
     * @throws SessionClosed the machine did not come back, or nobody knows whether the command ran
     * @throws RpcError
     * @throws CancelledException
     */
    private function resumed(Session $session, int $machineId, array $params, string $key, int $timeout, bool $read, Cancellation $cancellation): mixed {
        $clock = static fn(): float => (float) hrtime(true) / 1e9;
        $sent = $clock();
        $until = $sent + (float) ($timeout + 15 + self::RETURN_WAIT);
        $method = 'exec';
        while (true) {
            $left = max(1.0, $until - $clock());
            /** @var mixed $answer */
            $answer = null;
            try {
                /** @var mixed $answer */
                $answer = $method === 'exec'
                    ? $session->request('exec', $params, min($left, (float) ($timeout + 15)), $cancellation)
                    : $session->request('exec.result', ['key' => $key], $left, $cancellation);
            } catch (SessionClosed $e) {
                $back = $this->hub->await($machineId, max(0.0, min((float) self::RETURN_WAIT, $until - $clock())), $cancellation);
                // disconnected by a person meanwhile: nothing more is asked of it
                if ($back === null || $clock() >= $until || $this->machines->byId($machineId)?->status !== Machine::ACTIVE) {
                    throw $e;
                }
                $session = $back;
                $method = 'exec.result';
                continue;
            }
            if (!is_array($answer) || !array_key_exists('known', $answer)) {
                return $answer;
            }
            /** @var mixed $up */
            $up = $answer['up_ms'] ?? null;
            $never = $answer['known'] === false && ($read || (is_int($up) && (float) $up / 1000.0 > $clock() - $sent));
            if ($method === 'exec' || !$never) {
                throw new SessionClosed('the outcome is unknown');
            }
            $method = 'exec';
        }
    }

    /**
     * Ends a cancelled command on the machine, also when the link is lost now: its $/cancel may not have arrived.
     */
    private function stop(int $machineId, string $key): void {
        async(function () use ($machineId, $key): void {
            for ($try = 0; $try < 3; $try++) {
                $session = $this->hub->await($machineId, (float) self::RETURN_WAIT, new NullCancellation());
                if ($session === null) {
                    return;
                }
                try {
                    $session->request('exec.cancel', ['key' => $key], 30.0);
                    return;
                } catch (SessionClosed) {
                    continue;
                } catch (Throwable $e) {
                    $this->logger->warning('A cancelled command of a machine was not confirmed as ended', ['machine' => $machineId, 'error' => $e::class]);
                    return;
                }
            }
        })->ignore();
    }

    /**
     * The files the machine says the command changed, as far as they are well-formed: the machine is not trusted.
     *
     * @return list<FileChange>
     */
    private static function changed(mixed $answer): array {
        /** @var mixed $list */
        $list = is_array($answer) ? ($answer['changes'] ?? null) : null;
        $out = [];
        if (is_array($list)) {
            /** @var mixed $c */
            foreach (array_slice($list, 0, self::CHANGES_MAX) as $c) {
                /** @var mixed $path */
                $path = is_array($c) ? ($c['path'] ?? null) : null;
                if (!is_array($c) || !is_string($path)) {
                    continue;
                }
                /** @var mixed $before */
                $before = $c['before'] ?? null;
                /** @var mixed $after */
                $after = $c['after'] ?? null;
                $out[] = FileChange::of($path, is_string($before) ? $before : null, is_string($after) ? $after : '', is_string($before) || is_string($after));
            }
        }
        return $out;
    }

    /**
     * The machine keeps the beginning and the end and joins them with a sign: a few bytes over the limit are that sign, and
     * taking them off took the last bytes of the output.
     */
    private static function bounded(string $text): string {
        return strlen($text) <= self::OUTPUT_MAX + self::JOINT ? $text : \OpenCCK\App\Agent\Tool\OutputCut::bytes($text, self::OUTPUT_MAX)?->joined() ?? $text;
    }

    /**
     * The answer of the machine as far as it is well-formed; each stream capped (Б24).
     *
     * @return array{exit: ?int, stdout: string, stderr: string, cut: bool, timedOut: bool, ms: int}|null
     */
    public static function result(mixed $answer): ?array {
        if (!is_array($answer)) {
            return null;
        }
        /** @var mixed $exit */
        $exit = $answer['exit'] ?? null;
        /** @var mixed $stdout */
        $stdout = $answer['stdout'] ?? '';
        /** @var mixed $stderr */
        $stderr = $answer['stderr'] ?? '';
        /** @var mixed $ms */
        $ms = $answer['ms'] ?? 0;
        if (($exit !== null && !is_int($exit)) || !is_string($stdout) || !is_string($stderr) || !is_int($ms)) {
            return null;
        }
        $cut = ($answer['cut'] ?? false) === true || strlen($stdout) > self::OUTPUT_MAX || strlen($stderr) > self::OUTPUT_MAX;
        $stdout = self::bounded($stdout);
        $stderr = self::bounded($stderr);
        return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr, 'cut' => $cut, 'timedOut' => ($answer['timedOut'] ?? false) === true, 'ms' => max(0, $ms)];
    }

    /** @param array{member: ?int, run: ?int, server: string, command: string, class: string, event: string, exit: ?int, ms: ?int, error: ?string} $record */
    private function journal(array $record): bool {
        try {
            $this->audit->append($record);
            return true;
        } catch (Throwable $e) {
            $this->logger->error('Command journal record lost', ['server' => $record['server'], 'event' => $record['event'], 'error' => $e::class]);
            return false;
        }
    }

    /** @param array{exit: ?int, stdout: string, stderr: string, cut: bool, timedOut: bool, ms: int} $r */
    private function report(array $r, int $timeout, bool $journalled): string {
        $parts = [sprintf(
            t('server.server_console.kod_vyhoda_ms'),
            $r['exit'] === null ? t('server.server_console.net') : (string) $r['exit'],
            $r['ms'],
            $r['timedOut'] ? sprintf(t('server.server_console.ostanovlena_po_taymautu_s'), $timeout) : '',
        )];
        foreach (['stdout' => $r['stdout'], 'stderr' => $r['stderr']] as $stream => $text) {
            if ($text !== '') {
                $parts[] = $stream . ":\n" . SecretMasker::mask($text);
            }
        }
        if ($r['cut']) {
            $parts[] = t('machine.console.cut');
        }
        if (!$journalled) {
            $parts[] = t('server.server_console.vnimanie_itog_ne_zapisan_v');
        }
        return implode("\n\n", $parts);
    }
}
