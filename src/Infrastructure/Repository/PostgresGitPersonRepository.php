<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Git\CommitAuthor;
use OpenCCK\Domain\Git\GitAccess;
use OpenCCK\Domain\Repository\GitPersonRepository;

final class PostgresGitPersonRepository implements GitPersonRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function author(int $memberId): ?CommitAuthor {
        $row = $this->db->execute('SELECT name, mail FROM commit_authors WHERE member_id = ?', [$memberId])->fetchRow();
        $name = $row['name'] ?? null;
        $mail = $row['mail'] ?? null;
        return is_string($name) && is_string($mail) ? CommitAuthor::of($name, $mail) : null;
    }

    public function saveAuthor(int $memberId, ?CommitAuthor $author): void {
        if ($author === null) {
            $this->db->execute('DELETE FROM commit_authors WHERE member_id = ?', [$memberId]);
            return;
        }
        $this->db->execute(
            'INSERT INTO commit_authors (member_id, name, mail) VALUES (?, ?, ?)
             ON CONFLICT (member_id) DO UPDATE SET name = excluded.name, mail = excluded.mail, updated_at = now()',
            [$memberId, $author->name, $author->mail],
        );
    }

    public function accesses(int $memberId, string $context): array {
        $found = [];
        foreach ($this->db->execute('SELECT origin, kind, name, username FROM git_accesses WHERE member_id = ? AND context = ? ORDER BY origin', [$memberId, $context]) as $row) {
            [$origin, $kind, $name, $user] = [$row['origin'] ?? null, $row['kind'] ?? null, $row['name'] ?? null, $row['username'] ?? null];
            if (is_string($origin) && ($kind === GitAccess::SECRET || $kind === GitAccess::KEY) && is_string($name) && is_string($user)) {
                $found[] = new GitAccess($origin, $kind, $name, $user);
            }
        }
        return $found;
    }

    public function saveAccess(int $memberId, string $context, GitAccess $access): void {
        $this->db->execute(
            'INSERT INTO git_accesses (member_id, context, origin, kind, name, username) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (member_id, context, origin) DO UPDATE SET kind = excluded.kind, name = excluded.name, username = excluded.username, updated_at = now()',
            [$memberId, $context, $access->origin, $access->kind, $access->name, $access->username],
        );
    }

    public function dropAccess(int $memberId, string $context, string $origin): void {
        $this->db->execute('DELETE FROM git_accesses WHERE member_id = ? AND context = ? AND origin = ?', [$memberId, $context, $origin]);
    }
}
