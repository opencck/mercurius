<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use Amp\Sql\SqlQueryError;
use DateTimeImmutable;
use DomainException;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Repository\ProjectRepository;
use UnexpectedValueException;

use function Mercurius\I18n\t;

final class PostgresProjectRepository implements ProjectRepository {
    private const PROJECT = 'id, name, goal, status, brief, extract(epoch FROM updated_at)::bigint AS updated, owner_id, skill';

    public function __construct(private readonly PostgresLink $db) {}

    /** @var (\Closure(): void)|null */
    private ?\Closure $watcher = null;

    /** @param \Closure(): void $watcher told when the list of projects somebody sees changed: the names, who sees them, which there are */
    public function watch(\Closure $watcher): void {
        $this->watcher = $watcher;
    }

    private function changed(): void {
        if ($this->watcher !== null) {
            ($this->watcher)();
        }
    }

    public function create(string $name, string $goal, ?int $ownerId = null): Project {
        $row = $this->db->execute('SELECT id FROM projects WHERE coalesce(owner_id, 0) = ? AND lower(name) = lower(?)', [$ownerId ?? 0, $name])->fetchRow();
        if ($row !== null) {
            throw new DomainException(sprintf(t('repository.postgres_project.proekt_uzhe_est'), $name));
        }
        try {
            $row = $this->db->execute('INSERT INTO projects (name, goal, owner_id) VALUES (?, ?, ?) RETURNING ' . self::PROJECT, [$name, $goal, $ownerId])->fetchRow();
        } catch (SqlQueryError) {
            throw new DomainException(sprintf(t('repository.postgres_project.proekt_uzhe_est'), $name));
        }
        $this->changed();
        return self::project($row ?? throw new UnexpectedValueException('Project was not created'));
    }

    public function rename(int $id, string $name): ?Project {
        $taken = $this->db->execute(
            'SELECT 1 FROM projects WHERE id <> ? AND lower(name) = lower(?) AND coalesce(owner_id, 0) = (SELECT coalesce(owner_id, 0) FROM projects WHERE id = ?)',
            [$id, $name, $id],
        )->fetchRow();
        if ($taken !== null) {
            throw new DomainException(sprintf(t('repository.postgres_project.proekt_uzhe_est'), $name));
        }
        try {
            $row = $this->db->execute('UPDATE projects SET name = ?, updated_at = now() WHERE id = ? RETURNING ' . self::PROJECT, [$name, $id])->fetchRow();
        } catch (SqlQueryError) {
            throw new DomainException(sprintf(t('repository.postgres_project.proekt_uzhe_est'), $name));
        }
        $this->changed();
        return $row === null ? null : self::project($row);
    }

