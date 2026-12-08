<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\AccountLinkRepository;

final class InMemoryAccountLinkRepository implements AccountLinkRepository {
    /** @var array<int, array{string, int}> member => [hash, expires] */
    private array $codes = [];
    /** @var list<array{string, string, int}> */
    private array $attempts = [];
    /** @var array<int, array{member: int, messenger: string, external: string, name: ?string}> */
    private array $pending = [];
    /** @var list<array{?int, string, string, string, ?int, array<string, mixed>}> */
    public array $journal = [];
    /** the clock of the store; tests move it */
    public ?int $now = null;

    private function now(): int {
        return $this->now ?? time();
    }

    public function issue(int $memberId, string $hash, int $ttl): void {
        $this->codes[$memberId] = [$hash, $this->now() + $ttl];
    }

    public function take(string $hash): ?int {
        foreach ($this->codes as $member => [$code, $expires]) {
            if ($code === $hash) {
                unset($this->codes[$member]);
                return $expires > $this->now() ? $member : null;
            }
        }
        return null;
    }

    public function attempts(string $messenger, string $externalId, int $since): int {
        return count(array_filter($this->attempts, static fn(array $a): bool => $a[0] === $messenger && $a[1] === $externalId && $a[2] >= $since));
    }

    public function attempt(string $messenger, string $externalId): void {
        $this->attempts[] = [$messenger, $externalId, $this->now()];
    }

    public function pend(int $memberId, string $messenger, string $externalId, ?string $name): int {
        $id = count($this->pending) + 1;
        $this->pending[$id] = ['member' => $memberId, 'messenger' => $messenger, 'external' => $externalId, 'name' => $name];
        return $id;
    }

    public function pending(int $id): ?array {
        return $this->pending[$id] ?? null;
    }

    public function dropPending(int $id): void {
        unset($this->pending[$id]);
    }

    public function log(?int $memberId, string $action, string $messenger, string $externalId, ?int $mergedFrom = null, array $details = []): void {
        $this->journal[] = [$memberId, $action, $messenger, $externalId, $mergedFrom, $details];
    }
}
