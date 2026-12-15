<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\ChatModelRepository;

final class PostgresChatModelRepository implements ChatModelRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function find(string $messenger, string $chatId, string $threadId = ''): ?string {
        $row = $this->db->execute('SELECT model FROM chat_models WHERE messenger = ? AND chat_id = ? AND thread_id = ?', [$messenger, $chatId, $threadId])->fetchRow();
        return isset($row['model']) && is_string($row['model']) && $row['model'] !== '' ? $row['model'] : null;
    }

    public function set(string $messenger, string $chatId, string $threadId, string $model, ?int $by): void {
        $this->db->execute(
            'INSERT INTO chat_models (messenger, chat_id, thread_id, model, set_by) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (messenger, chat_id, thread_id) DO UPDATE SET model = excluded.model, set_by = excluded.set_by, updated_at = now()',
            [$messenger, $chatId, $threadId, $model, $by],
        );
    }

    public function delete(string $messenger, string $chatId, string $threadId = ''): bool {
        return $this->db->execute('DELETE FROM chat_models WHERE messenger = ? AND chat_id = ? AND thread_id = ? RETURNING model', [$messenger, $chatId, $threadId])->fetchRow() !== null;
    }
}
