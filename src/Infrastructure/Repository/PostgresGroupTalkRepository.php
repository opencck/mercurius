<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\GroupTalkRepository;

final class PostgresGroupTalkRepository implements GroupTalkRepository {
    /** Lines older than this are deleted when new ones come. */
    private const KEEP_DAYS = 7;

    public function __construct(private readonly PostgresLink $db) {}

    public function add(string $messenger, string $chatId, string $threadId, string $line, string $userId = '', bool $outsider = false): void {
        $this->db->execute('INSERT INTO group_talk (messenger, chat_id, thread_id, line, user_id, outsider) VALUES (?, ?, ?, ?, ?, ?)', [$messenger, $chatId, $threadId, $line, $userId, $outsider]);
        $this->db->execute(
            "DELETE FROM group_talk WHERE messenger = ? AND chat_id = ? AND created_at < now() - make_interval(days => ?)",
            [$messenger, $chatId, self::KEEP_DAYS],
        );
    }

    public function outsiderSince(string $messenger, string $chatId, string $threadId, int $seconds): bool {
        return $this->db->execute(
            'SELECT 1 AS one FROM group_talk WHERE messenger = ? AND chat_id = ? AND thread_id = ? AND outsider AND created_at >= now() - make_interval(secs => ?) LIMIT 1',
            [$messenger, $chatId, $threadId, $seconds],
        )->fetchRow() !== null;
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

    public function turn(string $messenger, string $chatId, string $threadId, string $userId, string $conversationThread): void {
        $this->db->execute(
            'UPDATE group_talk SET turn_thread = ? WHERE id = (
                SELECT max(id) FROM group_talk WHERE messenger = ? AND chat_id = ? AND thread_id = ? AND user_id = ?
             )',
            [$conversationThread, $messenger, $chatId, $threadId, $userId],
        );
    }

    public function unseen(string $messenger, string $chatId, string $threadId, string $conversationThread, int $afterId, int $seconds, int $limit): array {
        $lines = [];
        $all = 0;
        foreach ($this->db->execute(
            'SELECT * FROM (
                SELECT id, line, user_id, outsider, count(*) OVER () AS total FROM group_talk
                WHERE messenger = ? AND chat_id = ? AND thread_id = ? AND id > ? AND created_at >= now() - make_interval(secs => ?)
                  AND turn_thread IS DISTINCT FROM ?
                ORDER BY id DESC LIMIT ?
             ) t ORDER BY id',
            [$messenger, $chatId, $threadId, $afterId, $seconds, $conversationThread, $limit],
        ) as $row) {
            [$id, $line, $user, $total] = [$row['id'] ?? null, $row['line'] ?? null, $row['user_id'] ?? null, $row['total'] ?? null];
            if (is_int($id) && is_string($line)) {
                $lines[] = new \OpenCCK\Domain\Group\TalkLine($id, $line, is_string($user) ? $user : '', ($row['outsider'] ?? false) === true);
                $all = is_int($total) ? $total : $all;
            }
        }
        return [$lines, $all];
    }

    public function forget(string $messenger, string $chatId): void {
        $this->db->execute('DELETE FROM group_talk WHERE messenger = ? AND chat_id = ?', [$messenger, $chatId]);
    }
}
