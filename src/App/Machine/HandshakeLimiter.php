<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

/**
 * Handshakes in progress: each costs the server a signature before anyone is known, so their number is capped — in
 * total and per address.
 *
 * spec: brief/connections.md#рукопожатие-и-опознание-устройства — 64 at once, 8 from one address
 */
final class HandshakeLimiter {
    private int $count = 0;
    /** @var array<string, int> */
    private array $byAddress = [];

    public function __construct(private readonly int $total = 64, private readonly int $perAddress = 8) {}

    public function acquire(string $address): bool {
        if ($this->count >= $this->total || ($this->byAddress[$address] ?? 0) >= $this->perAddress) {
            return false;
        }
        $this->count++;
        $this->byAddress[$address] = ($this->byAddress[$address] ?? 0) + 1;
        return true;
    }

    public function release(string $address): void {
        if (!isset($this->byAddress[$address])) {
            return;
        }
        $this->count--;
        if (--$this->byAddress[$address] <= 0) {
            unset($this->byAddress[$address]);
        }
    }
}
