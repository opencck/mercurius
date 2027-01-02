<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\ForgetMarkRepository;

final class InMemoryForgetMarkRepository implements ForgetMarkRepository {
    /** @var array<string, int> */
    public array $marks = [];

    public function __construct(private readonly ?InMemoryTranscriptRepository $transcript = null) {}

    public function mark(string $scope): void {
        $this->marks[$scope] = count($this->transcript->messages ?? []);
    }

    public function last(array $scopes): int {
        return max([0, ...array_values(array_intersect_key($this->marks, array_flip($scopes)))]);
    }
}
