<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\ParticipantPrefRepository;

final class InMemoryParticipantPrefRepository implements ParticipantPrefRepository {
    /** @var array<int, array{timezone: ?string, quiet: ?string}> */
    private array $prefs = [];

    public function get(int $memberId): array {
        return $this->prefs[$memberId] ?? ['timezone' => null, 'quiet' => null];
    }

    public function save(int $memberId, ?string $timezone, ?string $quiet): void {
        $this->prefs[$memberId] = ['timezone' => $timezone, 'quiet' => $quiet];
    }
}
