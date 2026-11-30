<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Agent\EffortScope;
use OpenCCK\Domain\Repository\ReasoningEffortRepository;

final class PostgresReasoningEffortRepository implements ReasoningEffortRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function get(EffortScope $scope): array {
        $efforts = [];
        foreach ($this->db->execute('SELECT role, effort FROM reasoning_efforts WHERE kind = ? AND ref_id = ? ORDER BY role', [$scope->kind, $scope->id]) as $row) {
            $role = $row['role'] ?? null;
            $effort = $row['effort'] ?? null;
            if (is_string($role) && is_string($effort)) {
                $efforts[$role] = $effort;
            }
        }
        return $efforts;
    }

    public function set(EffortScope $scope, string $role, ?string $effort): void {
        if ($effort === null) {
            $this->db->execute('DELETE FROM reasoning_efforts WHERE kind = ? AND ref_id = ? AND role = ?', [$scope->kind, $scope->id, $role]);
            return;
        }
        $this->db->execute(
            'INSERT INTO reasoning_efforts (kind, ref_id, role, effort) VALUES (?, ?, ?, ?)
             ON CONFLICT (kind, ref_id, role) DO UPDATE SET effort = EXCLUDED.effort, updated_at = now()',
            [$scope->kind, $scope->id, $role, $effort],
        );
    }
}
