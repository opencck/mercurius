<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\GroupIgnoreRepository;

final class PostgresGroupIgnoreRepository implements GroupIgnoreRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function add(string $messenger, string $chatId, string $sender, ?int $by): void {
        $this->db->execute('INSERT INTO group_ignores (messenger, chat_id, sender, added_by) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING', [$messenger, $chatId, $sender, $by]);
    }

    public function remove(string $messenger, string $chatId, string $sender): bool {
        return $this->db->execute('DELETE FROM group_ignores WHERE messenger = ? AND chat_id = ? AND sender = ? RETURNING sender', [$messenger, $chatId, $sender])->fetchRow() !== null;
    }

    public function list(string $messenger, string $chatId): array {
        $out = [];
        foreach ($this->db->execute('SELECT sender FROM group_ignores WHERE messenger = ? AND chat_id = ? ORDER BY sender', [$messenger, $chatId]) as $row) {
            $sender = $row['sender'] ?? null;
            if (is_string($sender)) {
                $out[] = $sender;
            }
        }
        return $out;
    }

    public function ignored(string $messenger, string $chatId, string $userId, ?string $userName): bool {
        return $this->db->execute(
            'SELECT 1 FROM group_ignores WHERE messenger = ? AND chat_id = ? AND (sender = ? OR sender = ?) LIMIT 1',
            [$messenger, $chatId, $userId, mb_strtolower(ltrim((string) $userName, '@'))],
        )->fetchRow() !== null;
    }
}
