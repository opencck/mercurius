<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Machine\MachineDoorKey;
use OpenCCK\Domain\Repository\MachineNetRepository;

final class InMemoryMachineNetRepository implements MachineNetRepository {
    /** @var array<string, array{machine: int, context: string, host: string, port: int}> */
    public array $directions = [];
    /** @var array<int, MachineDoorKey> */
    public array $keys = [];
    /** what time it is for the keys; null — now */
    public ?int $now = null;

    public function allow(int $machineId, string $context, string $host, int $port, ?int $by): void {
        $this->directions["$machineId|$context|$host|$port"] = ['machine' => $machineId, 'context' => $context, 'host' => $host, 'port' => $port];
    }

    public function deny(int $machineId, string $context, string $host, int $port): bool {
        $k = "$machineId|$context|$host|$port";
        $had = isset($this->directions[$k]);
        unset($this->directions[$k]);
        return $had;
    }

    public function allowed(int $machineId, string $context, string $host, int $port): bool {
        return isset($this->directions["$machineId|$context|$host|$port"]);
    }

    public function directions(int $machineId, string $context): array {
        $out = [];
        foreach ($this->directions as $d) {
            if ($d['machine'] === $machineId && $d['context'] === $context) {
                $out[] = ['host' => $d['host'], 'port' => $d['port']];
            }
        }
        return $out;
    }

    public function addKey(string $hash, int $principalId, string $context, int $machineId, string $kind, ?string $host, ?int $port, string $label, ?int $ttlSeconds): int {
        $id = count($this->keys) + 1;
        $this->keys[$id] = new MachineDoorKey($id, $hash, $principalId, $context, $machineId, $kind, $host, $port, $label, $ttlSeconds === null ? null : $this->time() + $ttlSeconds, false);
        return $id;
    }

    public function key(int $id): ?MachineDoorKey {
        return $this->keys[$id] ?? null;
    }

    public function revokeKey(int $id): bool {
        $k = $this->keys[$id] ?? null;
        if ($k === null || $k->revoked) {
            return false;
        }
        $this->keys[$id] = new MachineDoorKey($k->id, $k->hash, $k->principalId, $k->context, $k->machineId, $k->kind, $k->host, $k->port, $k->label, $k->expiresAt, true);
        return true;
    }

    public function setLabel(int $id, string $label): void {
        $k = $this->keys[$id] ?? null;
        if ($k !== null) {
            $this->keys[$id] = new MachineDoorKey($k->id, $k->hash, $k->principalId, $k->context, $k->machineId, $k->kind, $k->host, $k->port, $label, $k->expiresAt, $k->revoked);
        }
    }

    public function keysOf(int $principalId, ?string $kind = null): array {
        return array_values(array_filter($this->keys, fn(MachineDoorKey $k): bool => $k->principalId === $principalId && ($kind === null || $k->kind === $kind) && $k->live($this->time())));
    }

    public function keysTo(int $machineId): array {
        return array_values(array_filter($this->keys, fn(MachineDoorKey $k): bool => $k->machineId === $machineId && $k->live($this->time())));
    }

    private function time(): int {
        return $this->now ?? time();
    }
}
