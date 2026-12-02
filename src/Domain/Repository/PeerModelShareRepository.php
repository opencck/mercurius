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
}
