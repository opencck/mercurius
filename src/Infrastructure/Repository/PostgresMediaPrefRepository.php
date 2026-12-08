<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Media\MediaPref;
use OpenCCK\Domain\Repository\MediaPrefRepository;

final class PostgresMediaPrefRepository implements MediaPrefRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function of(int $memberId): array {
        $prefs = [];
        foreach ($this->db->execute('SELECT kind, mode, model, rules FROM media_prefs WHERE member_id = ?', [$memberId]) as $row) {
            $kind = $row['kind'] ?? null;
            $mode = $row['mode'] ?? null;
            $model = $row['model'] ?? null;
            $rules = $row['rules'] ?? null;
            if (is_string($kind)) {
                $prefs[$kind] = new MediaPref($kind, is_string($mode) ? $mode : null, is_string($model) ? $model : null, is_string($rules) ? $rules : '');
            }
        }
        return $prefs;
    }

    public function save(int $memberId, MediaPref $pref): void {
        if ($pref->mode === null && $pref->model === null && $pref->rules === '') {
            $this->db->execute('DELETE FROM media_prefs WHERE member_id = ? AND kind = ?', [$memberId, $pref->kind]);
            return;
        }
        $this->db->execute(
            'INSERT INTO media_prefs (member_id, kind, mode, model, rules) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (member_id, kind) DO UPDATE SET mode = excluded.mode, model = excluded.model, rules = excluded.rules, updated_at = now()',
            [$memberId, $pref->kind, $pref->mode, $pref->model, $pref->rules],
        );
    }
}
