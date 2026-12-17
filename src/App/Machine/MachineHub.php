<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Mercurius\Device\Session;
use Mercurius\Device\Stream;

/**
 * The machines on the line now: one live session per machine. A second connection with the same key is refused while
 * the first lives; a closed session frees its place. A desktop client or the web app (role "chat") may hold several:
 * the tabs of one browser share a key and would push each other out.
 *
 * spec: brief/connections.md#рукопожатие-и-опознание-устройства — one connection per key
 * spec: brief/connections.md#связь-и-разрывы — the tabs of a chat client
 * ref: references/chisel/server/server_handler.go@5ee6c74:L166-L175 — access is checked again on every use, here the hub
 *      is asked on every call of a tool
 */
final class MachineHub {
    /** tabs of one chat client at once */
    public const MAX_TABS = 8;
    /** @var array<int, Session> */
    private array $sessions = [];
    /** @var array<int, list<Session>> more tabs of a chat client, besides the one in $sessions */
    private array $tabs = [];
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
            if (!$chat || !isset($this->chat[$machineId])) {
                return false;
            }
            $tabs = array_values(array_filter($this->tabs[$machineId] ?? [], static fn(Session $s): bool => !$s->isClosed()));
            if (count($tabs) + 1 >= self::MAX_TABS) {
                return false;
            }
            $tabs[] = $session;
            $this->tabs[$machineId] = $tabs;
            return true;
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
        $this->tabs[$machineId] = array_values(array_filter($this->tabs[$machineId] ?? [], static fn(Session $s): bool => $s !== $session && !$s->isClosed()));
        if (($this->sessions[$machineId] ?? null) === $session) {
            // another tab of the client takes the place
            $next = array_shift($this->tabs[$machineId]);
            if ($next === null) {
                unset($this->sessions[$machineId]);
            } else {
                $this->sessions[$machineId] = $next;
            }
        }
        if ($this->tabs[$machineId] === []) {
            unset($this->tabs[$machineId]);
        }
    }

    public function session(int $machineId): ?Session {
        $s = $this->sessions[$machineId] ?? null;
        if ($s !== null && !$s->isClosed()) {
            return $s;
        }
        foreach ($this->tabs[$machineId] ?? [] as $tab) {
            if (!$tab->isClosed()) {
                return $tab;
            }
        }
        return null;
    }

    public function online(int $machineId): bool {
        return $this->session($machineId) !== null;
    }

    /** Ends the connection of a machine: revoked, refused or disconnected by a person. */
    public function close(int $machineId): void {
        $s = $this->sessions[$machineId] ?? null;
        $tabs = $this->tabs[$machineId] ?? [];
        unset($this->sessions[$machineId], $this->tabs[$machineId]);
        $s?->close();
        foreach ($tabs as $tab) {
            $tab->close();
        }
    }

    /** @return list<int> every device on the line, machines and desktop clients */
    public function onlineIds(): array {
        return array_values(array_filter(array_unique([...array_keys($this->sessions), ...array_keys($this->tabs)]), fn(int $id): bool => $this->session($id) !== null));
    }

    /** @return list<int> machines on the line: what the machine tools, the doctor and the metrics count */
    public function onlineMachineIds(): array {
        return array_values(array_filter($this->onlineIds(), fn(int $id): bool => !isset($this->chat[$id])));
    }
}
