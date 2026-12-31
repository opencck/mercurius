<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use DateTimeInterface;
use OpenCCK\Domain\Messenger\AppMessage;
use OpenCCK\Domain\Repository\AppMessageRepository;
use UnexpectedValueException;

/**
 * spec: brief/client-app.md#устройство-протокола
 */
final class PostgresAppMessageRepository implements AppMessageRepository {
    private const COLUMNS = 'id, chat_id, message_id, author, member_id, name, text, reply_to, buttons::text AS buttons,'
        . ' files::text AS files, extract(epoch FROM at)::bigint AS at, extract(epoch FROM edited_at)::bigint AS edited, quote';

    public function __construct(private readonly PostgresLink $db) {}

    public function add(AppMessage $message): void {
        $this->db->execute(
            'INSERT INTO app_messages (chat_id, message_id, author, member_id, name, text, reply_to, buttons, files, at, quote)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?::timestamptz, ?) ON CONFLICT (chat_id, message_id) DO NOTHING',
            [
                $message->chatId,
                $message->messageId,
                $message->author,
                $message->memberId,
                $message->name,
                $message->text,
                $message->replyTo,
                json_encode($message->buttons, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                json_encode($message->files, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                $message->at->format(DateTimeInterface::ATOM),
                $message->quote,
            ],
        );
    }

    public function edit(string $chatId, string $messageId, string $text, array $buttons, DateTimeImmutable $at): void {
        $this->db->execute(
            'UPDATE app_messages SET text = ?, buttons = ?::jsonb, edited_at = ?::timestamptz WHERE chat_id = ? AND message_id = ?',
            [$text, json_encode($buttons, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $at->format(DateTimeInterface::ATOM), $chatId, $messageId],
        );
    }

    public function transcribed(string $chatId, string $messageId, string $fileId, string $text): void {
        // the files keep their order; only the one with that id gets the text
        $this->db->execute(
            "UPDATE app_messages SET files = COALESCE((SELECT jsonb_agg(CASE WHEN f->>'file' = ? THEN f || jsonb_build_object('transcript', ?::text) ELSE f END ORDER BY o)"
            . ' FROM jsonb_array_elements(files) WITH ORDINALITY AS t(f, o)), files) WHERE chat_id = ? AND message_id = ?',
            [$fileId, $text, $chatId, $messageId],
        );
    }

    public function delete(string $chatId, string $messageId): void {
        $this->db->execute('DELETE FROM app_messages WHERE chat_id = ? AND message_id = ?', [$chatId, $messageId]);
    }

    public function toEnd(string $chatId, string $messageId): void {
        $this->db->execute("UPDATE app_messages SET id = nextval('app_messages_id_seq') WHERE chat_id = ? AND message_id = ?", [$chatId, $messageId]);
    }

    public function rowBefore(string $chatId, ?int $before, array $except = []): int {
        $row = $this->db->execute(
            'SELECT id FROM app_messages WHERE chat_id = ?' . ($before === null ? '' : ' AND id < ?')
            . ($except === [] ? '' : ' AND message_id NOT IN (' . implode(', ', array_fill(0, count($except), '?')) . ')') . ' ORDER BY id DESC LIMIT 1',
            [$chatId, ...($before === null ? [] : [$before]), ...$except],
        )->fetchRow();
        /** @var mixed $id */
        $id = $row['id'] ?? null;
        return is_int($id) ? $id : 0;
    }

    public function forget(string $chatId): void {
        $this->db->execute('DELETE FROM app_messages WHERE chat_id = ?', [$chatId]);
    }

    public function page(string $chatId, ?int $before, int $limit): array {
        $sql = 'SELECT ' . self::COLUMNS . ' FROM app_messages WHERE chat_id = ?'
            . ($before === null ? '' : ' AND id < ?') . ' ORDER BY id DESC LIMIT ' . max(1, $limit);
        $found = [];
        foreach ($this->db->execute($sql, $before === null ? [$chatId] : [$chatId, $before]) as $row) {
            $found[] = self::fromRow($row);
        }
        return $found;
    }

    public function pageAfter(string $chatId, int $after, int $limit): array {
        $found = [];
        foreach ($this->db->execute('SELECT ' . self::COLUMNS . ' FROM app_messages WHERE chat_id = ? AND id > ? ORDER BY id LIMIT ' . max(1, $limit), [$chatId, $after]) as $row) {
            $found[] = self::fromRow($row);
        }
        return $found;
    }

    public function message(string $chatId, string $messageId): ?AppMessage {
        foreach ($this->db->execute('SELECT ' . self::COLUMNS . ' FROM app_messages WHERE chat_id = ? AND message_id = ?', [$chatId, $messageId]) as $row) {
            return self::fromRow($row);
        }
        return null;
    }

    public function unread(int $memberId, array $since, int $max): array {
        if ($since === []) {
            return [];
        }
        $out = array_fill_keys(array_map('strval', array_keys($since)), 0);
        // one query for the list; each chat is counted only up to $max on the index (chat_id, at)
        $rows = $this->db->execute(
            "SELECT c.chat, (SELECT count(*) FROM (SELECT 1 FROM app_messages m
                 WHERE m.chat_id = c.chat AND m.at > c.read_at AND NOT (m.author = 'person' AND m.member_id IS NOT DISTINCT FROM ?::bigint)
                 LIMIT ?) x) AS n
             FROM unnest(?::text[], ?::timestamptz[]) AS c(chat, read_at)",
            [
                $memberId,
                $max,
                array_map('strval', array_keys($since)),
                array_map(static fn(?DateTimeImmutable $at): string => $at === null ? '-infinity' : $at->format('Y-m-d H:i:s.uP'), array_values($since)),
            ],
        );
        foreach ($rows as $row) {
            $chat = $row['chat'] ?? null;
            $n = $row['n'] ?? null;
            if (is_string($chat) && is_int($n)) {
                $out[$chat] = min($max, $n);
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function fromRow(array $row): AppMessage {
        // jsonb keeps the keys of an object in its own order: the rows and files are rebuilt in the order of the type
        $buttons = [];
        /** @var mixed $line */
        foreach (self::json($row, 'buttons') as $line) {
            $out = [];
            /** @var mixed $button */
            foreach (is_array($line) ? $line : [] as $button) {
                /** @var mixed $text */
                $text = is_array($button) ? ($button['text'] ?? null) : null;
                /** @var mixed $data */
                $data = is_array($button) ? ($button['data'] ?? null) : null;
                if (is_string($text) && is_string($data)) {
                    $out[] = ['text' => $text, 'data' => $data];
                }
            }
            $buttons[] = $out;
        }
        $files = [];
        /** @var mixed $file */
        foreach (self::json($row, 'files') as $file) {
            $kept = AppMessage::file($file);
            if ($kept !== null) {
                $files[] = $kept;
            }
        }
        return new AppMessage(
            self::int($row, 'id'),
            self::str($row, 'chat_id'),
            self::str($row, 'message_id'),
            self::str($row, 'author'),
            isset($row['member_id']) && is_int($row['member_id']) ? $row['member_id'] : null,
            self::str($row, 'name'),
            self::str($row, 'text'),
            isset($row['reply_to']) && is_string($row['reply_to']) ? $row['reply_to'] : null,
            $buttons,
            $files,
            new DateTimeImmutable('@' . self::int($row, 'at')),
            isset($row['edited']) && is_int($row['edited']) ? new DateTimeImmutable('@' . $row['edited']) : null,
            isset($row['quote']) && is_string($row['quote']) ? $row['quote'] : null,
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return list<mixed>
     */
    private static function json(array $row, string $key): array {
        /** @var mixed $decoded */
        $decoded = json_decode(self::str($row, $key), true, 16, JSON_THROW_ON_ERROR);
        return is_array($decoded) ? array_values($decoded) : [];
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $key): int {
        $value = $row[$key] ?? null;
        if (!is_int($value)) {
            throw new UnexpectedValueException(sprintf('Malformed app message row: %s', $key));
        }
        return $value;
    }

    /** @param array<string, mixed> $row */
    private static function str(array $row, string $key): string {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf('Malformed app message row: %s', $key));
        }
        return $value;
    }
}
