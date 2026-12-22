<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\DeferredFuture;
use Mercurius\Device\Stream;

/**
 * One live view of a machine: whose it is, what the machine sent last and why it ended.
 *
 * spec: brief/connections.md#живой-экран-и-звук
 */
final class MachineView {
    /** grows with each picture and each piece of sound */
    public int $seq = 0;
    /** @var array{w: int, h: int, jpeg: string}|null the last picture: the ones before it are dropped */
    public ?array $frame = null;
    /** the sound the device did not take yet */
    public string $sound = '';
    /** why it is over; null — it goes on */
    public ?string $ended = null;
    /** what the machine said of the end */
    public string $why = '';
    /** @var DeferredFuture<null>|null an ask of the device that waits */
    public ?DeferredFuture $wait = null;

    /** @param array{member: ?int, run: ?int, server: string, command: string, class: string, exit: ?int, ms: ?int, error: ?string} $record of the journal */
    public function __construct(
        public readonly string $id,
        public readonly int $member,
        public readonly int $device,
        public readonly int $machine,
        public readonly ?int $project,
        public readonly string $kind,
        public readonly Stream $stream,
        public readonly float $started,
        public readonly array $record,
        /** when the device asked last */
        public float $asked,
        /** when the right was checked last */
        public float $checked,
        /** the holder said «yes» to this one start only; else a word for good must stand while it goes on */
        public readonly bool $once = false,
    ) {}

    /** Lets the waiting ask go on. */
    public function wake(): void {
        $wait = $this->wait;
        $this->wait = null;
        if ($wait !== null && !$wait->isComplete()) {
            $wait->complete();
        }
    }

    /** Whether there is something for an ask that has all up to `after`. */
    public function news(int $after): bool {
        return $this->ended !== null || $this->sound !== '' || ($this->frame !== null && $this->seq > $after);
    }
}
