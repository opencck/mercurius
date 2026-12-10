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
 * spec: brief/client-app.md#протокол-клиентского-приложения
 */
final class PostgresAppMessageRepository implements AppMessageRepository {
    private const COLUMNS = 'id, chat_id, message_id, author, member_id, name, text, reply_to, buttons::text AS buttons,'
        . ' files::text AS files, extract(epoch FROM at)::bigint AS at, extract(epoch FROM edited_at)::bigint AS edited';

    public function __construct(private readonly PostgresLink $db) {}

    public function add(AppMessage $message): void {
        $this->db->execute(
            'INSERT INTO app_messages (chat_id, message_id, author, member_id, name, text, reply_to, buttons, files, at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?::timestamptz) ON CONFLICT (chat_id, message_id) DO NOTHING',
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
            ],
        );
    }

    public function edit(string $chatId, string $messageId, string $text, array $buttons, DateTimeImmutable $at): void {
        $this->db->execute(
            'UPDATE app_messages SET text = ?, buttons = ?::jsonb, edited_at = ?::timestamptz WHERE chat_id = ? AND message_id = ?',
            [$text, json_encode($buttons, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $at->format(DateTimeInterface::ATOM), $chatId, $messageId],
        );
    }

    public function delete(string $chatId, string $messageId): void {
        $this->db->execute('DELETE FROM app_messages WHERE chat_id = ? AND message_id = ?', [$chatId, $messageId]);
    }

    public function forget(string $chatId): void {
        $this->db->execute('DELETE FROM app_messages WHERE chat_id = ?', [$chatId]);
    }

    public function page(string $chatId, ?int $before, int $limit): array {
        $sql = 'SELECT ' . self::COLUMNS . ' FROM app_messages WHERE chat_id = ?'
            . ($before === null ? '' : ' AND id < ?') . ' ORDER BY id DESC LIMIT ' . max(1, $limit);
        $found = [];
        foreach ($this->db->execute($sql, $before === null ? [$chatId] : [$chatId, $before]) as $row) {
            $found[] = self::message($row);
        }
        return $found;
    }

    /** @param array<string, mixed> $row */
    private static function message(array $row): AppMessage {
        /** @var list<list<array{text: string, data: string}>> $buttons */
        $buttons = self::json($row, 'buttons');
        /** @var list<array{name: string, mime: ?string, size: int}> $files */
        $files = self::json($row, 'files');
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
