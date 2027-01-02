<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Mercurius\Device\Session;
use Mercurius\Device\Stream;

/**
 * The machines on the line now: one live session per machine. A second connection with the same key is refused while
 * the first lives; a closed session frees its place. A desktop client or the web app (role "chat") may hold several:
 * the tabs of one browser share a key and would push each other out.
 *
 * spec: brief/connections.md#рукопожатие-и-опознание-устройства — one connection per key
 * spec: brief/connections.md#связь-и-разрывы — the tabs of a chat client
 * spec: brief/connections.md#работа-при-обрывах-связи — a machine lost a moment ago is waited for
 * ref: references/chisel/server/server_handler.go@5ee6c74:L166-L175 — access is checked again on every use, here the hub
 *      is asked on every call of a tool
 */
final class MachineHub {
    /** tabs of one chat client at once */
    public const MAX_TABS = 8;
    /** seconds after a loss during which the machine is expected back */
    public const SOON = 60.0;
    /** seconds the losses are counted for */
    private const LOSSES_FOR = 600.0;
    private const LOSSES_KEPT = 100;
    /** @var array<int, Session> */
    private array $sessions = [];
    /** @var array<int, true> machines whose handshake is not over: they hold the place, nothing may be asked yet */
    private array $settling = [];
    /** @var array<int, list<float>> when the machine was lost, the last ones */
    private array $lost = [];
    /** @var array<int, DeferredFuture<null>> who waits for the machine to come back */
    private array $back = [];
    /** @var \Closure(): float */
    private readonly \Closure $now;
    /** @var array<int, list<Session>> more tabs of a chat client, besides the one in $sessions */
    private array $tabs = [];
    /** @var array<int, true> devices that are desktop clients, not machines: no machine tool works on them */
    private array $chat = [];
    /** @var (\Closure(int): void)|null */
    private ?\Closure $presence = null;
    /** @var \WeakMap<Session, int> the next stream number the server opens, by session: odd ones are the server's */
    private \WeakMap $next;

    /** @param (\Closure(): float)|null $now seconds of a clock that only goes forward */
    public function __construct(?\Closure $now = null) {
        $this->now = $now ?? static fn(): float => (float) hrtime(true) / 1e9;
        /** @var \WeakMap<Session, int> $next */
        $next = new \WeakMap();
        $this->next = $next;
    }

    /**
     * Who is told a machine came on the line or left it. A desktop client is no machine: nobody is told.
     *
     * @param \Closure(int): void $presence
     */
    public function onPresence(\Closure $presence): void {
        $this->presence = $presence;
    }

    private function present(int $machineId): void {
        if ($this->presence !== null && !isset($this->chat[$machineId])) {
            ($this->presence)($machineId);
        }
    }

    /**
     * Opens the server's end of a new stream of a session: one counter for files, network and everything else, so two
     * users of a session never take the same number.
     *
     * @throws \OverflowException every stream of the session is taken
     */
    public function openStream(Session $session, ?int $window = null): Stream {
        $id = isset($this->next[$session]) ? (int) $this->next[$session] : 1;
        $this->next[$session] = $id + 2;
        return $session->openStream($id, $window);
    }

    /** @param bool $chat a desktop client (role "chat"): online, but not a machine */
    public function attach(int $machineId, Session $session, bool $chat = false, bool $ready = true): bool {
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
        if ($current !== null) {
            $this->lose($machineId);
        }
        $this->sessions[$machineId] = $session;
        if ($chat) {
            $this->chat[$machineId] = true;
        } else {
            unset($this->chat[$machineId]);
        }
        if ($ready) {
            $this->ready($machineId);
        } else {
            $this->settling[$machineId] = true;
        }
        return true;
    }

    /** The handshake of the machine is over: who waited for it may ask it. */
    public function ready(int $machineId): void {
        unset($this->settling[$machineId]);
        $this->wake($machineId);
        $this->present($machineId);
    }

    /**
     * The session of a machine, waited for up to $seconds when it was lost a moment ago; null — it is not here and not
     * expected, or did not come in time.
     *
     * @throws CancelledException the cancel of the caller
     */
    public function await(int $machineId, float $seconds, Cancellation $cancellation): ?Session {
        $until = ($this->now)() + $seconds;
        while (true) {
            $session = $this->session($machineId);
            if ($session !== null && !isset($this->settling[$machineId])) {
                return $session;
            }
            $left = $until - ($this->now)();
            if ($left <= 0 || ($session === null && !$this->expected($machineId))) {
                return null;
            }
            /** @var DeferredFuture<null> $back */
            $back = $this->back[$machineId] ?? new DeferredFuture();
            $this->back[$machineId] = $back;
            try {
                $back->getFuture()->await(new CompositeCancellation(new TimeoutCancellation($left), $cancellation));
            } catch (CancelledException) {
                $cancellation->throwIfRequested();
                return null;
            }
        }
    }

    /** Lost a moment ago and not disconnected by a person. */
    private function expected(int $machineId): bool {
        if (isset($this->sessions[$machineId])) {
            return true;
        }
        $last = ($this->lost[$machineId] ?? []);
        return $last !== [] && ($this->now)() - $last[count($last) - 1] < self::SOON;
    }

    /** On the line, or lost a moment ago: a call waits for it. */
    public function reachable(int $machineId): bool {
        return $this->online($machineId) || $this->expected($machineId);
    }

    /** How many times the machine was lost in the last ten minutes. */
    public function losses(int $machineId): int {
        $from = ($this->now)() - self::LOSSES_FOR;
        return count(array_filter($this->lost[$machineId] ?? [], static fn(float $at): bool => $at > $from));
    }

    private function lose(int $machineId): void {
        if (isset($this->chat[$machineId])) {
            return;
        }
        $this->lost[$machineId] = array_slice([...$this->lost[$machineId] ?? [], ($this->now)()], -self::LOSSES_KEPT);
    }

    private function wake(int $machineId): void {
        $back = $this->back[$machineId] ?? null;
        unset($this->back[$machineId]);
        $back?->complete();
    }

    /** Frees the place, if it is still this session's. */
    public function detach(int $machineId, Session $session): void {
        $this->tabs[$machineId] = array_values(array_filter($this->tabs[$machineId] ?? [], static fn(Session $s): bool => $s !== $session && !$s->isClosed()));
        if (($this->sessions[$machineId] ?? null) === $session) {
            // another tab of the client takes the place
            $next = array_shift($this->tabs[$machineId]);
            if ($next === null) {
                unset($this->sessions[$machineId], $this->settling[$machineId]);
                $this->lose($machineId);
                $this->present($machineId);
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
    public function close(int $machineId, string $cause = 'revoked'): void {
        $s = $this->sessions[$machineId] ?? null;
        $tabs = $this->tabs[$machineId] ?? [];
        unset($this->sessions[$machineId], $this->tabs[$machineId], $this->settling[$machineId], $this->lost[$machineId]);
        $this->wake($machineId);
        $s?->close($cause);
        foreach ($tabs as $tab) {
            $tab->close($cause);
        }
        if ($s !== null) {
            $this->present($machineId);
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

    /** @return list<int> machines on the line or expected back: while there is one, the machine tools are offered */
    public function reachableMachineIds(): array {
        $lost = array_filter(array_keys($this->lost), fn(int $id): bool => !isset($this->chat[$id]) && $this->reachable($id));
        return array_values(array_unique([...$this->onlineMachineIds(), ...$lost]));
    }
}
