<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\GroupTalkRepository;

final class PostgresGroupTalkRepository implements GroupTalkRepository {
    /** Lines older than this are deleted when new ones come. */
    private const KEEP_DAYS = 7;

    public function __construct(private readonly PostgresLink $db) {}

    public function add(string $messenger, string $chatId, string $threadId, string $line, string $userId = ''): void {
        $this->db->execute('INSERT INTO group_talk (messenger, chat_id, thread_id, line, user_id) VALUES (?, ?, ?, ?, ?)', [$messenger, $chatId, $threadId, $line, $userId]);
        $this->db->execute(
            "DELETE FROM group_talk WHERE messenger = ? AND chat_id = ? AND created_at < now() - make_interval(days => ?)",
            [$messenger, $chatId, self::KEEP_DAYS],
        );
    }

    public function senders(string $messenger, string $chatId, string $threadId, int $seconds): array {
        $sender = [];
        foreach ($this->db->execute(
            "SELECT DISTINCT user_id FROM group_talk
             WHERE messenger = ? AND chat_id = ? AND thread_id = ? AND user_id <> '' AND created_at >= now() - make_interval(secs => ?)",
            [$messenger, $chatId, $threadId, $seconds],
        ) as $row) {
            $id = $row['user_id'] ?? null;
            if (is_string($id)) {
                $sender[] = $id;
            }
        }
        return $sender;
    }

    public function delivered(string $messenger, string $chatId, string $threadId, string $userId): void {
        $this->db->execute(
            'UPDATE group_talk SET delivered = true WHERE id = (
                SELECT max(id) FROM group_talk WHERE messenger = ? AND chat_id = ? AND thread_id = ? AND user_id = ?
             )',
            [$messenger, $chatId, $threadId, $userId],
        );
    }

    public function recent(string $messenger, string $chatId, string $threadId, int $limit, int $seconds, string $reader = ''): array {
        $lines = [];
        foreach ($this->db->execute(
            "SELECT line FROM (
                SELECT id, line FROM group_talk
                WHERE messenger = ? AND chat_id = ? AND thread_id = ? AND created_at >= now() - make_interval(secs => ?)
                  AND NOT (delivered AND ? <> '' AND user_id = ?)
                ORDER BY id DESC LIMIT ?
             ) t ORDER BY id",
            [$messenger, $chatId, $threadId, $seconds, $reader, $reader, $limit],
        ) as $row) {
            $line = $row['line'] ?? null;
            if (is_string($line)) {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    public function forget(string $messenger, string $chatId): void {
        $this->db->execute('DELETE FROM group_talk WHERE messenger = ? AND chat_id = ?', [$messenger, $chatId]);
    }
}
