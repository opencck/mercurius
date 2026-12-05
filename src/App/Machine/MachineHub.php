<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Mercurius\Device\Session;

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

    public function attach(int $machineId, Session $session): bool {
        $current = $this->sessions[$machineId] ?? null;
        if ($current !== null && !$current->isClosed()) {
            return false;
        }
        $this->sessions[$machineId] = $session;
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

    /** @return list<int> */
    public function onlineIds(): array {
        return array_keys(array_filter($this->sessions, static fn(Session $s): bool => !$s->isClosed()));
    }
}
