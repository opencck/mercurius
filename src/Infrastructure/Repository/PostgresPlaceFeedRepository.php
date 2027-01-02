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
    private const COLUMNS = "id, user_id, messenger, chat_id, thread_id, message_id, author, name, text, reply_to, files::text AS files, fixed, parts::text AS parts, to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS at";
    private const TIME = 'Y-m-d H:i:s.uP';

    public function __construct(private readonly PostgresLink $db) {}

    public function put(PlaceFeedEntry $entry): int {
        $row = $this->db->execute(
            'INSERT INTO place_feed (messenger, chat_id, thread_id, message_id, author, name, text, reply_to, files, created_at, user_id, fixed, parts)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?::jsonb)
             ON CONFLICT (messenger, chat_id, message_id) DO UPDATE SET text = EXCLUDED.text, files = EXCLUDED.files, fixed = place_feed.fixed OR EXCLUDED.fixed
             RETURNING id',
            [$entry->messenger, $entry->chatId, $entry->threadId, $entry->messageId, $entry->author, $entry->name, $entry->text, $entry->replyTo,
                json_encode($entry->files, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), $entry->at->format(self::TIME), $entry->userId,
                $entry->fixed, $entry->parts === null ? null : json_encode($entry->parts, JSON_THROW_ON_ERROR)],
        )->fetchRow();
        return isset($row['id']) && is_int($row['id']) ? $row['id'] : 0;
    }

    public function edit(string $messenger, string $chatId, string $messageId, string $text, bool $fixed = false): ?PlaceFeedEntry {
        // the entry comes back with the change: the live events of a place need no second query
        $row = $this->db->execute('UPDATE place_feed SET text = ?, fixed = fixed OR ? WHERE messenger = ? AND chat_id = ? AND message_id = ? RETURNING ' . self::COLUMNS, [$text, $fixed, $messenger, $chatId, $messageId])->fetchRow();
        return $row === null ? null : self::entry($row);
    }

    public function remove(string $messenger, string $chatId, string $messageId): ?PlaceFeedEntry {
        $row = $this->db->execute('DELETE FROM place_feed WHERE messenger = ? AND chat_id = ? AND message_id = ? RETURNING ' . self::COLUMNS, [$messenger, $chatId, $messageId])->fetchRow();
        return $row === null ? null : self::entry($row);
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

    public function release(int $entryId, int $fileNo): bool {
        // one statement: the copy and the mark of the entry go together or not at all
        return $this->db->execute(
            'WITH gone AS (DELETE FROM place_feed_files WHERE entry_id = ? AND file_no = ? RETURNING entry_id, file_no)
             UPDATE place_feed e SET files = jsonb_set(e.files, ARRAY[gone.file_no::text, \'kept\'], \'false\') FROM gone WHERE e.id = gone.entry_id RETURNING e.id',
            [$entryId, $fileNo],
        )->fetchRow() !== null;
    }

    public function bulky(int $over, int $afterEntry, int $afterNo, int $limit): array {
        $found = [];
        foreach ($this->db->execute(
            'SELECT f.entry_id, f.file_no, octet_length(f.bytes) AS size, extract(epoch FROM e.created_at)::bigint AS at, e.files -> f.file_no ->> \'name\' AS name
             FROM place_feed_files f JOIN place_feed e ON e.id = f.entry_id
             WHERE (f.entry_id, f.file_no) > (?, ?) AND octet_length(f.bytes) > ? ORDER BY f.entry_id, f.file_no LIMIT ?',
            [$afterEntry, $afterNo, $over, $limit],
        ) as $row) {
            [$entry, $no, $size, $at, $name] = [$row['entry_id'] ?? null, $row['file_no'] ?? null, $row['size'] ?? null, $row['at'] ?? null, $row['name'] ?? null];
            if (is_int($entry) && is_int($no) && is_int($size) && is_int($at)) {
                $found[] = ['entry' => $entry, 'no' => $no, 'size' => $size, 'at' => $at, 'name' => is_string($name) ? $name : 'file'];
            }
        }
        return $found;
    }

    public function weight(int $over): array {
        $row = $this->db->execute(
            'SELECT count(*)::bigint AS files, coalesce(sum(size), 0)::bigint AS bytes, count(*) FILTER (WHERE size > ?)::bigint AS over, coalesce(sum(size) FILTER (WHERE size > ?), 0)::bigint AS over_bytes
             FROM (SELECT octet_length(bytes) AS size FROM place_feed_files) s',
            [$over, $over],
        )->fetchRow();
        [$files, $bytes, $big, $bigBytes] = [$row['files'] ?? null, $row['bytes'] ?? null, $row['over'] ?? null, $row['over_bytes'] ?? null];
        return ['files' => is_int($files) ? $files : 0, 'bytes' => is_int($bytes) ? $bytes : 0, 'over' => is_int($big) ? $big : 0, 'overBytes' => is_int($bigBytes) ? $bigBytes : 0];
    }

    public function find(int $id): ?PlaceFeedEntry {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM place_feed WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::entry($row);
    }

    public function byMessage(string $messenger, string $chatId, string $threadId, string $messageId): ?PlaceFeedEntry {
        $row = $this->db->execute(
            'SELECT ' . self::COLUMNS . ' FROM place_feed
               WHERE messenger = ? AND chat_id = ? AND (?::text = \'*\' OR thread_id = ?) AND message_id = ? ORDER BY id DESC LIMIT 1',
            [$messenger, $chatId, $threadId, $threadId, $messageId],
        )->fetchRow();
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

    public function pageAfter(string $messenger, string $chatId, string $threadId, int $afterId, int $limit): array {
        $entries = [];
        $rows = $this->db->execute(
            'SELECT ' . self::COLUMNS . ' FROM place_feed
               WHERE messenger = ? AND chat_id = ? AND (?::text = \'*\' OR thread_id = ?) AND id > ?::bigint
               ORDER BY created_at, id LIMIT ?',
            [$messenger, $chatId, $threadId, $threadId, $afterId, max(1, $limit)],
        );
        foreach ($rows as $row) {
            $entries[] = self::entry($row);
        }
        return $entries;
    }

    public function activity(array $places, int $max): array {
        if ($places === []) {
            return [];
        }
        $out = array_fill_keys(array_map('strval', array_keys($places)), ['last' => null, 'unread' => 0]);
        $time = static fn(?DateTimeImmutable $at): string => $at === null ? '-infinity' : $at->format(self::TIME);
        // one query for the list; both counts walk the index (messenger, chat_id, thread_id, created_at) of each place
        $rows = $this->db->execute(
            "SELECT p.key,
                 (SELECT to_char(max(f.created_at) AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') FROM place_feed f
                   WHERE f.messenger = p.messenger AND f.chat_id = p.chat AND (p.thread = '*' OR f.thread_id = p.thread)) AS last,
                 (SELECT count(*) FROM (SELECT 1 FROM place_feed f
                   WHERE f.messenger = p.messenger AND f.chat_id = p.chat AND (p.thread = '*' OR f.thread_id = p.thread) AND f.created_at > p.since
                   LIMIT ?) x) AS n
             FROM unnest(?::text[], ?::text[], ?::text[], ?::text[], ?::timestamptz[]) AS p(key, messenger, chat, thread, since)",
            [
                $max,
                array_map('strval', array_keys($places)),
                array_values(array_map(static fn(array $p): string => $p['messenger'], $places)),
                array_values(array_map(static fn(array $p): string => $p['chatId'], $places)),
                array_values(array_map(static fn(array $p): string => $p['threadId'], $places)),
                array_values(array_map(static fn(array $p): string => $time($p['since']), $places)),
            ],
        );
        foreach ($rows as $row) {
            $key = $row['key'] ?? null;
            $last = $row['last'] ?? null;
            $n = $row['n'] ?? null;
            if (is_string($key)) {
                $out[$key] = ['last' => is_string($last) ? new DateTimeImmutable($last) : null, 'unread' => is_int($n) ? min($max, $n) : 0];
            }
        }
        return $out;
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
            ($row['fixed'] ?? false) === true,
            self::parts($row['parts'] ?? null),
        );
    }

    /** @return list<string>|null */
    private static function parts(mixed $json): ?array {
        /** @var mixed $decoded */
        $decoded = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($decoded)) {
            return null;
        }
        $parts = [];
        /** @var mixed $part */
        foreach ($decoded as $part) {
            if (is_string($part)) {
                $parts[] = $part;
            }
        }
        return $parts;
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
