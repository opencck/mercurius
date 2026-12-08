<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\ApiKeyRepository;

final class InMemoryApiKeyRepository implements ApiKeyRepository {
    /** @var array<int, array{id: int, member: int, name: string, hash: string, created: int, used: ?int, revoked: bool}> */
    private array $keys = [];

    public function add(int $memberId, string $name, string $hash): int {
        $id = count($this->keys) + 1;
        $this->keys[$id] = ['id' => $id, 'member' => $memberId, 'name' => $name, 'hash' => $hash, 'created' => time(), 'used' => null, 'revoked' => false];
        return $id;
    }

    public function memberOf(string $hash): ?int {
        foreach ($this->keys as $id => $key) {
            if ($key['hash'] === $hash && !$key['revoked']) {
                $this->keys[$id]['used'] = time();
                return $key['member'];
            }
        }
        return null;
    }

    public function idOf(string $hash): ?int {
        foreach ($this->keys as $id => $key) {
            if ($key['hash'] === $hash && !$key['revoked']) {
                return $id;
            }
        }
        return null;
    }

    public function holder(int $id): ?int {
        $key = $this->keys[$id] ?? null;
        return $key === null || $key['revoked'] ? null : $key['member'];
    }

    public function active(): array {
        $out = [];
        foreach ($this->keys as $key) {
            if (!$key['revoked']) {
                $out[] = ['id' => $key['id'], 'member' => $key['member'], 'name' => $key['name'], 'created' => $key['created'], 'used' => $key['used']];
            }
        }
        return $out;
    }

    public function revoke(int $id): bool {
        if (!isset($this->keys[$id]) || $this->keys[$id]['revoked']) {
            return false;
        }
        $this->keys[$id]['revoked'] = true;
        return true;
    }
}
