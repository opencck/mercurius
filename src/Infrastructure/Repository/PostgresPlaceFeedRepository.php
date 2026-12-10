<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresByteA;
use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use OpenCCK\Domain\Peer\PlaceFeedEntry;
use OpenCCK\Domain\Repository\PlaceFeedRepository;

/**
 * spec: brief/network.md#чтение-мест-агентами
 *
 * @psalm-import-type FeedFile from PlaceFeedEntry
 */
final class PostgresPlaceFeedRepository implements PlaceFeedRepository {
    private const COLUMNS = "id, user_id, messenger, chat_id, thread_id, message_id, author, name, text, reply_to, files::text AS files, to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS at";
    private const TIME = 'Y-m-d H:i:s.uP';

    public function __construct(private readonly PostgresLink $db) {}

    public function put(PlaceFeedEntry $entry): int {
        $row = $this->db->execute(
            'INSERT INTO place_feed (messenger, chat_id, thread_id, message_id, author, name, text, reply_to, files, created_at, user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?)
             ON CONFLICT (messenger, chat_id, message_id) DO UPDATE SET text = EXCLUDED.text, files = EXCLUDED.files
             RETURNING id',
            [$entry->messenger, $entry->chatId, $entry->threadId, $entry->messageId, $entry->author, $entry->name, $entry->text, $entry->replyTo,
                json_encode($entry->files, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), $entry->at->format(self::TIME), $entry->userId],
        )->fetchRow();
        return isset($row['id']) && is_int($row['id']) ? $row['id'] : 0;
    }

    public function edit(string $messenger, string $chatId, string $messageId, string $text): void {
        $this->db->execute('UPDATE place_feed SET text = ? WHERE messenger = ? AND chat_id = ? AND message_id = ?', [$text, $messenger, $chatId, $messageId]);
    }

    public function remove(string $messenger, string $chatId, string $messageId): void {
        $this->db->execute('DELETE FROM place_feed WHERE messenger = ? AND chat_id = ? AND message_id = ?', [$messenger, $chatId, $messageId]);
    }

    public function keep(int $entryId, int $fileNo, string $bytes): void {
        $this->db->execute(
            'INSERT INTO place_feed_files (entry_id, file_no, bytes) VALUES (?, ?, ?) ON CONFLICT (entry_id, file_no) DO UPDATE SET bytes = EXCLUDED.bytes',
            [$entryId, $fileNo, new PostgresByteA($bytes)],
        );
    }

    public function kept(int $entryId, int $fileNo): ?string {
        $row = $this->db->execute('SELECT bytes FROM place_feed_files WHERE entry_id = ? AND file_no = ?', [$entryId, $fileNo])->fetchRow();
        return isset($row['bytes']) && is_string($row['bytes']) ? $row['bytes'] : null;
    }

    public function find(int $id): ?PlaceFeedEntry {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM place_feed WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::entry($row);
    }

    public function message(string $messenger, string $chatId, string $messageId): ?PlaceFeedEntry {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM place_feed WHERE messenger = ? AND chat_id = ? AND message_id = ?', [$messenger, $chatId, $messageId])->fetchRow();
        return $row === null ? null : self::entry($row);
    }

    public function page(string $messenger, string $chatId, string $threadId, ?DateTimeImmutable $since, ?DateTimeImmutable $until, ?int $beforeId, int $limit): array {
        $entries = [];
        $rows = $this->db->execute(
            'SELECT * FROM (SELECT ' . self::COLUMNS . ', created_at AS sort_at FROM place_feed
               WHERE messenger = ? AND chat_id = ? AND (?::text = \'*\' OR thread_id = ?)
                 AND (?::timestamptz IS NULL OR created_at >= ?::timestamptz)
                 AND (?::timestamptz IS NULL OR created_at <= ?::timestamptz)
                 AND (?::bigint IS NULL OR id < ?::bigint)
               ORDER BY created_at DESC, id DESC LIMIT ?) newest ORDER BY sort_at, id',
            [$messenger, $chatId, $threadId, $threadId, $since?->format(self::TIME), $since?->format(self::TIME), $until?->format(self::TIME), $until?->format(self::TIME), $beforeId, $beforeId, max(1, $limit)],
        );
        foreach ($rows as $row) {
            $entries[] = self::entry($row);
        }
        return $entries;
    }

    public function prune(int $days): void {
        if ($days > 0) {
            $this->db->execute('DELETE FROM place_feed WHERE created_at < now() - make_interval(days => ?)', [$days]);
        }
    }

    /** @param array<string, mixed> $row */
    private static function entry(array $row): PlaceFeedEntry {
        $str = static fn(string $k): string => isset($row[$k]) && is_string($row[$k]) ? $row[$k] : '';
        $id = isset($row['id']) && is_int($row['id']) ? $row['id'] : 0;
        $reply = isset($row['reply_to']) && is_string($row['reply_to']) ? $row['reply_to'] : null;
        return new PlaceFeedEntry(
            $id,
            $str('messenger'),
            $str('chat_id'),
            $str('thread_id'),
            $str('message_id'),
            $str('author'),
            $str('name'),
            $str('text'),
            $reply,
            self::files($str('files')),
            new DateTimeImmutable($str('at') !== '' ? $str('at') : 'now'),
            $str('user_id'),
        );
    }

    /** @return list<FeedFile> */
    private static function files(string $json): array {
        /** @var mixed $decoded */
        $decoded = json_decode($json, true);
        $files = [];
        /** @var mixed $file */
        foreach (is_array($decoded) ? $decoded : [] as $file) {
            if (!is_array($file)) {
                continue;
            }
            $s = static fn(string $k): string => isset($file[$k]) && is_string($file[$k]) ? $file[$k] : '';
            $i = static fn(string $k): ?int => isset($file[$k]) && is_int($file[$k]) ? $file[$k] : null;
            $mime = $s('mime');
            $files[] = ['kind' => $s('kind'), 'name' => $s('name'), 'mime' => $mime !== '' ? $mime : null, 'size' => $i('size'), 'fileId' => $s('fileId'),
                'duration' => $i('duration'), 'width' => $i('width'), 'height' => $i('height'), 'kept' => ($file['kept'] ?? false) === true];
        }
        return $files;
    }
}
