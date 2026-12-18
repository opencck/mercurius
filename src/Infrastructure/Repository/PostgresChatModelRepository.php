<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\ChatModelRepository;

/**
 * The text model of a chat lies in chat_models, a model of another category — in chat_category_models.
 *
 * spec: brief/models.md#модель-чата-по-категориям
 */
final class PostgresChatModelRepository implements ChatModelRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function find(string $messenger, string $chatId, string $threadId = '', string $category = self::TEXT): ?string {
        $row = $category === self::TEXT
            ? $this->db->execute('SELECT model FROM chat_models WHERE messenger = ? AND chat_id = ? AND thread_id = ?', [$messenger, $chatId, $threadId])->fetchRow()
            : $this->db->execute('SELECT model FROM chat_category_models WHERE messenger = ? AND chat_id = ? AND thread_id = ? AND category = ?', [$messenger, $chatId, $threadId, $category])->fetchRow();
        return isset($row['model']) && is_string($row['model']) && $row['model'] !== '' ? $row['model'] : null;
    }

    public function set(string $messenger, string $chatId, string $threadId, string $model, ?int $by, string $category = self::TEXT): void {
        if ($category === self::TEXT) {
            $this->db->execute(
                'INSERT INTO chat_models (messenger, chat_id, thread_id, model, set_by) VALUES (?, ?, ?, ?, ?)
                 ON CONFLICT (messenger, chat_id, thread_id) DO UPDATE SET model = excluded.model, set_by = excluded.set_by, updated_at = now()',
                [$messenger, $chatId, $threadId, $model, $by],
            );
            return;
        }
        $this->db->execute(
            'INSERT INTO chat_category_models (messenger, chat_id, thread_id, category, model, set_by) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (messenger, chat_id, thread_id, category) DO UPDATE SET model = excluded.model, set_by = excluded.set_by, updated_at = now()',
            [$messenger, $chatId, $threadId, $category, $model, $by],
        );
    }

    public function delete(string $messenger, string $chatId, string $threadId = '', string $category = self::TEXT): bool {
        if ($category === self::TEXT) {
            return $this->db->execute('DELETE FROM chat_models WHERE messenger = ? AND chat_id = ? AND thread_id = ? RETURNING model', [$messenger, $chatId, $threadId])->fetchRow() !== null;
        }
        return $this->db->execute('DELETE FROM chat_category_models WHERE messenger = ? AND chat_id = ? AND thread_id = ? AND category = ? RETURNING model', [$messenger, $chatId, $threadId, $category])->fetchRow() !== null;
    }
}
