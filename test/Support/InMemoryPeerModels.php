<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\PeerModelRepository;

final class InMemoryPeerModels implements PeerModelRepository {
    /** @var array<string, array{provider: string, models: list<\Mercurius\Peer\Models\PeerModel>}> */
    private array $lists = [];

    public function replace(string $fingerprint, string $provider, array $models): void {
        $this->lists[$fingerprint] = ['provider' => $provider, 'models' => $models];
    }

    public function all(): array {
        return $this->lists;
    }

    public function remove(string $fingerprint): void {
        unset($this->lists[$fingerprint]);
    }
}
