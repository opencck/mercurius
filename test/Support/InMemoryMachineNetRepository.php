<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Machine\DoorCredentials;
use OpenCCK\Domain\Repository\MachineNetRepository;

final class InMemoryMachineNetRepository implements MachineNetRepository {
    /** @var array<string, array{machine: int, context: string, host: string, port: int}> */
    public array $directions = [];
    /** @var array<int, DoorCredentials> */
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

    public function addKey(string $hash, int $memberId, string $context, int $machineId, string $kind, ?string $host, ?int $port, string $label, ?int $ttlSeconds): int {
        $id = count($this->keys) + 1;
        $this->keys[$id] = new DoorCredentials($id, $hash, $memberId, $context, $machineId, $kind, $host, $port, $label, $ttlSeconds === null ? null : $this->time() + $ttlSeconds, false);
        return $id;
    }

    public function key(int $id): ?DoorCredentials {
        return $this->keys[$id] ?? null;
    }

    public function revokeKey(int $id): bool {
        $k = $this->keys[$id] ?? null;
        if ($k === null || $k->revoked) {
            return false;
        }
        $this->keys[$id] = new DoorCredentials($k->id, $k->hash, $k->memberId, $k->context, $k->machineId, $k->kind, $k->host, $k->port, $k->label, $k->expiresAt, true);
        return true;
    }

    public function setLabel(int $id, string $label): void {
        $k = $this->keys[$id] ?? null;
        if ($k !== null) {
            $this->keys[$id] = new DoorCredentials($k->id, $k->hash, $k->memberId, $k->context, $k->machineId, $k->kind, $k->host, $k->port, $label, $k->expiresAt, $k->revoked);
        }
    }

    public function keysOf(int $memberId, ?string $kind = null): array {
        return array_values(array_filter($this->keys, fn(DoorCredentials $k): bool => $k->memberId === $memberId && ($kind === null || $k->kind === $kind) && $k->live($this->time())));
    }

    public function keysTo(int $machineId): array {
        return array_values(array_filter($this->keys, fn(DoorCredentials $k): bool => $k->machineId === $machineId && $k->live($this->time())));
    }

    private function time(): int {
        return $this->now ?? time();
    }
}
