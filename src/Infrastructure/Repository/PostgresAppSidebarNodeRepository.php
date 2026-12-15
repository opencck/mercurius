<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\AppSidebarNodeRepository;
use UnexpectedValueException;

/** spec: brief/client-app.md#вид-чат */
final class PostgresAppSidebarNodeRepository implements AppSidebarNodeRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function get(int $memberId): ?array {
        foreach ($this->db->execute('SELECT nodes, version FROM app_sidebar_nodes WHERE member_id = ?', [$memberId]) as $row) {
            $nodes = $row['nodes'] ?? null;
            $version = $row['version'] ?? null;
            if (is_string($nodes) && is_int($version)) {
                return ['nodes' => $nodes, 'version' => $version];
            }
        }
        return null;
    }

    public function put(int $memberId, string $nodes): int {
        $row = $this->db->execute(
            'INSERT INTO app_sidebar_nodes (member_id, nodes) VALUES (?, ?)
             ON CONFLICT (member_id) DO UPDATE SET nodes = EXCLUDED.nodes, version = app_sidebar_nodes.version + 1, updated_at = now()
             RETURNING version',
            [$memberId, $nodes],
        )->fetchRow();
        $version = $row['version'] ?? null;
        if (!is_int($version)) {
            throw new UnexpectedValueException('Could not keep the sidebar nodes');
        }
        return $version;
    }
}
