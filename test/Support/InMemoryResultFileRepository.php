<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Repository\ResultFileRepository;

final class InMemoryResultFileRepository implements ResultFileRepository {
    /** @var array<string, array{holder: int, sha256: string, bytes: int, frame: ?string, outside: ?string}> oldest first */
    public array $rows = [];

    public function save(int $holder, string $sha256, int $bytes, ?string $frame, ?string $outside): void {
        $key = $holder . ':' . $sha256;
        $old = $this->rows[$key] ?? null;
        unset($this->rows[$key]);
        $this->rows[$key] = ['holder' => $holder, 'sha256' => $sha256, 'bytes' => $bytes, 'frame' => $frame ?? $old['frame'] ?? null, 'outside' => $outside ?? $old['outside'] ?? null];
    }

    public function find(int $holder, string $sha256): ?array {
        $row = $this->rows[$holder . ':' . $sha256] ?? null;
        return $row === null ? null : ['frame' => $row['frame'], 'outside' => $row['outside']];
    }

    public function evict(int $holder, int $maxBytes, int $maxFiles): array {
        $gone = [];
        $size = 0;
        $n = 0;
        foreach (array_reverse($this->rows, true) as $key => $row) {
            if ($row['holder'] !== $holder) {
                continue;
            }
            $size += $row['bytes'];
            $n++;
            if ($size > $maxBytes || $n > $maxFiles) {
                $gone[] = $row['sha256'];
                unset($this->rows[$key]);
            }
        }
        return $gone;
    }

    /** Nothing here has a time: zero days means all of them. */
    public function expire(int $days): int {
        $gone = $days > 0 ? 0 : count($this->rows);
        $this->rows = $days > 0 ? $this->rows : [];
        return $gone;
    }
}
