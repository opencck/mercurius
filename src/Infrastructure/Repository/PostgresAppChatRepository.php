<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use DateTimeInterface;
use DomainException;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Domain\Repository\AppChatRepository;
use UnexpectedValueException;

/**
 * spec: brief/client-app.md#чаты-клиентского-приложения
 */
final class PostgresAppChatRepository implements AppChatRepository {
    private const CHAT = 'c.id, c.kind, c.project_id, c.creator_id, c.title, c.mention_only,'
        . ' extract(epoch FROM c.archived_at)::bigint AS archived, extract(epoch FROM c.last_message_at)::bigint AS last';
    private const ORDER = ' ORDER BY c.last_message_at DESC NULLS LAST, c.id DESC LIMIT ' . self::LIST_LIMIT;

    public function __construct(private readonly PostgresLink $db) {}

    public function create(string $kind, ?int $projectId, int $creatorId, string $title): AppChat {
        AppChat::check($kind, $projectId);
        $title = AppChat::title($title);
        $tx = $this->db->beginTransaction();
        try {
            $row = $tx->execute(
                'INSERT INTO app_chats AS c (kind, project_id, creator_id, title) VALUES (?, ?, ?, ?) RETURNING ' . self::CHAT,
                [$kind, $projectId, $creatorId, $title],
            )->fetchRow();
            $chat = self::chat($row ?? throw new UnexpectedValueException('App chat was not created'));
            $tx->execute('INSERT INTO app_chat_members (chat_id, member_id) VALUES (?, ?)', [$chat->id, $creatorId]);
            $tx->commit();
            return $chat;
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    public function find(int $id): ?AppChat {
        $row = $this->db->execute('SELECT ' . self::CHAT . ' FROM app_chats c WHERE c.id = ?', [$id])->fetchRow();
        return $row === null ? null : self::chat($row);
    }

    public function ofMember(int $memberId, bool $archived = false): array {
        return $this->list(
            'SELECT ' . self::CHAT . ' FROM app_chats c WHERE (c.archived_at IS NOT NULL) = ?'
            . " AND (CASE WHEN c.kind = 'private' THEN c.creator_id = ?"
            . ' ELSE EXISTS (SELECT 1 FROM app_chat_members m WHERE m.chat_id = c.id AND m.member_id = ?) END)' . self::ORDER,
            [$archived, $memberId, $memberId],
        );
    }

    public function ofProject(int $projectId): array {
        return $this->list('SELECT ' . self::CHAT . ' FROM app_chats c WHERE c.project_id = ?' . self::ORDER, [$projectId]);
    }

    public function members(int $chatId): array {
        $found = [];
        foreach ($this->db->execute('SELECT member_id FROM app_chat_members WHERE chat_id = ? ORDER BY joined_at, member_id', [$chatId]) as $row) {
            $found[] = self::int($row, 'member_id');
        }
        return $found;
    }

    public function join(int $chatId, int $memberId): void {
        // one statement keeps the shape of a chat and the bound on its members: a private chat takes only its
        // creator, a shared one up to AppChat::MAX_MEMBERS
        $added = $this->db->execute(
            "INSERT INTO app_chat_members (chat_id, member_id) SELECT c.id, ? FROM app_chats c WHERE c.id = ?
             AND (c.kind = 'shared' OR c.creator_id = ?) AND (SELECT count(*) FROM app_chat_members m WHERE m.chat_id = c.id) < ?
             ON CONFLICT DO NOTHING",
            [$memberId, $chatId, $memberId, AppChat::MAX_MEMBERS],
        )->getRowCount();
        if ($added > 0) {
            return;
        }
        $row = $this->db->execute(
            'SELECT EXISTS (SELECT 1 FROM app_chat_members WHERE chat_id = c.id AND member_id = ?) AS joined FROM app_chats c WHERE c.id = ?',
            [$memberId, $chatId],
        )->fetchRow();
        if ($row !== null && ($row['joined'] ?? null) !== true) {
            throw new DomainException('The chat takes no more members');
        }
    }

    public function leave(int $chatId, int $memberId): void {
        $this->db->execute('DELETE FROM app_chat_members WHERE chat_id = ? AND member_id = ?', [$chatId, $memberId]);
    }

    public function rename(int $id, string $title): void {
        $this->db->execute('UPDATE app_chats SET title = ? WHERE id = ?', [AppChat::title($title), $id]);
    }

    public function archive(int $id, bool $archived): void {
        $this->db->execute(
            'UPDATE app_chats SET archived_at = CASE WHEN ? THEN coalesce(archived_at, now()) END WHERE id = ?',
            [$archived, $id],
        );
    }

    public function delete(int $id): void {
        $this->db->execute('DELETE FROM app_chats WHERE id = ?', [$id]);
    }

    public function share(int $id): bool {
        // the creator is a member from the creation; the second statement keeps it so for whatever happened since
        $row = $this->db->execute(
            "WITH shared AS (
                UPDATE app_chats SET kind = 'shared' WHERE id = ? AND kind = 'private' AND project_id IS NOT NULL RETURNING id, creator_id
             ), joined AS (
                INSERT INTO app_chat_members (chat_id, member_id) SELECT id, creator_id FROM shared ON CONFLICT DO NOTHING
             )
             SELECT id FROM shared",
            [$id],
        )->fetchRow();
        return $row !== null;
    }

    public function touch(int $id, DateTimeImmutable $at): void {
        $this->db->execute(
            'UPDATE app_chats SET last_message_at = greatest(last_message_at, ?::timestamptz) WHERE id = ?',
            [$at->format(DateTimeInterface::ATOM), $id],
        );
    }

    public function setMentionOnly(int $id, bool $on): void {
        $this->db->execute('UPDATE app_chats SET mention_only = ? WHERE id = ?', [$on, $id]);
    }

    public function countOfMember(int $memberId): int {
        return $this->count('SELECT count(*) AS n FROM app_chats WHERE creator_id = ?', $memberId);
    }

    public function countOfProject(int $projectId): int {
        return $this->count('SELECT count(*) AS n FROM app_chats WHERE project_id = ?', $projectId);
    }

    public function countByKind(): array {
        $out = [];
        foreach ($this->db->execute('SELECT kind, count(*) AS n FROM app_chats GROUP BY kind') as $row) {
            $kind = $row['kind'] ?? null;
            $n = $row['n'] ?? null;
            if (is_string($kind) && is_int($n)) {
                $out[$kind] = $n;
            }
        }
        return $out;
    }

    /**
     * @param list<mixed> $params
     * @return list<AppChat>
     */
    private function list(string $sql, array $params): array {
        $found = [];
        foreach ($this->db->execute($sql, $params) as $row) {
            $found[] = self::chat($row);
        }
        return $found;
    }

    private function count(string $sql, int $id): int {
        return self::int($this->db->execute($sql, [$id])->fetchRow() ?? [], 'n');
    }

    /** @param array<string, mixed> $row */
    private static function chat(array $row): AppChat {
        return new AppChat(
            self::int($row, 'id'),
            self::str($row, 'kind'),
            isset($row['project_id']) && is_int($row['project_id']) ? $row['project_id'] : null,
            self::int($row, 'creator_id'),
            self::str($row, 'title'),
            ($row['mention_only'] ?? null) === true,
            self::time($row, 'archived'),
            self::time($row, 'last'),
        );
    }

    /** @param array<string, mixed> $row */
    private static function time(array $row, string $key): ?DateTimeImmutable {
        return isset($row[$key]) && is_int($row[$key]) ? new DateTimeImmutable('@' . $row[$key]) : null;
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $key): int {
        $value = $row[$key] ?? null;
        if (!is_int($value)) {
            throw new UnexpectedValueException(sprintf('Malformed app chat row: %s', $key));
        }
        return $value;
    }

    /** @param array<string, mixed> $row */
    private static function str(array $row, string $key): string {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf('Malformed app chat row: %s', $key));
        }
        return $value;
    }
}
