<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\ResultFileRepository;

final class PostgresResultFileRepository implements ResultFileRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function save(int $holder, string $sha256, int $bytes, ?string $frame, ?string $outside): void {
        $this->db->execute(
            'INSERT INTO result_files (holder, sha256, bytes, frame, outside) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (holder, sha256) DO UPDATE SET kept_at = now(), frame = coalesce(excluded.frame, result_files.frame), outside = coalesce(excluded.outside, result_files.outside)',
            [$holder, $sha256, $bytes, $frame, $outside],
        );
    }

    public function find(int $holder, string $sha256): ?array {
        $row = $this->db->execute('SELECT frame, outside FROM result_files WHERE holder = ? AND sha256 = ?', [$holder, $sha256])->fetchRow();
        if ($row === null) {
            return null;
        }
        $frame = $row['frame'] ?? null;
        $outside = $row['outside'] ?? null;
        return ['frame' => is_string($frame) ? $frame : null, 'outside' => is_string($outside) ? $outside : null];
    }

    public function evict(int $holder, int $maxBytes, int $maxFiles): array {
        $gone = [];
        foreach ($this->db->execute(
            'DELETE FROM result_files WHERE id IN (
                SELECT id FROM (SELECT id, sum(bytes) OVER w AS size, row_number() OVER w AS n FROM result_files WHERE holder = ? WINDOW w AS (ORDER BY kept_at DESC, id DESC)) kept
                WHERE size > ? OR n > ?
             ) RETURNING sha256',
            [$holder, $maxBytes, $maxFiles],
        ) as $row) {
            if (isset($row['sha256']) && is_string($row['sha256'])) {
                $gone[] = $row['sha256'];
            }
        }
        return $gone;
    }

    public function expire(int $days): int {
        $gone = 0;
        foreach ($this->db->execute('DELETE FROM result_files WHERE kept_at <= now() - make_interval(days => ?) RETURNING id', [$days]) as $_) {
            $gone++;
        }
        return $gone;
    }
}
