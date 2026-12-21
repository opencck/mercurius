<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Daemon\Daemon;
use OpenCCK\Domain\Repository\DaemonRepository;

final class InMemoryDaemonRepository implements DaemonRepository {
    /** @var array<int, Daemon> */
    private array $daemons = [];
    private int $next = 1;

    public function create(string $context, string $name, string $command, string $cwd, array $secrets, bool $autostart, string $restart, ?int $createdBy, array $ports = []): ?Daemon {
        if ($this->byName($context, $name) !== null) {
            return null;
        }
        $id = $this->next++;
        return $this->daemons[$id] = new Daemon($id, $context, $name, $command, $cwd, $secrets, $autostart, $restart, Daemon::WANT_RUNNING, Daemon::STOPPED, 0, null, null, '', $createdBy, $ports);
    }

    public function update(int $id, string $command, string $cwd, array $secrets, bool $autostart, string $restart, array $ports = []): void {
        $d = $this->daemons[$id] ?? null;
        if ($d !== null) {
            $this->daemons[$id] = new Daemon($d->id, $d->context, $d->name, $command, $cwd, $secrets, $autostart, $restart, $d->wanted, $d->state, $d->failures, $d->lastExit, $d->startedAt, $d->note, $d->createdBy, $ports);
        }
    }

    public function find(int $id): ?Daemon {
        return $this->daemons[$id] ?? null;
    }

    public function byName(string $context, string $name): ?Daemon {
        foreach ($this->daemons as $d) {
            if ($d->context === $context && $d->name === $name) {
                return $d;
            }
        }
        return null;
    }

    public function list(?string $context): array {
        return array_values(array_filter($this->daemons, static fn(Daemon $d): bool => $context === null || $d->context === $context));
    }

    public function setWanted(int $id, string $wanted): void {
        $d = $this->daemons[$id] ?? null;
        if ($d !== null) {
            $this->daemons[$id] = new Daemon($d->id, $d->context, $d->name, $d->command, $d->cwd, $d->secrets, $d->autostart, $d->restart, $wanted, $d->state, $d->failures, $d->lastExit, $d->startedAt, $d->note, $d->createdBy, $d->ports);
        }
    }

    public function setState(int $id, string $state, int $failures, ?int $lastExit, ?DateTimeImmutable $startedAt, string $note): void {
        $d = $this->daemons[$id] ?? null;
        if ($d !== null) {
            $this->daemons[$id] = new Daemon($d->id, $d->context, $d->name, $d->command, $d->cwd, $d->secrets, $d->autostart, $d->restart, $d->wanted, $state, $failures, $lastExit, $startedAt, $note, $d->createdBy, $d->ports);
        }
    }

    public function delete(int $id): void {
        unset($this->daemons[$id]);
    }
}
