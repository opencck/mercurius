<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

final class InMemoryMachineRepository implements MachineRepository {
    /** @var array<int, Machine> */
    private array $machines = [];
    /** @var array<string, array{memberId: int, projectId: ?int, chatId: string, threadId: ?string, expires: int, used: bool, role: string, fingerprint: ?string, source: string}> */
    private array $codes = [];
    private int $next = 0;
    /** @var array<int, array{raw: array<int, string>, blocked: list<int>}> */
    private array $folders = [];

    public function add(int $memberId, ?int $projectId, string $name, string $type, string $fingerprint, string $publicKey, array $info, string $status, string $chatId, ?string $threadId): Machine {
        foreach ($this->machines as $m) {
            if ($m->fingerprint === $fingerprint) {
                throw new \RuntimeException('fingerprint taken');
            }
        }
        $id = ++$this->next;
        return $this->machines[$id] = new Machine($id, $memberId, $projectId, $name, $type, $fingerprint, $publicKey, $info, [], $status, $chatId, $threadId, '', null);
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

    public function inContext(int $memberId, ?int $projectId): array {
        return array_values(array_filter($this->machines, static fn(Machine $m): bool => $m->status !== Machine::REVOKED && $m->type === Machine::TYPE_MACHINE && ($projectId === null
            ? $m->memberId === $memberId && $m->projectId === null
            : $m->projectId === $projectId || ($m->projectId === null && $m->memberId === $memberId && isset($m->projectFolders[$projectId])))));
    }

    public function remembered(): array {
        return array_values(array_filter($this->machines, static fn(Machine $m): bool => $m->type === Machine::TYPE_MACHINE));
    }

    public function delete(int $id): bool {
        if (($this->machines[$id]->status ?? null) !== Machine::REVOKED) {
            return false;
        }
        unset($this->machines[$id], $this->folders[$id]);
        return true;
    }

    public function blockProject(int $id, int $projectId, bool $block): bool {
        $m = $this->machines[$id] ?? null;
        $f = $this->folders[$id] ?? ['raw' => [], 'blocked' => []];
        if ($m === null || in_array($projectId, $f['blocked'], true) === $block) {
            return false;
        }
        $f['blocked'] = $block ? [...$f['blocked'], $projectId] : array_values(array_diff($f['blocked'], [$projectId]));
        $this->folders[$id] = $f;
        $this->machines[$id] = $this->with($m, ['folders' => [$m->workingFolder, $f['raw']]]);
        return true;
    }

    public function live(): array {
        return array_values(array_filter($this->machines, static fn(Machine $m): bool => $m->status !== Machine::REVOKED));
    }

    /**
     * @param array{name?: string, status?: string, client?: string, info?: array{os: string, arch: string, host: string, user: string}, capabilities?: list<string>, lastSeenAt?: int, folders?: array{?string, array<int, string>}} $c
     */
    private function with(Machine $m, array $c): Machine {
        [$dir, $projects] = $c['folders'] ?? [$m->workingFolder, $this->folders[$m->id]['raw'] ?? $m->projectFolders];
        $blocked = array_values(array_filter($this->folders[$m->id]['blocked'] ?? [], static fn(int $p): bool => isset($projects[$p])));
        $projects = array_diff_key($projects, array_flip($blocked));
        return new Machine($m->id, $m->memberId, $m->projectId, $c['name'] ?? $m->name, $m->type, $m->fingerprint, $m->publicKey, $c['info'] ?? $m->info, $c['capabilities'] ?? $m->capabilities, $c['status'] ?? $m->status, $m->chatId, $m->threadId, $c['client'] ?? $m->client, $c['lastSeenAt'] ?? $m->lastSeenAt, $dir, $projects, $blocked);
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

    public function seen(int $id, string $client, array $info, array $capabilities, ?string $workingFolder = null, array $projectFolders = []): void {
        $m = $this->machines[$id] ?? null;
        if ($m === null) {
            return;
        }
        $this->folders[$id] = ['raw' => $projectFolders, 'blocked' => $this->folders[$id]['blocked'] ?? []];
        $this->machines[$id] = $this->with($m, ['client' => $client, 'info' => $info, 'capabilities' => $capabilities, 'lastSeenAt' => time(), 'folders' => [$workingFolder, $projectFolders]]);
    }

    public function pendingOf(int $memberId): int {
        return count(array_filter($this->machines, static fn(Machine $m): bool => $m->memberId === $memberId && $m->status === Machine::PENDING));
    }

    public function addCode(string $hash, int $memberId, ?int $projectId, string $chatId, ?string $threadId, int $ttlSeconds, string $type = Machine::TYPE_MACHINE, ?string $fingerprint = null, string $source = 'server'): void {
        // as the check of the table: a source the store does not know is refused, not kept
        if (!in_array($source, \OpenCCK\App\Machine\EnrollCode::SOURCES, true)) {
            throw new \InvalidArgumentException('unknown source of a code: ' . $source);
        }
        $this->codes[$hash] = ['memberId' => $memberId, 'projectId' => $projectId, 'chatId' => $chatId, 'threadId' => $threadId, 'expires' => time() + $ttlSeconds, 'used' => false, 'role' => $type, 'fingerprint' => $fingerprint, 'source' => $source];
    }

    public function peekCode(string $hash, string $type = Machine::TYPE_MACHINE, ?string $fingerprint = null): ?int {
        $c = $this->codes[$hash] ?? null;
        if ($c === null || $c['used'] || $c['expires'] <= time() || $c['role'] !== $type || ($c['fingerprint'] !== null && $c['fingerprint'] !== $fingerprint)) {
            return null;
        }
        return $c['memberId'];
    }

    public function spendCode(string $hash, string $type = Machine::TYPE_MACHINE, ?string $fingerprint = null): ?array {
        $c = $this->codes[$hash] ?? null;
        if ($c === null || $c['used'] || $c['expires'] <= time() || $c['role'] !== $type || ($c['fingerprint'] !== null && $c['fingerprint'] !== $fingerprint)) {
            return null;
        }
        $this->codes[$hash]['used'] = true;
        return ['memberId' => $c['memberId'], 'projectId' => $c['projectId'], 'chatId' => $c['chatId'], 'threadId' => $c['threadId']];
    }

    public function dropCodes(int $memberId, string $type, string $source): void {
        $this->codes = array_filter($this->codes, static fn(array $c): bool => !($c['memberId'] === $memberId && $c['role'] === $type && $c['source'] === $source && !$c['used']));
    }

    public function liveCodesOf(int $memberId, string $type = Machine::TYPE_MACHINE): int {
        $now = time();
        return count(array_filter($this->codes, static fn(array $c): bool => $c['memberId'] === $memberId && $c['role'] === $type && !$c['used'] && $c['expires'] > $now));
    }
}
