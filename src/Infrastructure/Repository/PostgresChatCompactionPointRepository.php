<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\ChatCompactionPointRepository;

final class PostgresChatCompactionPointRepository implements ChatCompactionPointRepository {
    private const PLACE = ' WHERE messenger = ? AND chat_id = ? AND thread_id = ?';

    public function __construct(private readonly PostgresLink $db) {}

    public function find(string $messenger, string $chatId, string $threadId = ''): ?array {
        $row = $this->db->execute('SELECT point, moved_percent, moved_run FROM chat_compaction_points' . self::PLACE, [$messenger, $chatId, $threadId])->fetchRow();
        return $row === null ? null : [
            'point' => isset($row['point']) && is_string($row['point']) ? $row['point'] : null,
            'moved' => isset($row['moved_percent']) && is_int($row['moved_percent']) ? $row['moved_percent'] : null,
            'run' => isset($row['moved_run']) && is_int($row['moved_run']) ? $row['moved_run'] : null,
        ];
    }

    public function set(string $messenger, string $chatId, string $threadId, string $point, int $by): void {
        $this->db->execute(
            'INSERT INTO chat_compaction_points (messenger, chat_id, thread_id, point, set_by) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (messenger, chat_id, thread_id) DO UPDATE SET point = excluded.point, set_by = excluded.set_by,
                 moved_percent = NULL, moved_reason = NULL, moved_run = NULL, updated_at = now()',
            [$messenger, $chatId, $threadId, $point, $by],
        );
    }

    public function reset(string $messenger, string $chatId, string $threadId = ''): bool {
        return $this->db->execute('DELETE FROM chat_compaction_points' . self::PLACE . ' RETURNING chat_id', [$messenger, $chatId, $threadId])->fetchRow() !== null;
    }

    public function move(string $messenger, string $chatId, string $threadId, int $percent, string $reason, int $runId): void {
        $this->db->execute(
            'INSERT INTO chat_compaction_points (messenger, chat_id, thread_id, moved_percent, moved_reason, moved_run) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (messenger, chat_id, thread_id) DO UPDATE SET moved_percent = excluded.moved_percent,
                 moved_reason = excluded.moved_reason, moved_run = excluded.moved_run, updated_at = now()',
            [$messenger, $chatId, $threadId, $percent, $reason, $runId],
        );
    }

    public function forgetMove(string $messenger, string $chatId, string $threadId = ''): void {
        $this->db->execute('DELETE FROM chat_compaction_points' . self::PLACE . ' AND point IS NULL', [$messenger, $chatId, $threadId]);
        $this->db->execute('UPDATE chat_compaction_points SET moved_percent = NULL, moved_reason = NULL, moved_run = NULL' . self::PLACE, [$messenger, $chatId, $threadId]);
    }
}
