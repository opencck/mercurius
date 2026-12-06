<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

final class InMemoryMachineRepository implements MachineRepository {
    /** @var array<int, Machine> */
    private array $machines = [];
    /** @var array<string, array{principalId: int, projectId: ?int, chatId: string, threadId: ?string, expires: int, used: bool, role: string, fingerprint: ?string, source: string}> */
    private array $codes = [];
    private int $next = 0;

    public function add(int $principalId, ?int $projectId, string $name, string $role, string $fingerprint, string $publicKey, array $info, string $status, string $chatId, ?string $threadId): Machine {
        foreach ($this->machines as $m) {
            if ($m->fingerprint === $fingerprint) {
                throw new \RuntimeException('fingerprint taken');
            }
        }
        $id = ++$this->next;
        return $this->machines[$id] = new Machine($id, $principalId, $projectId, $name, $role, $fingerprint, $publicKey, $info, [], $status, $chatId, $threadId, '', null);
    }

    public function byFingerprint(string $fingerprint): ?Machine {
        foreach ($this->machines as $m) {
            if ($m->fingerprint === $fingerprint) {
                return $m;
            }
        }
        return null;
    }

    public function byId(int $id): ?Machine {
        return $this->machines[$id] ?? null;
    }

    public function inContext(int $principalId, ?int $projectId): array {
        return array_values(array_filter($this->machines, static fn(Machine $m): bool => $m->status !== Machine::REVOKED && $m->role === Machine::ROLE_MACHINE && ($projectId === null ? $m->principalId === $principalId && $m->projectId === null : $m->projectId === $projectId)));
    }

    public function live(): array {
        return array_values(array_filter($this->machines, static fn(Machine $m): bool => $m->status !== Machine::REVOKED));
    }

    /**
     * @param array{name?: string, status?: string, client?: string, info?: array{os: string, arch: string, host: string, user: string}, capabilities?: list<string>, lastSeenAt?: int} $c
     */
    private function with(Machine $m, array $c): Machine {
        return new Machine($m->id, $m->principalId, $m->projectId, $c['name'] ?? $m->name, $m->role, $m->fingerprint, $m->publicKey, $c['info'] ?? $m->info, $c['capabilities'] ?? $m->capabilities, $c['status'] ?? $m->status, $m->chatId, $m->threadId, $c['client'] ?? $m->client, $c['lastSeenAt'] ?? $m->lastSeenAt);
    }

    public function setStatus(int $id, string $status, ?int $by = null): bool {
        $m = $this->machines[$id] ?? null;
        $allowed = $m !== null && (($m->status === Machine::PENDING && in_array($status, [Machine::ACTIVE, Machine::REVOKED], true)) || ($m->status === Machine::ACTIVE && $status === Machine::REVOKED));
        if (!$allowed) {
            return false;
        }
        $this->machines[$id] = $this->with($m, ['status' => $status]);
        return true;
    }

    public function rename(int $id, string $name): bool {
        $m = $this->machines[$id] ?? null;
        if ($m === null) {
            return false;
        }
        $this->machines[$id] = $this->with($m, ['name' => $name]);
        return true;
    }

    public function seen(int $id, string $client, array $info, array $capabilities): void {
        $m = $this->machines[$id] ?? null;
        if ($m === null) {
            return;
        }
        $this->machines[$id] = $this->with($m, ['client' => $client, 'info' => $info, 'capabilities' => $capabilities, 'lastSeenAt' => time()]);
    }

    public function pendingOf(int $principalId): int {
        return count(array_filter($this->machines, static fn(Machine $m): bool => $m->principalId === $principalId && $m->status === Machine::PENDING));
    }

    public function addCode(string $hash, int $principalId, ?int $projectId, string $chatId, ?string $threadId, int $ttlSeconds, string $role = Machine::ROLE_MACHINE, ?string $fingerprint = null, string $source = 'server'): void {
        $this->codes[$hash] = ['principalId' => $principalId, 'projectId' => $projectId, 'chatId' => $chatId, 'threadId' => $threadId, 'expires' => time() + $ttlSeconds, 'used' => false, 'role' => $role, 'fingerprint' => $fingerprint, 'source' => $source];
    }

    public function peekCode(string $hash, string $role = Machine::ROLE_MACHINE, ?string $fingerprint = null): ?int {
        $c = $this->codes[$hash] ?? null;
        if ($c === null || $c['used'] || $c['expires'] <= time() || $c['role'] !== $role || ($c['fingerprint'] !== null && $c['fingerprint'] !== $fingerprint)) {
            return null;
        }
        return $c['principalId'];
    }

    public function spendCode(string $hash, string $role = Machine::ROLE_MACHINE, ?string $fingerprint = null): ?array {
        $c = $this->codes[$hash] ?? null;
        if ($c === null || $c['used'] || $c['expires'] <= time() || $c['role'] !== $role || ($c['fingerprint'] !== null && $c['fingerprint'] !== $fingerprint)) {
            return null;
        }
        $this->codes[$hash]['used'] = true;
        return ['principalId' => $c['principalId'], 'projectId' => $c['projectId'], 'chatId' => $c['chatId'], 'threadId' => $c['threadId']];
    }

    public function dropCodes(int $principalId, string $role, string $source): void {
        $this->codes = array_filter($this->codes, static fn(array $c): bool => !($c['principalId'] === $principalId && $c['role'] === $role && $c['source'] === $source && !$c['used']));
    }

    public function liveCodesOf(int $principalId, string $role = Machine::ROLE_MACHINE): int {
        $now = time();
        return count(array_filter($this->codes, static fn(array $c): bool => $c['principalId'] === $principalId && $c['role'] === $role && !$c['used'] && $c['expires'] > $now));
    }
}
