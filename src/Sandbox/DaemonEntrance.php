<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use Amp\DeferredFuture;
use Amp\Socket\ResourceSocket;
use Amp\Socket\ServerSocket;
use Amp\TimeoutCancellation;
use Throwable;

use function Amp\async;
use function Amp\Socket\listen;

/**
 * The entrance of daemons: each running daemon has a Unix socket of its own, and the executor answers on it only a
 * process of that daemon — it asks the kernel who connected (SO_PEERCRED) and checks that the process belongs to the
 * daemon's session. No token lies in the environment of the daemon: any command of its context could read it. The
 * executor passes each call to the application, which polls for them, and returns the answer.
 *
 * spec: brief/agent-loop.md#точка-входа-служб
 */
final class DaemonEntrance {
    public const DIR = '/run/mercurius-daemons';
    private const SO_PEERCRED = 17;
    private const LINE_MAX = 300_000;
    private const ANSWER_SECONDS = 120.0;
    private const QUEUE_MAX = 256;

    /** @var array<string, ServerSocket> listening sockets by daemon */
    private array $servers = [];
    /** @var array<string, array{id: string, holder: int, name: string, method: string, params: array<string, mixed>, answer: DeferredFuture<array<string, mixed>>, taken: bool}> */
    private array $calls = [];
    /** @var list<DeferredFuture<mixed>> pollers waiting for a call */
    private array $waiting = [];

    /** @param \Closure(int, string): ?int $rootOf the pid of the root process of a running daemon */
    public function __construct(
        private readonly \Closure $rootOf,
        private readonly string $proc = '/proc',
    ) {}

