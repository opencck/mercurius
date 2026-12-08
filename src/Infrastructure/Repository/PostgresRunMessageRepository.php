<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\RunMessageRepository;

final class PostgresRunMessageRepository implements RunMessageRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function record(int $runId, string $messenger, string $chatId, string $messageId): void {
        $this->db->execute(
            'INSERT INTO run_messages (messenger, chat_id, message_id, run_id) VALUES (?, ?, ?, ?)
             ON CONFLICT (messenger, chat_id, message_id) DO UPDATE SET run_id = excluded.run_id',
            [$messenger, $chatId, $messageId, $runId],
        );
    }

    public function runOf(string $messenger, string $chatId, string $messageId): ?int {
        $row = $this->db->execute('SELECT run_id FROM run_messages WHERE messenger = ? AND chat_id = ? AND message_id = ?', [$messenger, $chatId, $messageId])->fetchRow();
        $id = $row['run_id'] ?? null;
        return is_int($id) ? $id : null;
    }
}
