<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use OpenCCK\Domain\Relay\MessageRelay;
use OpenCCK\Domain\Repository\MessageRelayRepository;

final class PostgresMessageRelayRepository implements MessageRelayRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function create(string $messenger, string $recipientChatId, int $recipientMemberId, int $originConversationId, int $originMemberId, ?int $originRunId, string $question, ?string $messageId = null, bool $expectsReply = true, bool $trusted = false): int {
        // the same person asked again from the same conversation: the new question replaces the old one
        !$expectsReply || $this->db->execute(
            'UPDATE message_relays SET answered_at = now() WHERE messenger = ? AND recipient_chat_id = ? AND origin_conversation_id = ? AND answered_at IS NULL',
            [$messenger, $recipientChatId, $originConversationId],
        );
        /** @var array<string, mixed>|null $row */
        $row = $this->db->execute(
            'INSERT INTO message_relays (messenger, recipient_chat_id, recipient_member_id, origin_conversation_id, origin_member_id, origin_run_id, question, message_id, expects_reply, trusted, answered_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CASE WHEN ? THEN NULL ELSE now() END) RETURNING id',
            [$messenger, $recipientChatId, $recipientMemberId, $originConversationId, $originMemberId, $originRunId, $question, $messageId, $expectsReply, $trusted, $expectsReply],
        )->fetchRow();
        return $row === null ? 0 : self::int($row, 'id');
    }

    public function takeOpen(string $messenger, string $recipientChatId, DateTimeImmutable $since, ?string $quoted = null): ?MessageRelay {
        // one statement: two messages arriving at once cannot take the same question
        /** @var array<string, mixed>|null $row */
        $row = $this->db->execute(
            'UPDATE message_relays SET answered_at = now()
             WHERE id = (SELECT id FROM message_relays WHERE messenger = ? AND recipient_chat_id = ? AND answered_at IS NULL AND created_at >= ?
                           AND (?::text IS NULL OR message_id IS NULL OR message_id = ?)
                         ORDER BY (message_id IS NOT DISTINCT FROM ?) DESC, id LIMIT 1 FOR UPDATE SKIP LOCKED)
             RETURNING ' . self::COLUMNS,
            [$messenger, $recipientChatId, $since->format('Y-m-d H:i:sP'), $quoted, $quoted, $quoted],
        )->fetchRow();
        return $row === null ? null : self::relay($row);
    }

    private const COLUMNS = 'id, messenger, recipient_chat_id, recipient_member_id, origin_conversation_id, origin_member_id, origin_run_id, question, message_id, trusted, extract(epoch FROM created_at)::bigint AS created';

    public function takeUntold(string $messenger, string $recipientChatId, int $recipientMemberId, DateTimeImmutable $since, int $limit): array {
        $found = [];
        foreach ($this->db->execute(
            'WITH told AS (UPDATE message_relays SET told_at = now() WHERE messenger = ? AND recipient_chat_id = ? AND recipient_member_id = ? AND NOT expects_reply AND told_at IS NULL RETURNING *)
             SELECT ' . self::COLUMNS . ' FROM told WHERE created_at >= ? ORDER BY id DESC LIMIT ?',
            [$messenger, $recipientChatId, $recipientMemberId, $since->format('Y-m-d H:i:sP'), $limit],
        ) as $row) {
            array_unshift($found, self::relay($row));
        }
        return $found;
    }

    public function tell(string $messenger, string $recipientChatId, string $messageId): bool {
        return $this->db->execute(
            'UPDATE message_relays SET told_at = coalesce(told_at, now()) WHERE messenger = ? AND recipient_chat_id = ? AND message_id = ? RETURNING id',
            [$messenger, $recipientChatId, $messageId],
        )->fetchRow() !== null;
    }

    public function prune(int $days): void {
        $this->db->execute('DELETE FROM message_relays WHERE created_at < now() - make_interval(days => ?)', [$days]);
    }

    /** @param array<string, mixed> $row */
    private static function relay(array $row): MessageRelay {
        return new MessageRelay(
            self::int($row, 'id'),
            self::str($row, 'messenger'),
            self::str($row, 'recipient_chat_id'),
            self::int($row, 'recipient_member_id'),
            self::int($row, 'origin_conversation_id'),
            self::int($row, 'origin_member_id'),
            isset($row['origin_run_id']) ? self::int($row, 'origin_run_id') : null,
            self::str($row, 'question'),
            isset($row['message_id']) ? self::str($row, 'message_id') : null,
            ($row['trusted'] ?? false) === true,
            new DateTimeImmutable(sprintf('@%d', self::int($row, 'created'))),
        );
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $key): int {
        /** @var mixed $value */
        $value = $row[$key] ?? null;
        return is_int($value) ? $value : (is_string($value) && is_numeric($value) ? (int) $value : 0);
    }

    /** @param array<string, mixed> $row */
    private static function str(array $row, string $key): string {
        /** @var mixed $value */
        $value = $row[$key] ?? null;
        return is_string($value) ? $value : '';
    }
}
