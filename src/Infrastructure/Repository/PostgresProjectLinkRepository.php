<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\ProjectLinkRepository;

final class PostgresProjectLinkRepository implements ProjectLinkRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function subscribe(int $projectId, int $memberId): void {
        $this->db->execute('INSERT INTO project_subscriptions (project_id, member_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$projectId, $memberId]);
    }

    public function subscribers(int $projectId): array {
        $ids = [];
        foreach ($this->db->execute('SELECT member_id FROM project_subscriptions WHERE project_id = ? ORDER BY member_id', [$projectId]) as $row) {
            $id = $row['member_id'] ?? null;
            if (is_int($id)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    public function unsubscribe(int $projectId, int $memberId): bool {
        return $this->db->execute('DELETE FROM project_subscriptions WHERE project_id = ? AND member_id = ? RETURNING project_id', [$projectId, $memberId])->fetchRow() !== null;
    }

    public function subscribed(int $projectId, int $memberId): bool {
        return $this->db->execute('SELECT 1 AS found FROM project_subscriptions WHERE project_id = ? AND member_id = ?', [$projectId, $memberId])->fetchRow() !== null;
    }

    public function subscriptionsOf(int $memberId): array {
        $found = [];
        foreach ($this->db->execute('SELECT project_id FROM project_subscriptions WHERE member_id = ? ORDER BY project_id', [$memberId]) as $row) {
            $id = $row['project_id'] ?? null;
            if (is_int($id)) {
                $found[] = $id;
            }
        }
        return $found;
    }
}