    /** Opens the socket of a daemon; its path goes into the environment of the daemon. */
    public function open(int $holder, string $name): string {
        $key = $holder . ':' . $name;
        $path = self::DIR . '/' . ($holder < 0 ? 'n' . -$holder : (string) $holder) . '-' . $name . '.sock';
        $this->close($holder, $name);
        if (!is_dir(self::DIR)) {
            @mkdir(self::DIR, 0711, true);
        }
        @chmod(self::DIR, 0711);
        if (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
        $server = listen('unix://' . $path);
        // the kernel's answer about the peer is the check; the file is open to all users of the sandbox
        @chmod($path, 0666);
        $this->servers[$key] = $server;
        async(function () use ($server, $holder, $name): void {
            while (($client = $server->accept()) !== null) {
                async(fn() => $this->serve($client, $holder, $name))->ignore();
            }
        })->ignore();
        return $path;
    }

    public function close(int $holder, string $name): void {
        $key = $holder . ':' . $name;
        if (isset($this->servers[$key])) {
            $address = $this->servers[$key]->getAddress()->toString();
            $this->servers[$key]->close();
            unset($this->servers[$key]);
            $file = preg_replace('~^unix://~', '', $address) ?? '';
            if ($file !== '' && str_starts_with($file, self::DIR . '/')) {
                @unlink($file);
            }
        }
    }

    /**
     * The calls not taken yet, waiting up to $wait seconds for one.
     *
     * @return list<array{id: string, holder: int, name: string, method: string, params: array<string, mixed>}>
     */
    public function take(float $wait): array {
        $found = $this->untaken();
        if ($found === [] && $wait > 0) {
            $deferred = new DeferredFuture();
            $this->waiting[] = $deferred;
            try {
                $deferred->getFuture()->await(new TimeoutCancellation($wait));
            } catch (Throwable) {
                // nothing came in time
            }
            $found = $this->untaken();
        }
        return $found;
    }

    /** @param array<string, mixed> $answer */
    public function answer(string $id, array $answer): bool {
        $call = $this->calls[$id] ?? null;
        if ($call === null) {
            return false;
        }
        unset($this->calls[$id]);
        $call['answer']->complete($answer);
        return true;
    }

    /**
     * Whether a process belongs to the daemon whose root process is given: a descendant of it, or of its session —
     * setsid makes the root (or its child, when it had to fork) the leader of a new session, and a process that left
     * the tree by a double fork keeps that session.
     */
    public function belongs(int $pid, int $root): bool {
        $seen = 0;
        for ($at = $pid; $at > 1 && $seen < 64; $seen++) {
            if ($at === $root) {
                return true;
            }
            $stat = $this->stat($at);
            if ($stat === null) {
                return false;
            }
            if ($stat['sid'] === $root || ($stat['sid'] > 1 && ($this->stat($stat['sid'])['ppid'] ?? null) === $root)) {
                return true;
            }
            $at = $stat['ppid'];
        }
        return false;
    }

    private function serve(ResourceSocket $client, int $holder, string $name): void {
        try {
            $pid = self::peer($client);
            $root = ($this->rootOf)($holder, $name);
            if ($pid === null || $root === null || !$this->belongs($pid, $root)) {
                $client->write(json_encode(['ok' => false, 'error' => 'not this daemon'], JSON_THROW_ON_ERROR) . "\n");
                return;
            }
            $buffer = '';
            while (($chunk = $client->read()) !== null) {
                $buffer .= $chunk;
                if (strlen($buffer) > self::LINE_MAX) {
                    $client->write(json_encode(['ok' => false, 'error' => 'too long'], JSON_THROW_ON_ERROR) . "\n");
                    return;
                }
                while (($end = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $end);
                    $buffer = substr($buffer, $end + 1);
                    $client->write(json_encode($this->call($holder, $name, $line), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
                }
            }
        } catch (Throwable) {
            // the daemon went away
        } finally {
            $client->close();
        }
    }

    /** @return array<string, mixed> */
    private function call(int $holder, string $name, string $line): array {
        /** @var mixed $request */
        $request = json_decode($line, true);
        /** @var mixed $given */
        $given = is_array($request) ? ($request['method'] ?? null) : null;
        $method = is_string($given) ? $given : null;
        /** @var mixed $params */
        $params = is_array($request) ? ($request['params'] ?? []) : null;
        if ($method === null || preg_match('/^[a-z_]{1,32}$/D', $method) !== 1 || !is_array($params)) {
            return ['ok' => false, 'error' => 'a line is {"method": "...", "params": {...}}'];
        }
        if (count($this->calls) >= self::QUEUE_MAX) {
            return ['ok' => false, 'error' => 'too many calls'];
        }
        $id = bin2hex(random_bytes(12));
        /** @var DeferredFuture<array<string, mixed>> $answer */
        $answer = new DeferredFuture();
        /** @var array<string, mixed> $params */
        $this->calls[$id] = ['id' => $id, 'holder' => $holder, 'name' => $name, 'method' => $method, 'params' => $params, 'answer' => $answer, 'taken' => false];
        foreach ($this->waiting as $deferred) {
            if (!$deferred->isComplete()) {
                $deferred->complete();
            }
        }
        $this->waiting = [];
        try {
            return $answer->getFuture()->await(new TimeoutCancellation(self::ANSWER_SECONDS));
        } catch (Throwable) {
            unset($this->calls[$id]);
            return ['ok' => false, 'error' => 'the application did not answer'];
        }
    }

    /** @return list<array{id: string, holder: int, name: string, method: string, params: array<string, mixed>}> */
    private function untaken(): array {
        $found = [];
        foreach ($this->calls as $id => $call) {
            if (!$call['taken']) {
                $this->calls[$id]['taken'] = true;
                $found[] = ['id' => $call['id'], 'holder' => $call['holder'], 'name' => $call['name'], 'method' => $call['method'], 'params' => $call['params']];
            }
        }
        return $found;
    }

    /** The pid of the process at the other end, as the kernel tells it. */
    private static function peer(ResourceSocket $client): ?int {
        $resource = $client->getResource();
        if (!is_resource($resource)) {
            return null;
        }
        $socket = socket_import_stream($resource);
        if ($socket === false) {
            return null;
        }
        // SO_PEERCRED fills struct ucred; PHP reads an int of it: the pid, its first field
        $pid = @socket_get_option($socket, SOL_SOCKET, self::SO_PEERCRED);
        return is_int($pid) && $pid > 1 ? $pid : null;
    }

    /** @return array{ppid: int, sid: int}|null */
    private function stat(int $pid): ?array {
        $stat = @file_get_contents($this->proc . '/' . $pid . '/stat');
        if ($stat === false) {
            return null;
        }
        $rest = substr($stat, (int) strrpos($stat, ')') + 2);
        $fields = explode(' ', $rest);
        // state ppid pgrp session
        return isset($fields[1], $fields[3]) ? ['ppid' => (int) $fields[1], 'sid' => (int) $fields[3]] : null;
    }
}
