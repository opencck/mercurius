<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use OpenCCK\Domain\Repository\AppChatMarkRepository;

/** spec: brief/client-app.md#отметки-чатов */
final class PostgresAppChatMarkRepository implements AppChatMarkRepository {
    private const TIME = 'Y-m-d H:i:s.uP';

    public function __construct(private readonly PostgresLink $db) {}

    public function of(int $memberId): array {
        $out = [];
        $rows = $this->db->execute(
            "SELECT chat, pinned, to_char(read_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') AS read_at
             FROM app_chat_marks WHERE member_id = ? ORDER BY chat LIMIT ?",
            [$memberId, self::MARKS_MAX * 2],
        );
        foreach ($rows as $row) {
            $chat = $row['chat'] ?? null;
            $read = $row['read_at'] ?? null;
            if (is_string($chat)) {
                $out[$chat] = ['readAt' => is_string($read) ? new DateTimeImmutable($read) : null, 'pinned' => ($row['pinned'] ?? false) === true];
            }
        }
        return $out;
    }

    public function read(int $memberId, string $chat, DateTimeImmutable $at): void {
        $this->db->execute(
            'INSERT INTO app_chat_marks (member_id, chat, read_at) VALUES (?, ?, ?::timestamptz)
             ON CONFLICT (member_id, chat) DO UPDATE SET read_at = EXCLUDED.read_at, updated_at = now()',
            [$memberId, $chat, $at->format(self::TIME)],
        );
        $this->evict($memberId, $chat);
    }

    public function seed(int $memberId, array $chats, DateTimeImmutable $at): void {
        if ($chats === []) {
            return;
        }
        $this->db->execute(
            'INSERT INTO app_chat_marks (member_id, chat, read_at)
             SELECT ?, c.chat, ?::timestamptz FROM unnest(?::text[]) WITH ORDINALITY AS c(chat, n)
             WHERE NOT EXISTS (SELECT 1 FROM app_chat_marks k WHERE k.member_id = ? AND k.chat = c.chat)
             ORDER BY c.n
             LIMIT GREATEST(0, ? - (SELECT count(*) FROM app_chat_marks WHERE member_id = ?))
             ON CONFLICT (member_id, chat) DO NOTHING',
            [$memberId, $at->format(self::TIME), array_slice(array_values(array_unique($chats)), 0, self::MARKS_MAX), $memberId, self::MARKS_MAX, $memberId],
        );
    }

    public function pin(int $memberId, string $chat, bool $pinned): bool {
        // a new pin is taken while the member has fewer than PINNED_MAX; one already pinned and an unpin always are
        $row = $this->db->execute(
            'INSERT INTO app_chat_marks (member_id, chat, pinned)
             SELECT ?, ?, ?::boolean
             WHERE NOT ?::boolean
                OR EXISTS (SELECT 1 FROM app_chat_marks WHERE member_id = ? AND chat = ? AND pinned)
                OR (SELECT count(*) FROM app_chat_marks WHERE member_id = ? AND pinned) < ?
             ON CONFLICT (member_id, chat) DO UPDATE SET pinned = EXCLUDED.pinned, updated_at = now()
             RETURNING 1 AS done',
            [$memberId, $chat, $pinned, $pinned, $memberId, $chat, $memberId, self::PINNED_MAX],
        )->fetchRow();
        if ($row === null) {
            return false;
        }
        $this->evict($memberId, $chat);
        return true;
    }

    public function forgetChat(string $chat): void {
        $this->db->execute('DELETE FROM app_chat_marks WHERE chat = ?', [$chat]);
    }

    public function forget(int $memberId, string $chat): void {
        $this->db->execute('DELETE FROM app_chat_marks WHERE member_id = ? AND chat = ?', [$memberId, $chat]);
    }

    /** Past MARKS_MAX the marks changed longest ago that are not pinned go, never the one just set. */
    private function evict(int $memberId, string $kept): void {
        $this->db->execute(
            'DELETE FROM app_chat_marks WHERE member_id = ? AND chat IN (
                 SELECT chat FROM app_chat_marks WHERE member_id = ? AND NOT pinned AND chat <> ?
                 ORDER BY updated_at, chat
                 LIMIT GREATEST(0, (SELECT count(*) FROM app_chat_marks WHERE member_id = ?) - ?))',
            [$memberId, $memberId, $kept, $memberId, self::MARKS_MAX],
        );
    }
}
