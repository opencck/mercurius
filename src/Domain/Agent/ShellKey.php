<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * Whose shell folder it is: of one member in one conversation, in one place, in one shell.
 *
 * spec: brief/connections.md#текущий-каталог-оболочки
 */
final class ShellKey {
    public const SANDBOX = 'sandbox';

    public function __construct(
        public readonly int $conversationId,
        public readonly int $memberId,
        public readonly string $target,
        public readonly int $holder,
        public readonly string $shell,
    ) {}

    public static function machine(int $conversationId, int $memberId, int $machineId, int $holder, string $shell): self {
        return new self($conversationId, $memberId, 'machine:' . $machineId, $holder, $shell);
    }
}
