<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use OpenCCK\Domain\Repository\DaemonQuestionRepository;

/** spec: brief/agent-loop.md#точка-входа-служб */
final class PostgresDaemonQuestionRepository implements DaemonQuestionRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function ask(int $daemonId, string $messenger, string $chatId, string $threadId, string $text, ?DateTimeImmutable $deadline): int {
        $row = $this->db->execute(
            'INSERT INTO daemon_questions (daemon_id, messenger, chat_id, thread_id, text, deadline) VALUES (?, ?, ?, ?, ?, to_timestamp(?)) RETURNING id',
            [$daemonId, $messenger, $chatId, $threadId, $text, $deadline?->getTimestamp()],
        )->fetchRow();
        return isset($row['id']) && is_int($row['id']) ? $row['id'] : 0;
    }

    public function setMessage(int $id, string $messageId): void {
        $this->db->execute('UPDATE daemon_questions SET message_id = ? WHERE id = ?', [$messageId, $id]);
    }

    public function find(int $id): ?array {
        $row = $this->db->execute('SELECT id, daemon_id, status, answer FROM daemon_questions WHERE id = ?', [$id])->fetchRow();
        $key = $row['id'] ?? null;
        $daemon = $row['daemon_id'] ?? null;
        $status = $row['status'] ?? null;
        $answer = $row['answer'] ?? null;
        if (!is_int($key) || !is_int($daemon) || !is_string($status) || !is_string($answer)) {
            return null;
        }
        return ['id' => $key, 'daemon' => $daemon, 'status' => $status, 'answer' => $answer];
    }

    public function openFor(string $chatId, string $messageId): ?int {
        $row = $this->db->execute("SELECT id FROM daemon_questions WHERE message_id = ? AND (chat_id = ? OR chat_id LIKE ('%:' || ?)) AND status = 'open' ORDER BY id DESC LIMIT 1", [$messageId, $chatId, $chatId])->fetchRow();
        return isset($row['id']) && is_int($row['id']) ? $row['id'] : null;
    }

    public function answer(int $id, string $answer, ?int $by): bool {
        return $this->db->execute("UPDATE daemon_questions SET status = 'answered', answer = ?, answered_by = ? WHERE id = ? AND status = 'open' RETURNING id", [$answer, $by, $id])->fetchRow() !== null;
    }

    public function expire(DateTimeImmutable $now): int {
        $gone = 0;
        foreach ($this->db->execute("UPDATE daemon_questions SET status = 'expired' WHERE status = 'open' AND deadline IS NOT NULL AND deadline <= to_timestamp(?) RETURNING id", [$now->getTimestamp()]) as $_) {
            $gone++;
        }
        return $gone;
    }
}
