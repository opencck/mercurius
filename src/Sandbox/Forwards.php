<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use OpenCCK\Domain\Agent\SandboxLimits;

use function Mercurius\I18n\t;

/**
 * Forwards of machine ports: each is a relay process of the participant (their uid, the wrapper of commands) that
 * listens on a Unix socket in their own folder and takes every connection through the machine door. Root creates
 * nothing in the participant's folder: the relay does, as the participant (Б31). The credentials go to the relay on
 * stdin, never into its arguments or environment. A forward lives until its time is up, it is closed, or the relay
 * ends.
 *
 * spec: brief/connections.md#сеть-через-машину
 */
final class Forwards {
    public const PER_PRINCIPAL = 4;
    public const TOTAL = 64;
    public const TTL_MAX = 480 * 60;
    private const RELAY = '/app/bootstrap/forward-relay.php';

    /** @var array<string, array{session: StreamSession, until: float, name: string}> */
    private array $open = [];

    public function __construct(
        private readonly CommandRunner $runner,
        private readonly Users $users,
        private readonly Workspace $workspace,
    ) {}

    /**
     * @param array{host: string, port: int, login: string, password: string} $door
     * @return array{id: string, socket: string}
     * @throws SandboxError
     */
    public function open(int $principalId, SandboxLimits $limits, string $name, string $host, int $port, int $ttl, array $door): array {
        $this->reap();
        if (preg_match('~^[a-z0-9][a-z0-9._-]{0,63}$~', $name) !== 1 || preg_match('~^[a-z0-9.:-]{1,253}$~', $host) !== 1 || $port < 1 || $port > 65535
            || preg_match('~^[a-z0-9.-]{1,253}$~', $door['host']) !== 1 || $door['port'] < 1 || $door['port'] > 65535) {
            throw new SandboxError(t('sandbox.forwards.bad'), 400);
        }
        $own = array_filter($this->open, static fn(array $f): bool => $f['session']->principalId === $principalId);
        if (count($own) >= self::PER_PRINCIPAL || count($this->open) >= self::TOTAL) {
            throw new SandboxError(sprintf(t('sandbox.forwards.too_many'), self::PER_PRINCIPAL), 429);
        }
        foreach ($own as $f) {
            if ($f['name'] === $name) {
                throw new SandboxError(t('sandbox.forwards.taken'), 409);
            }
        }
        $ttl = max(60, min(self::TTL_MAX, $ttl));
        $this->users->ensure($principalId);
        $id = bin2hex(random_bytes(16));
        $command = sprintf('exec php %s %s %s %d %d', self::RELAY, escapeshellarg($name), escapeshellarg($host), $port, $ttl);
        $secret = json_encode(['host' => $door['host'], 'port' => $door['port'], 'login' => $door['login'], 'password' => $door['password']], JSON_THROW_ON_ERROR) . "\n";
        // a relay is quiet: a little CPU over hours of carrying bytes and its own memory; the count of processes is the
        // participant's own (it counts every process of their uid)
        $relayLimits = new SandboxLimits($limits->diskBytes, $limits->processes, 3600, 256 << 20, 1);
        $session = new StreamSession(
            $id,
            $principalId,
            $this->runner->streamArgv($principalId, $relayLimits, $this->workspace->home($principalId)),
            $this->workspace->home($principalId),
            $this->runner->baseEnv($principalId),
            65_536,
            prelude: CommandRunner::input($command, $secret),
        );
        // the relay says it listens, or ends with the reason: a forward that did not start is not reported as open
        $said = '';
        $deadline = microtime(true) + 5.0;
        while (!str_contains($said, 'listening') && microtime(true) < $deadline) {
            $got = $session->receive(4096, 1.0);
            $said .= $got['stdout'];
            if ($got['exited']) {
                $session->stop();
                throw new SandboxError(sprintf(t('sandbox.forwards.failed'), mb_substr(trim($got['stderr']), 0, 300)), 409);
            }
        }
        if (!str_contains($said, 'listening')) {
            $session->stop();
            throw new SandboxError(sprintf(t('sandbox.forwards.failed'), 'no answer'), 409);
        }
        $this->open[$id] = ['session' => $session, 'until' => microtime(true) + (float) $ttl, 'name' => $name];
        return ['id' => $id, 'socket' => '.machines/' . $name . '.sock'];
    }

    public function close(int $principalId, string $id): bool {
        $f = $this->open[$id] ?? null;
        if ($f === null || $f['session']->principalId !== $principalId) {
            return false;
        }
        $f['session']->stop();
        unset($this->open[$id]);
        return true;
    }

    /** @return list<array{id: string, name: string, until: int, running: bool}> */
    public function of(int $principalId): array {
        $out = [];
        foreach ($this->open as $id => $f) {
            if ($f['session']->principalId === $principalId) {
                $out[] = ['id' => $id, 'name' => $f['name'], 'until' => (int) $f['until'], 'running' => $f['session']->running()];
            }
        }
        return $out;
    }

    /** Stops forwards whose time is up or whose relay ended. */
    public function reap(): int {
        $now = microtime(true);
        $n = 0;
        foreach ($this->open as $id => $f) {
            if ($f['until'] <= $now || !$f['session']->running()) {
                $f['session']->stop();
                unset($this->open[$id]);
                ++$n;
            }
        }
        return $n;
    }

    public function stopAll(): void {
        foreach ($this->open as $f) {
            $f['session']->stop();
        }
        $this->open = [];
    }
}
