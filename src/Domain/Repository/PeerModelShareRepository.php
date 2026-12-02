<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The models given to the participants of A2A: grants (to a participant or a role), aliases and limits.
 *
 * spec: brief/network.md#предоставление-и-пределы
 */
interface PeerModelShareRepository {
    /** @return bool false — the same grant is there already */
    public function grant(?int $principalId, ?string $role, string $provider, ?string $model, int $by): bool;

    public function revoke(?int $principalId, ?string $role, string $provider, ?string $model): bool;

    /** @return list<array{principal: ?int, role: ?string, provider: string, model: ?string}> in the order they were given */
    public function grants(): array;

    /** Sets or (null) takes off the alias of a model "provider:model". */
    public function setAlias(string $ref, ?string $alias): void;

    /** @return array<string, string> alias by the model "provider:model" */
    public function aliases(): array;

    /** Sets a limit of a participant or a role; both null take it off. */
    public function setLimit(?int $principalId, ?string $role, ?float $usd, ?int $tokens, string $period): void;

    /** @return list<array{principal: ?int, role: ?string, usd: ?float, tokens: ?int, period: string}> */
    public function limits(): array;

    /**
     * Writes the call and reserves its worst case in the counter of the period starting at $periodStart, in one
     * conditional update: used, reserved and this call within the limits. A key already written reserves nothing.
     *
     * spec: brief/network.md#отдающая-сторона
     * @return bool false — over a limit, nothing written
     */
    public function reserve(int $principalId, int $periodStart, string $callKey, string $ref, string $servedAs, string $kind, string $paid, int $tokens, float $usd, ?int $limitTokens, ?float $limitUsd): bool;

    /**
     * Replaces the reserve of an open call by the fact, in the period of the reserve, and closes the call.
     *
     * @return bool false — no such open call
     */
    public function settle(int $principalId, string $callKey, int $inputTokens, int $outputTokens, float $usd, string $paid, string $state, ?string $errorKind): bool;

    /** @return array{tokens: int, usd: float, reservedTokens: int, reservedUsd: float} */
    public function usageOf(int $principalId, int $periodStart): array;

    /**
     * Closes the calls open since before $before as lost and gives their reserves back.
     *
     * @return int how many calls were closed
     */
    public function sweep(int $before): int;

    /** The state of a call by its key; null — no such call. */
    public function callOf(int $principalId, string $callKey): ?string;

    /** @return list<array{model: string, calls: int, tokens: int, usd: float}> by the name the model was called by */
    public function callUsage(int $principalId, int $since): array;

    /**
     * Marks that the owner was told the limit of the participant is used up in the period.
     *
     * @return bool false — told already in this period
     */
    public function markTold(int $principalId, int $periodStart): bool;

    /**
     * What every participant called since a time, finished calls only.
     *
     * @return list<array{principal: int, model: string, calls: int, tokens: int, usd: float}> by participant, then the name the model was called by
     */
    public function givenUsage(int $since): array;

    /**
     * Finished calls by state and failure, and their tokens: for the metrics.
     *
     * @return list<array{state: string, error: ?string, calls: int, tokens: int}>
     */
    public function callCounts(): array;
}
