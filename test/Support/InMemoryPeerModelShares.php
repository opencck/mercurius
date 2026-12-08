<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\PeerModelShareRepository;

final class InMemoryPeerModelShares implements PeerModelShareRepository {
    /** @var list<array{member: ?int, role: ?string, provider: string, model: ?string}> */
    public array $grants = [];
    /** @var array<string, string> */
    public array $aliases = [];
    /** @var array<string, array{member: ?int, role: ?string, usd: ?float, tokens: ?int, period: string}> */
    public array $limits = [];

    public function grant(?int $memberId, ?string $role, string $provider, ?string $model, int $by): bool {
        $grant = ['member' => $memberId, 'role' => $role, 'provider' => $provider, 'model' => $model];
        if (in_array($grant, $this->grants, true)) {
            return false;
        }
        $this->grants[] = $grant;
        return true;
    }

    public function revoke(?int $memberId, ?string $role, string $provider, ?string $model): bool {
        $grant = ['member' => $memberId, 'role' => $role, 'provider' => $provider, 'model' => $model];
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

    public function setLimit(?int $memberId, ?string $role, ?float $usd, ?int $tokens, string $period): void {
        $key = ($memberId ?? 0) . '|' . ($role ?? '');
        if ($usd === null && $tokens === null) {
            unset($this->limits[$key]);
            return;
        }
        $this->limits[$key] = ['member' => $memberId, 'role' => $role, 'usd' => $usd, 'tokens' => $tokens, 'period' => $period];
    }

    public function limits(): array {
        return array_values($this->limits);
    }

    /** @var array<string, array{tokens: int, usd: float, reservedTokens: int, reservedUsd: float}> by "member|period start" */
    public array $usage = [];
    /** @var array<string, array{member: int, period: int, ref: string, servedAs: string, kind: string, paid: string, state: string, tokens: int, usd: float, reservedTokens: int, reservedUsd: float, startedAt: int, open: bool, error?: ?string}> by "member|key" */
    public array $calls = [];
    /** @var \Closure(): int */
    public ?\Closure $clock = null;

    public function reserve(int $memberId, int $periodStart, string $callKey, string $ref, string $servedAs, string $kind, string $paid, int $tokens, float $usd, ?int $limitTokens, ?float $limitUsd): bool {
        if (isset($this->calls[$memberId . '|' . $callKey])) {
            return true;
        }
        $used = $this->usageOf($memberId, $periodStart);
        if (($limitTokens !== null && $used['tokens'] + $used['reservedTokens'] + $tokens > $limitTokens)
            || ($limitUsd !== null && $used['usd'] + $used['reservedUsd'] + $usd > $limitUsd + 1e-9)) {
            return false;
        }
        $used['reservedTokens'] += $tokens;
        $used['reservedUsd'] += $usd;
        $this->usage[$memberId . '|' . $periodStart] = $used;
        $this->calls[$memberId . '|' . $callKey] = ['member' => $memberId, 'period' => $periodStart, 'ref' => $ref, 'servedAs' => $servedAs, 'kind' => $kind, 'paid' => $paid,
            'state' => 'working', 'tokens' => 0, 'usd' => 0.0, 'reservedTokens' => $tokens, 'reservedUsd' => $usd, 'startedAt' => $this->clock === null ? time() : ($this->clock)(), 'open' => true];
        return true;
    }

    public function settle(int $memberId, string $callKey, int $inputTokens, int $outputTokens, float $usd, string $paid, string $state, ?string $errorKind): bool {
        $call = $this->calls[$memberId . '|' . $callKey] ?? null;
        if ($call === null || !$call['open']) {
            return false;
        }
        $this->close($memberId . '|' . $callKey, $state, $inputTokens + $outputTokens, $usd);
        $this->calls[$memberId . '|' . $callKey]['error'] = $errorKind;
        return true;
    }

    public function usageOf(int $memberId, int $periodStart): array {
        return $this->usage[$memberId . '|' . $periodStart] ?? ['tokens' => 0, 'usd' => 0.0, 'reservedTokens' => 0, 'reservedUsd' => 0.0];
    }

    public function sweep(int $before): int {
        $closed = 0;
        foreach ($this->calls as $key => $call) {
            if ($call['open'] && $call['startedAt'] < $before) {
                $this->close($key, 'lost', 0, 0.0);
                $closed++;
            }
        }
        return $closed;
    }

    public function callOf(int $memberId, string $callKey): ?string {
        return $this->calls[$memberId . '|' . $callKey]['state'] ?? null;
    }

    public function callUsage(int $memberId, int $since): array {
        $by = [];
        foreach ($this->calls as $call) {
            if ($call['member'] !== $memberId || $call['open'] || $call['startedAt'] < $since) {
                continue;
            }
            $row = $by[$call['servedAs']] ?? ['model' => $call['servedAs'], 'calls' => 0, 'tokens' => 0, 'usd' => 0.0];
            $row['calls']++;
            $row['tokens'] += $call['tokens'];
            $row['usd'] += $call['usd'];
            $by[$call['servedAs']] = $row;
        }
        ksort($by);
        return array_values($by);
    }

    /** @var array<string, true> by "member|period start" */
    public array $told = [];

    public function markTold(int $memberId, int $periodStart): bool {
        if (isset($this->told[$memberId . '|' . $periodStart])) {
            return false;
        }
        $this->told[$memberId . '|' . $periodStart] = true;
        return true;
    }

    public function givenUsage(int $since): array {
        $rows = [];
        foreach (array_unique(array_column($this->calls, 'member')) as $member) {
            foreach ($this->callUsage($member, $since) as $row) {
                $rows[] = ['member' => $member] + $row;
            }
        }
        return $rows;
    }

    public function callCounts(): array {
        $by = [];
        foreach ($this->calls as $call) {
            if ($call['open']) {
                continue;
            }
            $key = $call['state'] . '|' . ($call['error'] ?? '');
            $row = $by[$key] ?? ['state' => $call['state'], 'error' => $call['error'] ?? null, 'calls' => 0, 'tokens' => 0];
            $row['calls']++;
            $row['tokens'] += $call['tokens'];
            $by[$key] = $row;
        }
        ksort($by);
        return array_values($by);
    }

    private function close(string $key, string $state, int $tokens, float $usd): void {
        $call = $this->calls[$key];
        $usageKey = $call['member'] . '|' . $call['period'];
        $used = $this->usage[$usageKey];
        $used['tokens'] += $tokens;
        $used['usd'] += $usd;
        $used['reservedTokens'] -= $call['reservedTokens'];
        $used['reservedUsd'] = max(0.0, $used['reservedUsd'] - $call['reservedUsd']);
        $this->usage[$usageKey] = $used;
        $this->calls[$key] = ['state' => $state, 'tokens' => $tokens, 'usd' => $usd, 'reservedTokens' => 0, 'reservedUsd' => 0.0, 'open' => false] + $call;
    }
}
