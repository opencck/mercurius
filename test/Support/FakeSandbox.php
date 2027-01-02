<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\Cancellation;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxEnv;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\Domain\Agent\SandboxLimits;

/**
 * Files in memory per member; commands answer with $outcome. $failure makes every call fail.
 */
final class FakeSandbox implements Sandbox, SandboxEnv, \OpenCCK\App\Agent\Sandbox\SandboxUsage, \OpenCCK\App\Agent\Sandbox\SandboxMemory, \OpenCCK\App\Agent\Sandbox\StreamsFiles, \OpenCCK\App\Agent\Sandbox\LooksInSandbox, \OpenCCK\App\Agent\Sandbox\ForwardsPorts, \OpenCCK\App\Agent\Sandbox\RunsDaemons, \OpenCCK\App\Agent\Sandbox\KeepsCommands {
    /** @var array<string, string> the environment of the last command that had one */
    public array $env = [];
    /** @var array<int, array<string, string>> */
    public array $files = [];
    /** @var list<string> */
    public array $calls = [];
    public ?CommandOutcome $outcome = null;
    /** @var list<CommandOutcome> answers of the next commands in turn, before $outcome */
    public array $outcomes = [];
    public ?string $failure = null;
    /** every call fails as when nothing answers at the address of the sandbox */
    public bool $unreachable = false;

    public function exec(int $memberId, SandboxLimits $limits, string $callId, string $command, string $cwd, int $timeoutSeconds, Cancellation $cancellation): CommandOutcome {
        $this->record(sprintf('exec %d %s @%s t%d', $memberId, $command, $cwd, $timeoutSeconds));
        return array_shift($this->outcomes) ?? $this->outcome ?? new CommandOutcome(0, 'ok', '', false, false, 1);
    }

    /** @var array<string, \OpenCCK\App\Agent\Sandbox\CommandState> what the executor knows of its commands by key */
    public array $kept = [];
    /** the next kept commands go to the background at their term */
    public bool $detaches = false;
    public int $since = 0;

    public function execKept(int $holder, SandboxLimits $limits, string $callId, string $key, string $command, string $cwd, int $timeoutSeconds, array $env, bool $detach, int $lifeSeconds, Cancellation $cancellation): CommandOutcome {
        $this->record(sprintf('kept %d %s t%d d%d l%d', $holder, $command, $timeoutSeconds, $detach ? 1 : 0, $lifeSeconds));
        if ($this->detaches && $detach) {
            $this->kept[$key] = new \OpenCCK\App\Agent\Sandbox\CommandState('running', $this->since, stdout: 'begun', durationMs: 5000);
            return new CommandOutcome(0, 'begun', '', false, false, 5000, true);
        }
        return array_shift($this->outcomes) ?? $this->outcome ?? new CommandOutcome(0, 'ok', '', false, false, 1);
    }

    /** A kept command ends, as the executor would tell it. */
    public function finish(string $key, int $code = 0, string $stdout = 'over', string $reason = 'exited'): void {
        $this->kept[$key] = new \OpenCCK\App\Agent\Sandbox\CommandState('ended', $this->since, $reason, $code, $stdout, durationMs: 60_000);
    }

    public function commandState(int $holder, SandboxLimits $limits, string $key, int $wait, int $bytes, bool $adopt, Cancellation $cancellation): \OpenCCK\App\Agent\Sandbox\CommandState {
        $this->record('state ' . $key);
        return $this->kept[$key] ?? new \OpenCCK\App\Agent\Sandbox\CommandState('unknown', $this->since);
    }

    public function commandsEnded(int $wait, Cancellation $cancellation): array {
        $ended = [];
        foreach ($this->kept as $key => $state) {
            if ($state->state === 'ended') {
                $ended[] = ['holder' => 1, 'key' => $key];
            }
        }
        if ($ended === []) {
            \Amp\delay(0.01, cancellation: $cancellation);
        }
        return $ended;
    }

