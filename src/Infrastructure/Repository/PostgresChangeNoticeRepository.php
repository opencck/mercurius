<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Agent\ChangeNotice;
use OpenCCK\Domain\Repository\ChangeNoticeRepository;

/** spec: brief/agent-loop.md#объявления-изменений */
final class PostgresChangeNoticeRepository implements ChangeNoticeRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function find(int $conversationId, int $memberId, string $kind): ?ChangeNotice {
        $row = $this->db->execute(
            'SELECT told::text AS told, message_id FROM change_notices WHERE conversation_id = ? AND member_id = ? AND kind = ?',
            [$conversationId, $memberId, $kind],
        )->fetchRow();
        $json = $row['told'] ?? null;
        $messageId = $row['message_id'] ?? null;
        if (!is_string($json) || !is_int($messageId)) {
            return null;
        }
        /** @var mixed $told */
        $told = json_decode($json, true);
        $known = [];
        /** @var mixed $print */
        foreach (is_array($told) ? $told : [] as $key => $print) {
            if (is_string($print)) {
                $known[(string) $key] = $print;
            }
        }
        /** @var array<string, string> $known */
        return new ChangeNotice($kind, $known, $messageId);
    }

    public function save(int $conversationId, int $memberId, ChangeNotice $notice): void {
        $this->db->execute(
            'INSERT INTO change_notices (conversation_id, member_id, kind, told, message_id) VALUES (?, ?, ?, ?::jsonb, ?)
             ON CONFLICT (conversation_id, member_id, kind) DO UPDATE SET told = excluded.told, message_id = excluded.message_id, updated_at = now()',
            [$conversationId, $memberId, $notice->kind, json_encode((object) $notice->told, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $notice->messageId],
        );
    }
}
