<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Daemon;

use DateTimeImmutable;

/**
 * A daemon of a context as it is kept: what runs, whether it should run, what it is doing now.
 *
 * spec: brief/agent-loop.md#службы-песочницы
 */
final class Daemon {
    public const NAME = '/^[a-z0-9][a-z0-9_-]{0,31}$/D';
    public const COMMAND_MAX = 2000;
    /** what the owner asked for */
    public const WANT_RUNNING = 'running';
    public const WANT_STOPPED = 'stopped';
    /** what it is doing: runs, stopped by a person, stopped after its failures, waits before the next start */
    public const RUNNING = 'running';
    public const STOPPED = 'stopped';
    public const FAILED = 'failed';
    public const WAITING = 'waiting';
    public const RESTART = ['always', 'on-failure', 'never'];
    /** ports one daemon may have */
    public const PORTS_MAX = 4;

    /**
     * @param array<string, string> $secrets the variables of the environment and the names of the secrets in them
     */
    public function __construct(
        public readonly int $id,
        public readonly string $context,
        public readonly string $name,
        public readonly string $command,
        public readonly string $cwd,
        public readonly array $secrets,
        public readonly bool $autostart,
        public readonly string $restart,
        public readonly string $wanted,
        public readonly string $state,
        public readonly int $failures,
        public readonly ?int $lastExit,
        public readonly ?DateTimeImmutable $startedAt,
        public readonly string $note,
        public readonly ?int $createdBy,
        /** @var list<int> ports of the loopback open to the user of its context alone; [] — none (a socket) */
        public readonly array $ports = [],
    ) {}
}
