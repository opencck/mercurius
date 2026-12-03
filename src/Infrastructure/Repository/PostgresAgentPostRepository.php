<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\AgentPostRepository;

/** spec: brief/network.md#сообщения-агента-в-места */
final class PostgresAgentPostRepository implements AgentPostRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function claim(int $principalId, string $messageId, string $kind): bool {
        return $this->db->execute(
            'INSERT INTO agent_posts (principal_id, message_id, kind) VALUES (?, ?, ?) ON CONFLICT (principal_id, message_id) DO NOTHING RETURNING id',
            [$principalId, $messageId, $kind],
        )->fetchRow() !== null;
    }

    public function settle(int $principalId, string $messageId, string $place, ?string $taskId = null): void {
        $this->db->execute('UPDATE agent_posts SET place = ?, task_id = ? WHERE principal_id = ? AND message_id = ?', [$place, $taskId, $principalId, $messageId]);
    }

    public function release(int $principalId, string $messageId): void {
        $this->db->execute('DELETE FROM agent_posts WHERE principal_id = ? AND message_id = ?', [$principalId, $messageId]);
    }

    public function find(int $principalId, string $messageId): ?array {
        $row = $this->db->execute('SELECT kind, place, task_id FROM agent_posts WHERE principal_id = ? AND message_id = ?', [$principalId, $messageId])->fetchRow();
        if ($row === null) {
            return null;
        }
        $kind = $row['kind'] ?? null;
        $place = $row['place'] ?? null;
        $task = $row['task_id'] ?? null;
        return ['kind' => is_string($kind) ? $kind : '', 'place' => is_string($place) ? $place : '', 'taskId' => is_string($task) ? $task : null];
    }

    public function asks(int $principalId, int $limit): array {
        $found = [];
        foreach ($this->db->execute("SELECT task_id FROM agent_posts WHERE principal_id = ? AND kind = 'ask' AND task_id IS NOT NULL ORDER BY id DESC LIMIT ?", [$principalId, $limit]) as $row) {
            $task = $row['task_id'] ?? null;
            if (is_string($task)) {
                $found[] = $task;
            }
        }
        return $found;
    }
}
