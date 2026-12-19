<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use OpenCCK\Domain\Repository\AppWindowRepository;
use Amp\Postgres\PostgresLink;

/** spec: brief/client-app.md#окна-приложения */
final class PostgresAppWindowRepository implements AppWindowRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function list(int $memberId): array {
        $out = [];
        foreach ($this->db->execute('SELECT window_key, data FROM app_windows WHERE member_id = ? ORDER BY sort, window_key', [$memberId]) as $row) {
            $id = $row['window_key'] ?? null;
            $data = $row['data'] ?? null;
            if (is_string($id) && is_string($data)) {
                $out[] = ['id' => $id, 'data' => $data];
            }
        }
        return $out;
    }

    public function put(int $memberId, string $id, string $data, int $sort): void {
        $this->db->execute(
            'INSERT INTO app_windows (member_id, window_key, data, sort) VALUES (?, ?, ?, ?)
             ON CONFLICT (member_id, window_key) DO UPDATE SET data = EXCLUDED.data, sort = EXCLUDED.sort, updated_at = now()',
            [$memberId, $id, $data, $sort],
        );
    }

    public function remove(int $memberId, string $id): bool {
        $this->db->execute('DELETE FROM app_layouts WHERE member_id = ? AND window_key = ?', [$memberId, $id]);
        return ($this->db->execute('DELETE FROM app_windows WHERE member_id = ? AND window_key = ?', [$memberId, $id])->getRowCount() ?? 0) > 0;
    }
}
