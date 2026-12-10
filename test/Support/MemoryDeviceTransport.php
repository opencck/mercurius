<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\Cancellation;
use Amp\DeferredFuture;
use Mercurius\Device\Transport;

/**
 * One end of a device connection held in memory: the entrance on one side, a fake device in the test on the other.
 */
final class MemoryDeviceTransport implements Transport {
    /** @var list<array{bool, string}> */
    private array $inbox = [];
    /** @var DeferredFuture<null>|null */
    private ?DeferredFuture $waiter = null;
    private ?self $peer = null;
    private bool $closed = false;
    public ?int $code = null;
    public string $reason = '';

    /** @return array{self, self} [entrance side, device side] */
    public static function pair(): array {
        $a = new self();
        $b = new self();
        $a->peer = $b;
        $b->peer = $a;
        return [$a, $b];
    }

    /** a transport whose peer stopped reading: sends wait for ever */
    public bool $stuck = false;

    public function sendText(string $text): void {
        if ($this->stuck) {
            (new DeferredFuture())->getFuture()->await();
        }
        $this->deliver([false, $text]);
    }

    public function sendBinary(string $bytes): void {
        $this->deliver([true, $bytes]);
    }

    /** @param array{bool, string} $m */
    private function deliver(array $m): void {
        if ($this->closed || $this->peer === null) {
            throw new \RuntimeException('closed');
        }
        $this->peer->inbox[] = $m;
        $this->peer->wake();
    }

    private function wake(): void {
        $w = $this->waiter;
        $this->waiter = null;
        $w?->complete();
    }

    public function receive(?Cancellation $cancellation = null): ?array {
        while (true) {
            if ($this->inbox !== []) {
                return array_shift($this->inbox);
            }
            if ($this->closed) {
                return null;
            }
            /** @var DeferredFuture<null> $w */
            $w = new DeferredFuture();
            $this->waiter = $w;
            $w->getFuture()->await($cancellation);
        }
    }

    /** the next text message, for the fake device */
    public function text(): string {
        $m = $this->receive(new \Amp\TimeoutCancellation(2));
        if ($m === null || $m[0]) {
            throw new \RuntimeException('no text message');
        }
        return $m[1];
    }

    public function close(int $code, string $reason): void {
        if ($this->closed) {
            return;
        }
        $this->code = $code;
        $this->reason = $reason;
        $this->closed = true;
        $this->wake();
        if ($this->peer !== null && !$this->peer->closed) {
            $this->peer->closed = true;
            $this->peer->code = $code;
            $this->peer->wake();
        }
    }

    public function isClosed(): bool {
        return $this->closed;
    }
}
