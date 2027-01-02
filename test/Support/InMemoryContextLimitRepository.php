<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\ContextLimitRepository;

final class InMemoryContextLimitRepository implements ContextLimitRepository {
    /** @var array<string, array{?int, ?int}> */
    public array $limits = [];

    public function get(string $kind, int $id): array {
        return $this->limits[$kind . ':' . $id] ?? [null, null];
    }

    /** @var array<string, string> */
    public array $points = [];

    public function point(string $kind, int $id): ?string {
        return $this->points[$kind . ':' . $id] ?? null;
    }

    public function setPoint(string $kind, int $id, ?string $point): void {
        unset($this->limits[$kind . ':' . $id], $this->points[$kind . ':' . $id]);
        if ($point !== null) {
            $this->points[$kind . ':' . $id] = $point;
        }
    }

    /** a row of before the single value */
    public function former(string $kind, int $id, ?int $tokens, ?int $percent): void {
        if ($tokens === null && $percent === null) {
            unset($this->limits[$kind . ':' . $id]);
            return;
        }
        $this->limits[$kind . ':' . $id] = [$tokens, $percent];
    }
}
