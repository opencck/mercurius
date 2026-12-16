<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\ChatEffortRepository;

final class PostgresChatEffortRepository implements ChatEffortRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function find(string $messenger, string $chatId, string $threadId = ''): ?string {
        $row = $this->db->execute('SELECT effort FROM chat_efforts WHERE messenger = ? AND chat_id = ? AND thread_id = ?', [$messenger, $chatId, $threadId])->fetchRow();
        return isset($row['effort']) && is_string($row['effort']) && $row['effort'] !== '' ? $row['effort'] : null;
    }

    public function set(string $messenger, string $chatId, string $threadId, string $effort, ?int $by): void {
        $this->db->execute(
            'INSERT INTO chat_efforts (messenger, chat_id, thread_id, effort, set_by) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (messenger, chat_id, thread_id) DO UPDATE SET effort = excluded.effort, set_by = excluded.set_by, updated_at = now()',
            [$messenger, $chatId, $threadId, $effort, $by],
        );
    }

    public function delete(string $messenger, string $chatId, string $threadId = ''): bool {
        return $this->db->execute('DELETE FROM chat_efforts WHERE messenger = ? AND chat_id = ? AND thread_id = ? RETURNING effort', [$messenger, $chatId, $threadId])->fetchRow() !== null;
    }
}