    public function commandStop(int $holder, SandboxLimits $limits, string $key, Cancellation $cancellation): bool {
        $this->record('stop ' . $key);
        if (($this->kept[$key]->state ?? '') !== 'running') {
            return false;
        }
        $this->finish($key, 143, 'begun', 'stopped');
        return true;
    }

    public function commandForget(int $holder, SandboxLimits $limits, string $key, Cancellation $cancellation): void {
        unset($this->kept[$key]);
    }

    public function execEnv(int $memberId, SandboxLimits $limits, string $callId, string $command, string $cwd, int $timeoutSeconds, array $env, Cancellation $cancellation): CommandOutcome {
        $this->env = $env;
        return $this->exec($memberId, $limits, $callId, $command, $cwd, $timeoutSeconds, $cancellation);
    }

    public function put(int $memberId, SandboxLimits $limits, string $path, string $bytes, Cancellation $cancellation): void {
        $this->record(sprintf('put %d %s %d', $memberId, $path, strlen($bytes)));
        $this->files[$memberId][$path] = $bytes;
    }

    /** @var array<string, array{member: int, name: string, host: string, port: int, ttl: int, door: array{host: string, port: int, login: string, password: string}}> */
    public array $forwards = [];

    public function forwardOpen(int $memberId, SandboxLimits $limits, string $name, string $host, int $port, int $ttlSeconds, array $door, Cancellation $cancellation): array {
        $this->record(sprintf('forward_open %d %s %s:%d', $memberId, $name, $host, $port));
        $id = 'f' . (count($this->forwards) + 1);
        $this->forwards[$id] = ['member' => $memberId, 'name' => $name, 'host' => $host, 'port' => $port, 'ttl' => $ttlSeconds, 'door' => $door];
        return ['id' => $id, 'socket' => '.machines/' . $name . '.sock'];
    }

    public function forwardClose(int $memberId, SandboxLimits $limits, string $id): bool {
        $this->record(sprintf('forward_close %d %s', $memberId, $id));
        if (($this->forwards[$id]['member'] ?? null) !== $memberId) {
            return false;
        }
        unset($this->forwards[$id]);
        return true;
    }

    public function fetchTo(int $memberId, SandboxLimits $limits, string $path, int $maxBytes, string $localFile, Cancellation $cancellation): int {
        $bytes = $this->fetch($memberId, $limits, $path, $maxBytes, $cancellation);
        file_put_contents($localFile, $bytes);
        return strlen($bytes);
    }

    public function putFrom(int $memberId, SandboxLimits $limits, string $path, string $localFile, Cancellation $cancellation): void {
        $bytes = (string) file_get_contents($localFile);
        $this->record(sprintf('putfrom %d %s %d', $memberId, $path, strlen($bytes)));
        $this->files[$memberId][$path] = $bytes;
    }

    /** @var list<array{int, string, string}> holder, command and folder of every look */
    public array $looks = [];
    /** @var list<array{exitCode: int, out: string, cut: bool, timedOut: bool}> answers of the next looks in turn */
    public array $seen = [];

    public function look(int $holder, SandboxLimits $limits, string $command, string $cwd, int $timeoutSeconds, int $maxBytes, Cancellation $cancellation): array {
        $this->record(sprintf('look %d', $holder));
        $this->looks[] = [$holder, $command, $cwd];
        return array_shift($this->seen) ?? ['exitCode' => 0, 'out' => '', 'cut' => false, 'timedOut' => false];
    }

    public function open(int $holder, SandboxLimits $limits, string $path, int $maxBytes, Cancellation $cancellation): array {
        $bytes = $this->fetch($holder, $limits, $path, $maxBytes, $cancellation);
        return [new \Amp\ByteStream\ReadableBuffer($bytes), strlen($bytes)];
    }

