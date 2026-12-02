<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\PeerModelShareRepository;

final class InMemoryPeerModelShares implements PeerModelShareRepository {
    /** @var list<array{principal: ?int, role: ?string, provider: string, model: ?string}> */
    public array $grants = [];
    /** @var array<string, string> */
    public array $aliases = [];
    /** @var array<string, array{principal: ?int, role: ?string, usd: ?float, tokens: ?int, period: string}> */
    public array $limits = [];

    public function grant(?int $principalId, ?string $role, string $provider, ?string $model, int $by): bool {
        $grant = ['principal' => $principalId, 'role' => $role, 'provider' => $provider, 'model' => $model];
        if (in_array($grant, $this->grants, true)) {
            return false;
        }
        $this->grants[] = $grant;
        return true;
    }

    public function revoke(?int $principalId, ?string $role, string $provider, ?string $model): bool {
        $grant = ['principal' => $principalId, 'role' => $role, 'provider' => $provider, 'model' => $model];
        $left = array_values(array_filter($this->grants, static fn(array $g): bool => $g !== $grant));
        $found = count($left) !== count($this->grants);
        $this->grants = $left;
        return $found;
    }

    public function grants(): array {
        return $this->grants;
    }

    public function setAlias(string $ref, ?string $alias): void {
        if ($alias === null) {
            unset($this->aliases[$ref]);
        } else {
            $this->aliases[$ref] = $alias;
        }
    }

    public function aliases(): array {
        return $this->aliases;
    }

    public function setLimit(?int $principalId, ?string $role, ?float $usd, ?int $tokens, string $period): void {
        $key = ($principalId ?? 0) . '|' . ($role ?? '');
        if ($usd === null && $tokens === null) {
            unset($this->limits[$key]);
            return;
        }
        $this->limits[$key] = ['principal' => $principalId, 'role' => $role, 'usd' => $usd, 'tokens' => $tokens, 'period' => $period];
    }

    public function limits(): array {
        return array_values($this->limits);
    }
}
