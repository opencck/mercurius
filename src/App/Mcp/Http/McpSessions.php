<?php

declare(strict_types=1);

namespace OpenCCK\App\Mcp\Http;

use Closure;
use Mercurius\Peer\Mcp\EventBuffer;
use Mercurius\Peer\Mcp\NetworkTools;
use OpenCCK\App\Peer\AgentListeners;

/**
 * The sessions of the entrance /mcp: the tools of the network of one agent and one key, with the buffer that hears
 * the notifications of that key. A session without requests for half an hour is closed.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 */
final class McpSessions {
    public const IDLE = 1800;
    private const PER_KEY = 10;

    /** @var array<string, array{principal: int, fingerprint: string, tools: NetworkTools, listener: string, seen: int}> */
    private array $sessions = [];

    /**
     * @param Closure(int, string, EventBuffer): NetworkTools $toolsOf the tools of an agent, its key and the buffer of its events
     * @param Closure(): int $now
     */
    public function __construct(
        private readonly Closure $toolsOf,
        private readonly AgentListeners $listeners,
        private readonly Closure $now,
    ) {}

    /** A new session of the agent and key; the oldest of the key goes when it has too many. */
    public function open(int $principal, string $fingerprint): string {
        $this->sweep();
        $mine = array_filter($this->sessions, static fn(array $s): bool => $s['fingerprint'] === $fingerprint);
        uasort($mine, static fn(array $a, array $b): int => $a['seen'] <=> $b['seen']);
        foreach (array_slice(array_keys($mine), 0, max(0, count($mine) - self::PER_KEY + 1)) as $old) {
            $this->close($old);
        }
        $id = bin2hex(random_bytes(16));
        $buffer = new EventBuffer();
        $this->sessions[$id] = [
            'principal' => $principal,
            'fingerprint' => $fingerprint,
            'tools' => ($this->toolsOf)($principal, $fingerprint, $buffer),
            'listener' => $this->listeners->listen($fingerprint, $buffer),
            'seen' => ($this->now)(),
        ];
        return $id;
    }

    /** The tools of a session, only to its own agent and key; a request keeps the session open. */
    public function tools(string $id, int $principal, string $fingerprint): ?NetworkTools {
        $session = $this->sessions[$id] ?? null;
        $now = ($this->now)();
        if ($session === null || $session['principal'] !== $principal || $session['fingerprint'] !== $fingerprint) {
            return null;
        }
        if ($session['seen'] <= $now - self::IDLE) {
            $this->close($id);
            return null;
        }
        $this->sessions[$id]['seen'] = $now;
        return $session['tools'];
    }

    public function close(string $id): void {
        $session = $this->sessions[$id] ?? null;
        if ($session !== null) {
            $this->listeners->forget($session['listener']);
            unset($this->sessions[$id]);
        }
    }

    /** Closes the sessions idle for half an hour; how many. */
    public function sweep(): int {
        $limit = ($this->now)() - self::IDLE;
        $closed = 0;
        foreach ($this->sessions as $id => $session) {
            if ($session['seen'] <= $limit) {
                $this->close($id);
                $closed++;
            }
        }
        return $closed;
    }
}
