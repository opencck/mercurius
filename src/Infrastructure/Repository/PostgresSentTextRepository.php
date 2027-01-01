<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\SentTextRepository;

final class PostgresSentTextRepository implements SentTextRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function put(string $messenger, string $chatId, string $messageId, string $text): void {
        $this->db->execute(
            'INSERT INTO sent_texts (messenger, chat_id, message_id, text) VALUES (?, ?, ?, ?)
             ON CONFLICT (messenger, chat_id, message_id) DO UPDATE SET text = excluded.text',
            [$messenger, $chatId, $messageId, $text],
        );
    }

    public function find(string $messenger, string $chatId, string $messageId): ?string {
        $row = $this->db->execute('SELECT text FROM sent_texts WHERE messenger = ? AND chat_id = ? AND message_id = ?', [$messenger, $chatId, $messageId])->fetchRow();
        $text = $row['text'] ?? null;
        return is_string($text) ? $text : null;
    }

    public function prune(int $days): void {
        $this->db->execute("DELETE FROM sent_texts WHERE created_at < now() - make_interval(days => ?)", [max(1, $days)]);
    }
}
