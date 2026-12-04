<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\AccountLinkRepository;

final class InMemoryAccountLinkRepository implements AccountLinkRepository {
    /** @var array<int, array{string, int}> principal => [hash, expires] */
    private array $codes = [];
    /** @var list<array{string, string, int}> */
    private array $attempts = [];
    /** @var array<int, array{principal: int, channel: string, external: string, name: ?string}> */
    private array $pending = [];
    /** @var list<array{?int, string, string, string, ?int, array<string, mixed>}> */
    public array $journal = [];
    /** the clock of the store; tests move it */
    public ?int $now = null;

    private function now(): int {
        return $this->now ?? time();
    }

    public function issue(int $principalId, string $hash, int $ttl): void {
        $this->codes[$principalId] = [$hash, $this->now() + $ttl];
    }

    public function take(string $hash): ?int {
        foreach ($this->codes as $principal => [$code, $expires]) {
            if ($code === $hash) {
                unset($this->codes[$principal]);
                return $expires > $this->now() ? $principal : null;
            }
        }
        return null;
    }

    public function attempts(string $channel, string $externalId, int $since): int {
        return count(array_filter($this->attempts, static fn(array $a): bool => $a[0] === $channel && $a[1] === $externalId && $a[2] >= $since));
    }

    public function attempt(string $channel, string $externalId): void {
        $this->attempts[] = [$channel, $externalId, $this->now()];
    }

    public function pend(int $principalId, string $channel, string $externalId, ?string $name): int {
        $id = count($this->pending) + 1;
        $this->pending[$id] = ['principal' => $principalId, 'channel' => $channel, 'external' => $externalId, 'name' => $name];
        return $id;
    }

    public function pending(int $id): ?array {
        return $this->pending[$id] ?? null;
    }

    public function dropPending(int $id): void {
        unset($this->pending[$id]);
    }

    public function log(?int $principalId, string $action, string $channel, string $externalId, ?int $mergedFrom = null, array $details = []): void {
        $this->journal[] = [$principalId, $action, $channel, $externalId, $mergedFrom, $details];
    }
}
