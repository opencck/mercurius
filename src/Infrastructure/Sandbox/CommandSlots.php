<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Sandbox;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;

use function Mercurius\I18n\t;

/**
 * The places for commands of one folder at once: a command above their number waits for one, in the order of coming, and is
 * refused only when the wait is over or too many wait already. It waits here, before the executor: the executor takes a few
 * connections from one address, and a command waiting inside it would hold one of them. The executor keeps its own hard
 * limit.
 *
 * spec: brief/agent-loop.md#очередь-команд
 * ref: references/hermes-agent/agent/tool_executor.py@e96221fa:L138, L248-L255 (_max_workers_for_tool_batch) — calls above the
 *      number of workers wait, none is refused; here the queue is of a folder, not of a batch, and the wait is bounded: the
 *      sandbox is shared
 */
final class CommandSlots {
    public const WAIT = 30;
    private const PER_HOLDER = 16;
    private const TOTAL = 64;

    /** @var array<int, int> commands that hold a place, by the holder of the folder */
    private array $taken = [];
    /** @var array<int, array<int, DeferredFuture<null>>> those who wait, the oldest first */
    private array $waiting = [];
    private int $next = 1;

    public function __construct(private readonly float $wait = self::WAIT) {}

    /**
     * Takes a place, waiting for one; release() gives it back.
     *
     * @return float seconds waited
     * @throws SandboxFailure no place came free in time, or the queue is full
     * @throws CancelledException the call was cancelled while it waited
     */
    public function acquire(int $holder, int $limit, Cancellation $cancellation): float {
        if (($this->taken[$holder] ?? 0) < $limit && ($this->waiting[$holder] ?? []) === []) {
            $this->taken[$holder] = ($this->taken[$holder] ?? 0) + 1;
            return 0.0;
        }
        if (count($this->waiting[$holder] ?? []) >= self::PER_HOLDER || array_sum(array_map(count(...), $this->waiting)) >= self::TOTAL) {
            throw new SandboxFailure(t('sandbox.command_slots.full'));
        }
        $id = $this->next++;
        /** @var DeferredFuture<null> $place */
        $place = new DeferredFuture();
        $this->waiting[$holder][$id] = $place;
        $started = microtime(true);
        try {
            $place->getFuture()->await(new CompositeCancellation($cancellation, new TimeoutCancellation($this->wait)));
            return microtime(true) - $started;
        } catch (CancelledException $e) {
            if ($place->isComplete()) {
                // the place came in the same moment: it goes to the next one
                $this->release($holder);
            } else {
                unset($this->waiting[$holder][$id]);
            }
            if ($cancellation->isRequested()) {
                throw $e;
            }
            throw new SandboxFailure(sprintf(t('sandbox.command_slots.busy'), (int) ceil($this->wait), $limit));
        }
    }

    /** The place goes to the one who waits longest. */
    public function release(int $holder): void {
        $first = array_key_first($this->waiting[$holder] ?? []);
        if ($first !== null) {
            $place = $this->waiting[$holder][$first];
            unset($this->waiting[$holder][$first]);
            $place->complete();
            return;
        }
        $this->taken[$holder] = max(0, ($this->taken[$holder] ?? 0) - 1);
        if ($this->taken[$holder] === 0) {
            unset($this->taken[$holder], $this->waiting[$holder]);
        }
    }
}
