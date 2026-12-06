<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Mercurius\Device\Session;
use Mercurius\Device\Stream;

/**
 * The machines on the line now: one live session per machine. A second connection with the same key is refused while
 * the first lives; a closed session frees its place.
 *
 * spec: brief/connections.md#рукопожатие-и-опознание-устройства — one connection per key
 * ref: references/chisel/server/server_handler.go@5ee6c74:L166-L175 — access is checked again on every use, here the hub
 *      is asked on every call of a tool
 */
final class MachineHub {
    /** @var array<int, Session> */
    private array $sessions = [];
    /** @var array<int, true> devices that are desktop clients, not machines: no machine tool works on them */
    private array $chat = [];
    /** @var \WeakMap<Session, int> the next stream number the server opens, by session: odd ones are the server's */
    private \WeakMap $next;

    public function __construct() {
        /** @var \WeakMap<Session, int> $next */
        $next = new \WeakMap();
        $this->next = $next;
    }

    /**
     * Opens the server's end of a new stream of a session: one counter for files, network and everything else, so two
     * users of a session never take the same number.
     *
     * @throws \OverflowException every stream of the session is taken
     */
    public function openStream(Session $session): Stream {
        $id = isset($this->next[$session]) ? (int) $this->next[$session] : 1;
        $this->next[$session] = $id + 2;
        return $session->openStream($id);
    }

    /** @param bool $chat a desktop client (role "chat"): online, but not a machine */
    public function attach(int $machineId, Session $session, bool $chat = false): bool {
        $current = $this->sessions[$machineId] ?? null;
        if ($current !== null && !$current->isClosed()) {
            return false;
        }
        $this->sessions[$machineId] = $session;
        if ($chat) {
            $this->chat[$machineId] = true;
        } else {
            unset($this->chat[$machineId]);
        }
        return true;
    }

    /** Frees the place, if it is still this session's. */
    public function detach(int $machineId, Session $session): void {
        if (($this->sessions[$machineId] ?? null) === $session) {
            unset($this->sessions[$machineId]);
        }
    }

    public function session(int $machineId): ?Session {
        $s = $this->sessions[$machineId] ?? null;
        return $s !== null && !$s->isClosed() ? $s : null;
    }

    public function online(int $machineId): bool {
        return $this->session($machineId) !== null;
    }

    /** Ends the connection of a machine: revoked, refused or disconnected by a person. */
    public function close(int $machineId): void {
        $s = $this->sessions[$machineId] ?? null;
        unset($this->sessions[$machineId]);
        $s?->close();
    }

    /** @return list<int> every device on the line, machines and desktop clients */
    public function onlineIds(): array {
        return array_keys(array_filter($this->sessions, static fn(Session $s): bool => !$s->isClosed()));
    }

    /** @return list<int> machines on the line: what the machine tools, the doctor and the metrics count */
    public function onlineMachineIds(): array {
        return array_values(array_filter($this->onlineIds(), fn(int $id): bool => !isset($this->chat[$id])));
    }
}