    public function find(int $id): ?Project {
        $row = $this->db->execute('SELECT ' . self::PROJECT . ' FROM projects WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::project($row);
    }

    public function byName(string $name, ?int $for = null): ?Project {
        $row = $this->db->execute(
            'SELECT ' . self::PROJECT . ' FROM projects WHERE lower(name) = lower(?) AND (?::bigint IS NULL OR owner_id = ?'
            . ' OR id IN (SELECT project_id FROM project_members WHERE member_id = ?))'
            . ' ORDER BY CASE WHEN ?::bigint IS NULL THEN owner_id IS NOT NULL ELSE owner_id IS DISTINCT FROM ? END, id LIMIT 1',
            [$name, $for, $for, $for, $for, $for],
        )->fetchRow();
        return $row === null ? null : self::project($row);
    }

    public function all(int $limit, ?int $for = null): array {
        $found = [];
        foreach ($this->db->execute("SELECT " . self::PROJECT . " FROM projects WHERE ?::bigint IS NULL OR owner_id = ? OR id IN (SELECT project_id FROM project_members WHERE member_id = ?) ORDER BY status <> 'active', lower(name) LIMIT ?", [$for, $for, $for, $limit]) as $row) {
            $found[] = self::project($row);
        }
        return $found;
    }

    public function setProjectOwner(int $projectId, ?int $ownerId): ?Project {
        $name = $this->find($projectId)?->name;
        if ($name === null) {
            return null;
        }
        $taken = $this->db->execute('SELECT 1 FROM projects WHERE id <> ? AND lower(name) = lower(?) AND coalesce(owner_id, 0) = ?', [$projectId, $name, $ownerId ?? 0])->fetchRow();
        if ($taken !== null) {
            throw new DomainException(sprintf(t('repository.postgres_project.proekt_uzhe_est'), $name));
        }
        $row = $this->db->execute('UPDATE projects SET owner_id = ?, updated_at = now() WHERE id = ? RETURNING ' . self::PROJECT, [$ownerId, $projectId])->fetchRow();
        if ($ownerId !== null) {
            $this->unshare($projectId, $ownerId);
        }
        $this->changed();
        return $row === null ? null : self::project($row);
    }

    public function isEmpty(int $projectId): bool {
        $row = $this->db->execute(
            "SELECT 1 FROM projects p WHERE p.id = ? AND p.goal = '' AND p.brief = '' AND p.skill = ''",
            [$projectId],
        )->fetchRow();
        return $row !== null;
    }

    public function absorb(int $projectId, int $emptyId): void {
        $this->db->execute('UPDATE project_places SET project_id = ?, updated_at = now() WHERE project_id = ?', [$projectId, $emptyId]);
        $this->db->execute('DELETE FROM projects WHERE id = ?', [$emptyId]);
        $this->changed();
    }

    public function delete(int $projectId): bool {
        // the tables of a project refer to it with ON DELETE CASCADE
        $deleted = $this->db->execute('DELETE FROM projects WHERE id = ?', [$projectId])->getRowCount() > 0;
        $this->changed();
        return $deleted;
    }

    private const TRANSFER = 'id, project_id, from_id, to_id, status';

    public function offer(int $projectId, ?int $fromId, ?int $toId): \OpenCCK\Domain\Project\ProjectTransfer {
        $this->db->execute("UPDATE project_transfers SET status = 'cancelled', decided_at = now() WHERE project_id = ? AND status = 'pending'", [$projectId]);
        $row = $this->db->execute('INSERT INTO project_transfers (project_id, from_id, to_id) VALUES (?, ?, ?) RETURNING ' . self::TRANSFER, [$projectId, $fromId, $toId])->fetchRow();
        return self::transferOf($row ?? throw new UnexpectedValueException('The offer was not kept'));
    }

    public function transfer(int $id): ?\OpenCCK\Domain\Project\ProjectTransfer {
        $row = $this->db->execute('SELECT ' . self::TRANSFER . ' FROM project_transfers WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::transferOf($row);
    }

    public function offersTo(?int $toId): array {
        $found = [];
        foreach ($this->db->execute("SELECT " . self::TRANSFER . " FROM project_transfers WHERE status = 'pending' AND coalesce(to_id, 0) = ? ORDER BY id", [$toId ?? 0]) as $row) {
            $found[] = self::transferOf($row);
        }
        return $found;
    }

    public function settle(int $transferId, string $status): bool {
        return $this->db->execute("UPDATE project_transfers SET status = ?, decided_at = now() WHERE id = ? AND status = 'pending'", [$status, $transferId])->getRowCount() > 0;
    }

    /** @param array<string, mixed> $row */
    private static function transferOf(array $row): \OpenCCK\Domain\Project\ProjectTransfer {
        return new \OpenCCK\Domain\Project\ProjectTransfer(
            self::int($row, 'id'),
            self::int($row, 'project_id'),
            $row['from_id'] === null ? null : self::int($row, 'from_id'),
            $row['to_id'] === null ? null : self::int($row, 'to_id'),
            self::str($row, 'status'),
        );
    }

    public function share(int $projectId, int $memberId, string $access, ?int $by): void {
        $this->db->execute(
            'INSERT INTO project_members (project_id, member_id, access, granted_by) VALUES (?, ?, ?, ?)'
            . ' ON CONFLICT (project_id, member_id) DO UPDATE SET access = EXCLUDED.access, granted_by = EXCLUDED.granted_by',
            [$projectId, $memberId, $access, $by],
        );
        $this->changed();
    }

    public function unshare(int $projectId, int $memberId): bool {
        $taken = $this->db->execute('DELETE FROM project_members WHERE project_id = ? AND member_id = ?', [$projectId, $memberId])->getRowCount() > 0;
        $this->changed();
        return $taken;
    }

    public function memberLevel(int $projectId, int $memberId): ?string {
        $row = $this->db->execute('SELECT access FROM project_members WHERE project_id = ? AND member_id = ?', [$projectId, $memberId])->fetchRow();
        return $row === null ? null : self::str($row, 'access');
    }

    public function members(int $projectId): array {
        $found = [];
        foreach ($this->db->execute('SELECT member_id, access FROM project_members WHERE project_id = ? ORDER BY created_at, member_id', [$projectId]) as $row) {
            $found[] = ['memberId' => self::int($row, 'member_id'), 'access' => self::str($row, 'access')];
        }
        return $found;
    }

    public function update(int $id, ?string $goal, ?string $status, ?string $brief): ?Project {
        $row = $this->db->execute(
            'UPDATE projects SET goal = coalesce(?, goal), status = coalesce(?, status), brief = coalesce(?, brief), updated_at = now() WHERE id = ? RETURNING ' . self::PROJECT,
            [$goal, $status, $brief, $id],
        )->fetchRow();
        return $row === null ? null : self::project($row);
    }

    public function relation(int $projectId, int $memberId): ?string {
        $row = $this->db->execute('SELECT text FROM project_relations WHERE project_id = ? AND member_id = ?', [$projectId, $memberId])->fetchRow();
        $text = $row['text'] ?? null;
        return is_string($text) ? $text : null;
    }

    public function setRelation(int $projectId, int $memberId, string $text): void {
        $this->db->execute(
            'INSERT INTO project_relations (project_id, member_id, text) VALUES (?, ?, ?)
             ON CONFLICT (project_id, member_id) DO UPDATE SET text = excluded.text, updated_at = now()',
            [$projectId, $memberId, $text],
        );
    }

    public function active(string $messenger, string $chatId, string $threadId = ''): ?Project {
        $threadId = \OpenCCK\App\Service\PlaceKind::placeThread($chatId, $threadId);
        // spec: brief/members.md#контекст-беседы-в-личном-чате — a private chat works in the project of its open
        //       conversation first; a group and a topic only by the binding of the chat
        if (!\OpenCCK\App\Service\PlaceKind::shared($chatId, $threadId)) {
            $row = $this->db->execute(
                "SELECT p.id, p.name, p.goal, p.status, p.brief, extract(epoch FROM p.updated_at)::bigint AS updated, p.owner_id, p.skill
                 FROM conversations c JOIN projects p ON c.context = 'project:' || p.id
                 WHERE c.messenger = ? AND c.chat_id = ? AND c.thread_id = '' AND c.closed_at IS NULL",
                [$messenger, $chatId],
            )->fetchRow();
            if ($row !== null) {
                return self::project($row);
            }
        }
        return $this->boundTo($messenger, $chatId, $threadId);
    }

    public function boundTo(string $messenger, string $chatId, string $threadId = ''): ?Project {
        $threadId = \OpenCCK\App\Service\PlaceKind::placeThread($chatId, $threadId);
        // owner_id too: without it a member's own project looked like the owner's and was hidden from them
        $row = $this->db->execute(
            'SELECT p.id, p.name, p.goal, p.status, p.brief, extract(epoch FROM p.updated_at)::bigint AS updated, p.owner_id, p.skill
             FROM project_places c JOIN projects p ON p.id = c.project_id WHERE c.messenger = ? AND c.chat_id = ? AND c.thread_id = ?',
            [$messenger, $chatId, $threadId],
        )->fetchRow();
        return $row === null ? null : self::project($row);
    }

    public function activate(string $messenger, string $chatId, ?int $projectId, string $threadId = ''): void {
        $threadId = \OpenCCK\App\Service\PlaceKind::placeThread($chatId, $threadId);
        if ($projectId === null) {
            $this->db->execute('DELETE FROM project_places WHERE messenger = ? AND chat_id = ? AND thread_id = ?', [$messenger, $chatId, $threadId]);
            return;
        }
        $this->db->execute(
            'INSERT INTO project_places (messenger, chat_id, thread_id, project_id) VALUES (?, ?, ?, ?)
             ON CONFLICT (messenger, chat_id, thread_id) DO UPDATE SET project_id = excluded.project_id, updated_at = now()',
            [$messenger, $chatId, $threadId, $projectId],
        );
    }

    public function topicsOf(int $projectId): array {
        $found = [];
        foreach ($this->db->execute("SELECT messenger, chat_id, thread_id FROM project_places WHERE project_id = ? AND thread_id <> '' ORDER BY updated_at", [$projectId]) as $row) {
            $found[] = ['messenger' => self::str($row, 'messenger'), 'chatId' => self::str($row, 'chat_id'), 'threadId' => self::str($row, 'thread_id')];
        }
        return $found;
    }

    public function mirrorOf(string $messenger, string $chatId, string $threadId = ''): ?bool {
        $threadId = \OpenCCK\App\Service\PlaceKind::placeThread($chatId, $threadId);
        $row = $this->db->execute('SELECT mirror FROM project_places WHERE messenger = ? AND chat_id = ? AND thread_id = ?', [$messenger, $chatId, $threadId])->fetchRow();
        $mirror = $row['mirror'] ?? null;
        return is_bool($mirror) ? $mirror : null;
    }

    public function setMirror(string $messenger, string $chatId, string $threadId, ?bool $on): void {
        $threadId = \OpenCCK\App\Service\PlaceKind::placeThread($chatId, $threadId);
        $this->db->execute('UPDATE project_places SET mirror = ? WHERE messenger = ? AND chat_id = ? AND thread_id = ?', [$on, $messenger, $chatId, $threadId]);
    }

    public function placesOf(int $projectId): array {
        $found = [];
        foreach ($this->db->execute('SELECT messenger, chat_id, thread_id FROM project_places WHERE project_id = ? AND messenger <> ? ORDER BY updated_at', [$projectId, \OpenCCK\App\Peer\A2aServer::MESSENGER]) as $row) {
            $found[] = ['messenger' => self::str($row, 'messenger'), 'chatId' => self::str($row, 'chat_id'), 'threadId' => self::str($row, 'thread_id')];
        }
        return $found;
    }

    /** @param array<string, mixed> $row */
    private static function project(array $row): Project {
        return new Project(self::int($row, 'id'), self::str($row, 'name'), self::str($row, 'goal'), self::str($row, 'status'), self::str($row, 'brief'), self::int($row, 'updated'), isset($row['owner_id']) && is_int($row['owner_id']) ? $row['owner_id'] : null, self::str($row, 'skill'));
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $key): int {
        $value = $row[$key] ?? null;
        if (!is_int($value)) {
            throw new UnexpectedValueException(sprintf('Malformed project row: %s', $key));
        }
        return $value;
    }

    /** @param array<string, mixed> $row */
    private static function str(array $row, string $key): string {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf('Malformed project row: %s', $key));
        }
        return $value;
    }
}