    public function fetch(int $memberId, SandboxLimits $limits, string $path, int $maxBytes, Cancellation $cancellation): string {
        $this->record(sprintf('fetch %d %s', $memberId, $path));
        $content = $this->files[$memberId][$path] ?? throw new SandboxFailure('Не удалось прочитать ' . $path . ': нет файла');
        return strlen($content) > $maxBytes ? throw new SandboxFailure('Не удалось прочитать ' . $path . ': больше ' . $maxBytes . ' байт') : $content;
    }

    public function read(int $memberId, SandboxLimits $limits, string $path, int $startLine, int $maxLines, Cancellation $cancellation): array {
        $this->record(sprintf('read %d %s %d %d', $memberId, $path, $startLine, $maxLines));
        if (!isset($this->files[$memberId][$path])) {
            throw new SandboxFailure('Не удалось прочитать ' . $path . ': нет файла');
        }
        $lines = explode("\n", rtrim($this->files[$memberId][$path], "\n"));
        $startLine = $startLine >= 1 ? $startLine : max(1, count($lines) + $startLine + 1);
        $slice = array_slice($lines, $startLine - 1, $maxLines);
        return ['text' => $slice === [] ? '' : implode("\n", $slice) . "\n", 'totalLines' => count($lines), 'startLine' => $startLine];
    }

    public function write(int $memberId, SandboxLimits $limits, string $path, string $content, Cancellation $cancellation): void {
        $this->record(sprintf('write %d %s', $memberId, $path));
        $this->files[$memberId][$path] = $content;
    }

    public function replace(int $memberId, SandboxLimits $limits, string $path, string $old, string $new, Cancellation $cancellation): void {
        $this->record(sprintf('replace %d %s', $memberId, $path));
        $this->files[$memberId][$path] = str_replace($old, $new, $this->files[$memberId][$path] ?? '');
    }

    public function edit(int $memberId, SandboxLimits $limits, string $path, array $edits, Cancellation $cancellation): array {
        $this->record(sprintf('edit %d %s', $memberId, $path));
        try {
            $done = \OpenCCK\TextEdit\TextEdit::apply($this->files[$memberId][$path] ?? throw new SandboxFailure('no file'), $edits);
        } catch (\OpenCCK\TextEdit\EditFailure $e) {
            throw new SandboxFailure(\OpenCCK\TextEdit\EditWords::failure($e, $path));
        }
        $this->files[$memberId][$path] = $done->text;
        return ['spots' => $done->spots, 'changed' => $done->changed];
    }

    public function list(int $memberId, SandboxLimits $limits, string $path, int $depth, Cancellation $cancellation): array {
        $this->record(sprintf('list %d %s %d', $memberId, $path, $depth));
        // as the executor: a depth out of its range is refused (src/Sandbox/ExecutorServer.php, operation list)
        if ($depth < 1 || $depth > \OpenCCK\Sandbox\Files::DEPTH_MAX) {
            throw new SandboxFailure(sprintf('depth %d is out of 1-%d', $depth, \OpenCCK\Sandbox\Files::DEPTH_MAX));
        }
        // paths relative to the listed directory, as the executor's find -printf %P gives them
        $prefix = trim($path, '/') === '.' || trim($path, '/') === '' ? '' : trim($path, '/') . '/';
        $entries = [];
        foreach ($this->files[$memberId] ?? [] as $name => $content) {
            if ($prefix !== '' && !str_starts_with($name, $prefix)) {
                continue;
            }
            $parts = explode('/', substr($name, strlen($prefix)));
            if (count($parts) <= $depth) {
                $entries[] = ['path' => implode('/', $parts), 'type' => 'file', 'size' => strlen($content)];
            } else {
                // what lies deeper shows as its folder at the edge of the depth
                $folder = implode('/', array_slice($parts, 0, $depth));
                $entries['/' . $folder] = ['path' => $folder, 'type' => 'dir', 'size' => 0];
            }
        }
        if ($prefix !== '' && $entries === []) {
            throw new SandboxFailure('Не удалось прочитать каталог ' . $path);
        }
        return array_values($entries);
    }

