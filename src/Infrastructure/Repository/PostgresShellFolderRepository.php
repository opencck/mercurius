<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Agent\ShellKey;
use OpenCCK\Domain\Repository\ShellFolderRepository;

/** spec: brief/connections.md#текущий-каталог-оболочки */
final class PostgresShellFolderRepository implements ShellFolderRepository {
    private const KEY = 'conversation_id = ? AND member_id = ? AND target = ? AND holder = ? AND shell = ?';

    public function __construct(private readonly PostgresLink $db) {}

    public function find(ShellKey $key): ?array {
        $row = $this->db->execute('SELECT folder, base FROM shell_folders WHERE ' . self::KEY, self::values($key))->fetchRow();
        /** @var array{folder: string, base: string}|null $row */
        return $row;
    }

    public function save(ShellKey $key, string $folder, string $base): void {
        $this->db->execute(
            'INSERT INTO shell_folders (conversation_id, member_id, target, holder, shell, folder, base) VALUES (?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (conversation_id, member_id, target, holder, shell) DO UPDATE SET folder = EXCLUDED.folder, base = EXCLUDED.base, updated_at = now()',
            [...self::values($key), $folder, $base],
        );
    }

    public function drop(ShellKey $key): void {
        $this->db->execute('DELETE FROM shell_folders WHERE ' . self::KEY, self::values($key));
    }

    public function prune(int $days): void {
        $this->db->execute('DELETE FROM shell_folders WHERE updated_at < now() - make_interval(days => ?)', [$days]);
    }

    /** @return list<int|string> */
    private static function values(ShellKey $key): array {
        return [$key->conversationId, $key->memberId, $key->target, $key->holder, $key->shell];
    }
}
