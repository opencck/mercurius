<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

use Mercurius\Peer\Models\PeerModel;

/**
 * The models neighbours give this agent, as each said at its last list: the provider of a neighbour is known after a
 * restart before its connection is back.
 *
 * spec: brief/network.md#принимающая-сторона
 */
interface PeerModelRepository {
    /**
     * The list of a neighbour, whole: what it no longer gives goes.
     *
     * @param list<PeerModel> $models
     */
    public function replace(string $fingerprint, string $provider, array $models): void;

    /** @return array<string, array{provider: string, models: list<PeerModel>}> by the fingerprint of the neighbour */
    public function all(): array;

    public function remove(string $fingerprint): void;
}