    private function record(string $call): void {
        $this->calls[] = $call;
        if ($this->unreachable) {
            throw new SandboxFailure('the sandbox is away', SandboxFailure::UNREACHABLE);
        }
        if ($this->failure !== null) {
            throw new SandboxFailure($this->failure);
        }
    }

    /** @var array{used: int, limit: ?int}|null */
    public ?array $memory = null;

    public function memory(int $holder, SandboxLimits $limits, Cancellation $cancellation): ?array {
        return $this->memory;
    }

    public function usage(int $memberId, SandboxLimits $limits, Cancellation $cancellation): int {
        return max(0, array_sum(array_map('strlen', $this->files[$memberId] ?? [])));
    }

    /** @var array<string, array{holder: int, name: string, pid: int, running: bool, exit_code: ?int, started: int, command: string, env: array<string, string>}> what the sandbox runs */
    public array $daemons = [];
    private int $pids = 100;

    /** @var array<string, string> the state of the port of each daemon as the sandbox would tell it */
    public array $portStates = [];

    public function daemonStart(int $holder, SandboxLimits $limits, string $name, string $command, string $cwd, array $env, int $logBytes, int $memoryBytes, array $ports, Cancellation $cancellation): int {
        $this->record(sprintf('daemon_start %d %s %s @%s', $holder, $name, $command, $cwd));
        if ($this->failure !== null) {
            throw new SandboxFailure($this->failure);
        }
        $pid = ++$this->pids;
        $this->daemons[$holder . ':' . $name] = ['holder' => $holder, 'name' => $name, 'pid' => $pid, 'running' => true, 'exit_code' => null, 'started' => time(), 'command' => $command, 'env' => $env + ($ports === [] ? [] : ['MERCURIUS_DAEMON_PORT' => (string) $ports[0], 'MERCURIUS_DAEMON_PORTS' => implode(',', $ports)])];
        return $pid;
    }

    public function daemonStop(int $holder, SandboxLimits $limits, string $name, Cancellation $cancellation): bool {
        $this->record(sprintf('daemon_stop %d %s', $holder, $name));
        $was = isset($this->daemons[$holder . ':' . $name]) && $this->daemons[$holder . ':' . $name]['running'];
        unset($this->daemons[$holder . ':' . $name]);
        return $was;
    }

    public function daemonList(?int $holder, SandboxLimits $limits, Cancellation $cancellation): array {
        $found = [];
        foreach ($this->daemons as $d) {
            if ($holder === null || $d['holder'] === $holder) {
                $found[] = ['holder' => $d['holder'], 'name' => $d['name'], 'pid' => $d['pid'], 'running' => $d['running'], 'exit_code' => $d['exit_code'], 'started' => $d['started'], 'port_state' => $this->portStates[$d['holder'] . ':' . $d['name']] ?? 'none'];
            }
        }
        return $found;
    }

    /** @var list<array{id: string, holder: int, name: string, method: string, params: array<string, mixed>}> */
    public array $daemonCallsWaiting = [];
    /** @var array<string, array<string, mixed>> */
    public array $daemonAnswers = [];

    public function daemonCalls(int $wait, Cancellation $cancellation): array {
        $calls = $this->daemonCallsWaiting;
        $this->daemonCallsWaiting = [];
        return $calls;
    }

    public function daemonAnswer(string $call, array $answer, Cancellation $cancellation): void {
        $this->daemonAnswers[$call] = $answer;
    }

    public function daemonLog(int $holder, SandboxLimits $limits, string $name, int $bytes, Cancellation $cancellation): string {
        return $this->files[$holder]['.mercurius/daemons/' . $name . '.log'] ?? '';
    }

    /** The daemon ended by itself, as the sandbox would see it. */
    public function daemonExits(int $holder, string $name, int $code): void {
        if (isset($this->daemons[$holder . ':' . $name])) {
            $this->daemons[$holder . ':' . $name]['running'] = false;
            $this->daemons[$holder . ':' . $name]['exit_code'] = $code;
        }
    }
}
