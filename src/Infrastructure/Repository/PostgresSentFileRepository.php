<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Agent\SentFile;
use OpenCCK\Domain\Repository\SentFileRepository;

final class PostgresSentFileRepository implements SentFileRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function save(SentFile $file): void {
        $this->db->execute(
            'INSERT INTO sent_files (chat_id, message_id, holder, path, size, modified) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (chat_id, message_id) DO UPDATE SET holder = excluded.holder, path = excluded.path, size = excluded.size, modified = excluded.modified, sent_at = now()',
            [$file->chatId, $file->messageId, $file->holder, $file->path, $file->size, $file->modified],
        );
    }

    public function find(string $chatId, string $messageId): ?SentFile {
        $row = $this->db->execute('SELECT holder, path, size, modified FROM sent_files WHERE chat_id = ? AND message_id = ?', [$chatId, $messageId])->fetchRow();
        $holder = $row['holder'] ?? null;
        $path = $row['path'] ?? null;
        $size = $row['size'] ?? null;
        $modified = $row['modified'] ?? null;
        return is_int($holder) && is_string($path) && is_int($size) && is_int($modified) ? new SentFile($chatId, $messageId, $holder, $path, $size, $modified) : null;
    }

    public function expire(int $days): void {
        $this->db->execute('DELETE FROM sent_files WHERE sent_at <= now() - make_interval(days => ?)', [$days]);
    }
}
