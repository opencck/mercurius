<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

/**
 * What a run is told of one machine: its line with its skills and MCP entries. Nothing that changes by itself is in
 * it: no count of losses, no state of MCP.
 *
 * spec: brief/agent-loop.md#объявления-изменений
 */
final class MachineLine {
    public function __construct(public readonly int $id, public readonly string $name, public readonly string $text) {}

    public function print(): string {
        return substr(hash('sha256', $this->text), 0, 16);
    }
}
