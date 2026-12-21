<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use DateTimeImmutable;
use OpenCCK\Domain\Daemon\Daemon;

/** spec: brief/agent-loop.md#службы-песочницы */
interface DaemonRepository {
    /**
     * A new daemon; null — the context has one of this name.
     *
     * @param array<string, string> $secrets
     * @param list<int> $ports
     */
    public function create(string $context, string $name, string $command, string $cwd, array $secrets, bool $autostart, string $restart, ?int $createdBy, array $ports = []): ?Daemon;

    /**
     * @param array<string, string> $secrets
     * @param list<int> $ports
     */
    public function update(int $id, string $command, string $cwd, array $secrets, bool $autostart, string $restart, array $ports = []): void;

    public function find(int $id): ?Daemon;

    public function byName(string $context, string $name): ?Daemon;

    /** @return list<Daemon> of a context, or every one for null */
    public function list(?string $context): array;

    public function setWanted(int $id, string $wanted): void;

    /** What it does now; failures and the last exit as they are now; the moment it started, if it did. */
    public function setState(int $id, string $state, int $failures, ?int $lastExit, ?DateTimeImmutable $startedAt, string $note): void;

    public function delete(int $id): void;
}
