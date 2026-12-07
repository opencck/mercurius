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
 * Files in memory per participant; commands answer with $outcome. $failure makes every call fail.
 */
final class FakeSandbox implements Sandbox, SandboxEnv, \OpenCCK\App\Agent\Sandbox\SandboxUsage, \OpenCCK\App\Agent\Sandbox\StreamsFiles, \OpenCCK\App\Agent\Sandbox\ForwardsPorts {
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

    public function exec(int $principalId, SandboxLimits $limits, string $callId, string $command, string $cwd, int $timeoutSeconds, Cancellation $cancellation): CommandOutcome {
        $this->record(sprintf('exec %d %s @%s t%d', $principalId, $command, $cwd, $timeoutSeconds));
        return array_shift($this->outcomes) ?? $this->outcome ?? new CommandOutcome(0, 'ok', '', false, false, 1);
    }

    public function execEnv(int $principalId, SandboxLimits $limits, string $callId, string $command, string $cwd, int $timeoutSeconds, array $env, Cancellation $cancellation): CommandOutcome {
        $this->env = $env;
        return $this->exec($principalId, $limits, $callId, $command, $cwd, $timeoutSeconds, $cancellation);
    }

    public function put(int $principalId, SandboxLimits $limits, string $path, string $bytes, Cancellation $cancellation): void {
        $this->record(sprintf('put %d %s %d', $principalId, $path, strlen($bytes)));
        $this->files[$principalId][$path] = $bytes;
    }

    /** @var array<string, array{principal: int, name: string, host: string, port: int, ttl: int, door: array{host: string, port: int, login: string, password: string}}> */
    public array $forwards = [];

    public function forwardOpen(int $principalId, SandboxLimits $limits, string $name, string $host, int $port, int $ttlSeconds, array $door, Cancellation $cancellation): array {
        $this->record(sprintf('forward_open %d %s %s:%d', $principalId, $name, $host, $port));
        $id = 'f' . (count($this->forwards) + 1);
        $this->forwards[$id] = ['principal' => $principalId, 'name' => $name, 'host' => $host, 'port' => $port, 'ttl' => $ttlSeconds, 'door' => $door];
        return ['id' => $id, 'socket' => '.machines/' . $name . '.sock'];
    }

    public function forwardClose(int $principalId, SandboxLimits $limits, string $id): bool {
        $this->record(sprintf('forward_close %d %s', $principalId, $id));
        if (($this->forwards[$id]['principal'] ?? null) !== $principalId) {
            return false;
        }
        unset($this->forwards[$id]);
        return true;
    }

    public function fetchTo(int $principalId, SandboxLimits $limits, string $path, int $maxBytes, string $localFile, Cancellation $cancellation): int {
        $bytes = $this->fetch($principalId, $limits, $path, $maxBytes, $cancellation);
        file_put_contents($localFile, $bytes);
        return strlen($bytes);
    }

    public function putFrom(int $principalId, SandboxLimits $limits, string $path, string $localFile, Cancellation $cancellation): void {
        $bytes = (string) file_get_contents($localFile);
        $this->record(sprintf('putfrom %d %s %d', $principalId, $path, strlen($bytes)));
        $this->files[$principalId][$path] = $bytes;
    }

    public function fetch(int $principalId, SandboxLimits $limits, string $path, int $maxBytes, Cancellation $cancellation): string {
        $this->record(sprintf('fetch %d %s', $principalId, $path));
        $content = $this->files[$principalId][$path] ?? throw new SandboxFailure('Не удалось прочитать ' . $path . ': нет файла');
        return strlen($content) > $maxBytes ? throw new SandboxFailure('Не удалось прочитать ' . $path . ': больше ' . $maxBytes . ' байт') : $content;
    }

    public function read(int $principalId, SandboxLimits $limits, string $path, int $startLine, int $maxLines, Cancellation $cancellation): array {
        $this->record(sprintf('read %d %s %d %d', $principalId, $path, $startLine, $maxLines));
        if (!isset($this->files[$principalId][$path])) {
            throw new SandboxFailure('Не удалось прочитать ' . $path . ': нет файла');
        }
        $lines = explode("\n", rtrim($this->files[$principalId][$path], "\n"));
        $slice = array_slice($lines, $startLine - 1, $maxLines);
        return ['text' => $slice === [] ? '' : implode("\n", $slice) . "\n", 'totalLines' => count($lines)];
    }

    public function write(int $principalId, SandboxLimits $limits, string $path, string $content, Cancellation $cancellation): void {
        $this->record(sprintf('write %d %s', $principalId, $path));
        $this->files[$principalId][$path] = $content;
    }

    public function replace(int $principalId, SandboxLimits $limits, string $path, string $old, string $new, Cancellation $cancellation): void {
        $this->record(sprintf('replace %d %s', $principalId, $path));
        $this->files[$principalId][$path] = str_replace($old, $new, $this->files[$principalId][$path] ?? '');
    }

    public function list(int $principalId, SandboxLimits $limits, string $path, int $depth, Cancellation $cancellation): array {
        $this->record(sprintf('list %d %s %d', $principalId, $path, $depth));
        // as the executor: a depth out of 1–3 is refused (src/Sandbox/ExecutorServer.php, operation list)
        if ($depth < 1 || $depth > 3) {
            throw new SandboxFailure(sprintf('depth %d is out of 1-3', $depth));
        }
        // paths relative to the listed directory, as the executor's find -printf %P gives them
        $prefix = trim($path, '/') === '.' || trim($path, '/') === '' ? '' : trim($path, '/') . '/';
        $entries = [];
        foreach ($this->files[$principalId] ?? [] as $name => $content) {
            if ($prefix === '' || str_starts_with($name, $prefix)) {
                $entries[] = ['path' => substr($name, strlen($prefix)), 'type' => 'file', 'size' => strlen($content)];
            }
        }
        if ($prefix !== '' && $entries === []) {
            throw new SandboxFailure('Не удалось прочитать каталог ' . $path);
        }
        return $entries;
    }

    private function record(string $call): void {
        $this->calls[] = $call;
        if ($this->failure !== null) {
            throw new SandboxFailure($this->failure);
        }
    }

    public function usage(int $principalId, SandboxLimits $limits, Cancellation $cancellation): int {
        return max(0, array_sum(array_map('strlen', $this->files[$principalId] ?? [])));
    }
}
