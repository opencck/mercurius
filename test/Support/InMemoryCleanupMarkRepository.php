<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DateTimeImmutable;
use OpenCCK\Domain\Ops\CleanupMark;
use OpenCCK\Domain\Repository\CleanupMarkRepository;

final class InMemoryCleanupMarkRepository implements CleanupMarkRepository {
    /** @var array<string, CleanupMark> */
    public array $marks = [];

    public function all(): array {
        return array_values($this->marks);
    }

    public function done(string $name, DateTimeImmutable $at): void {
        $this->marks[$name] = new CleanupMark($name, $at, $at);
    }

    public function failed(string $name, DateTimeImmutable $at, string $error): void {
        $this->marks[$name] = new CleanupMark($name, isset($this->marks[$name]) ? $this->marks[$name]->doneAt : null, $at, $error);
    }

    public function keepOnly(array $names): int {
        $before = count($this->marks);
        $this->marks = array_intersect_key($this->marks, array_flip($names));
        return $before - count($this->marks);
    }
}
