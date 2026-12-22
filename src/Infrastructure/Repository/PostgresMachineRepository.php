<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

/**
 * spec: brief/connections.md#регистрация-машины
 */
final class PostgresMachineRepository implements MachineRepository {
    private const COLUMNS = 'id, member_id, project_id, name, type, fingerprint, public_key, info::text AS info, capabilities::text AS capabilities, status, chat_id, thread_id, client, extract(epoch FROM last_seen_at)::bigint AS seen, dir, project_dirs::text AS project_dirs, blocked_projects::text AS blocked';

    public function __construct(private readonly PostgresLink $db) {}

    public function add(int $memberId, ?int $projectId, string $name, string $type, string $fingerprint, string $publicKey, array $info, string $status, string $chatId, ?string $threadId): Machine {
        $row = $this->db->execute(
            'INSERT INTO machines (member_id, project_id, name, type, fingerprint, public_key, info, status, chat_id, thread_id) VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?) RETURNING ' . self::COLUMNS,
            [$memberId, $projectId, $name, $type, $fingerprint, $publicKey, json_encode($info, JSON_THROW_ON_ERROR), $status, $chatId, $threadId],
        )->fetchRow();
        return self::machine($row ?? []) ?? throw new \RuntimeException('machine not stored');
    }

    public function byFingerprint(string $fingerprint): ?Machine {
        return self::machine($this->db->execute('SELECT ' . self::COLUMNS . ' FROM machines WHERE fingerprint = ?', [$fingerprint])->fetchRow() ?? []);
    }

    public function byId(int $id): ?Machine {
        return self::machine($this->db->execute('SELECT ' . self::COLUMNS . ' FROM machines WHERE id = ?', [$id])->fetchRow() ?? []);
    }

    public function inContext(int $memberId, ?int $projectId): array {
        $result = $projectId === null
            ? $this->db->execute('SELECT ' . self::COLUMNS . " FROM machines WHERE member_id = ? AND project_id IS NULL AND status <> 'revoked' AND type = 'machine' ORDER BY id", [$memberId])
            // spec: brief/connections.md#рабочий-каталог-машины — and the member's own where a folder of this project was chosen
            : $this->db->execute('SELECT ' . self::COLUMNS . " FROM machines WHERE (project_id = ? OR (project_id IS NULL AND member_id = ? AND (project_dirs ->> ?::text) IS NOT NULL AND NOT blocked_projects @> to_jsonb(?::int))) AND status <> 'revoked' AND type = 'machine' ORDER BY id", [$projectId, $memberId, (string) $projectId, $projectId]);
        return self::list($result);
    }

    public function live(): array {
        return self::list($this->db->query('SELECT ' . self::COLUMNS . " FROM machines WHERE status <> 'revoked' ORDER BY id"));
    }

    public function remembered(): array {
        return self::list($this->db->query('SELECT ' . self::COLUMNS . " FROM machines WHERE type = 'machine' ORDER BY id"));
    }

    public function delete(int $id): bool {
        return $this->db->execute("DELETE FROM machines WHERE id = ? AND status = 'revoked' RETURNING id", [$id])->fetchRow() !== null;
    }

    public function blockProject(int $id, int $projectId, bool $block): bool {
        return $this->db->execute(
            $block
                ? 'UPDATE machines SET blocked_projects = blocked_projects || to_jsonb(?::int) WHERE id = ? AND NOT blocked_projects @> to_jsonb(?::int) RETURNING id'
                : 'UPDATE machines SET blocked_projects = coalesce((SELECT jsonb_agg(p) FROM jsonb_array_elements(blocked_projects) p WHERE p <> to_jsonb(?::int)), \'[]\'::jsonb) WHERE id = ? AND blocked_projects @> to_jsonb(?::int) RETURNING id',
            [$projectId, $id, $projectId],
        )->fetchRow() !== null;
    }

    public function setStatus(int $id, string $status, ?int $by = null): bool {
        $from = match ($status) {
            Machine::ACTIVE => "status = 'pending'",
            Machine::REVOKED => "status IN ('pending', 'active')",
            default => 'false',
        };
        return $this->db->execute("UPDATE machines SET status = ?, decided_by = coalesce(?, decided_by), decided_at = now() WHERE id = ? AND $from RETURNING id", [$status, $by, $id])->fetchRow() !== null;
    }

    public function rename(int $id, string $name): bool {
        return $this->db->execute('UPDATE machines SET name = ? WHERE id = ? RETURNING id', [$name, $id])->fetchRow() !== null;
    }

    public function seen(int $id, string $client, array $info, array $capabilities, ?string $workingFolder = null, array $projectFolders = []): void {
        $this->db->execute(
            'UPDATE machines SET client = ?, info = ?::jsonb, capabilities = ?::jsonb, dir = ?, project_dirs = ?::jsonb, last_seen_at = now() WHERE id = ?',
            [$client, json_encode($info, JSON_THROW_ON_ERROR), json_encode($capabilities, JSON_THROW_ON_ERROR), $workingFolder, json_encode((object) $projectFolders, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $id],
        );
    }

    public function pendingOf(int $memberId): int {
        $row = $this->db->execute("SELECT count(*)::int AS n FROM machines WHERE member_id = ? AND status = 'pending'", [$memberId])->fetchRow();
        return isset($row['n']) && is_int($row['n']) ? $row['n'] : 0;
    }

    public function addCode(string $hash, int $memberId, ?int $projectId, string $chatId, ?string $threadId, int $ttlSeconds, string $type = Machine::TYPE_MACHINE, ?string $fingerprint = null, string $source = 'server'): void {
        $this->db->execute(
            "INSERT INTO enroll_codes (hash, member_id, project_id, chat_id, thread_id, expires_at, type, fingerprint, source) VALUES (?, ?, ?, ?, ?, now() + make_interval(secs => ?), ?, ?, ?)",
            [$hash, $memberId, $projectId, $chatId, $threadId, $ttlSeconds, $type, $fingerprint, $source],
        );
    }

    public function peekCode(string $hash, string $type = Machine::TYPE_MACHINE, ?string $fingerprint = null): ?int {
        $row = $this->db->execute(
            'SELECT member_id FROM enroll_codes WHERE hash = ? AND type = ? AND (fingerprint IS NULL OR fingerprint = ?) AND used_at IS NULL AND expires_at > now()',
            [$hash, $type, $fingerprint ?? ''],
        )->fetchRow();
        return isset($row['member_id']) && is_int($row['member_id']) ? $row['member_id'] : null;
    }

    public function spendCode(string $hash, string $type = Machine::TYPE_MACHINE, ?string $fingerprint = null): ?array {
        $row = $this->db->execute(
            'UPDATE enroll_codes SET used_at = now() WHERE hash = ? AND type = ? AND (fingerprint IS NULL OR fingerprint = ?) AND used_at IS NULL AND expires_at > now() RETURNING member_id, project_id, chat_id, thread_id',
            [$hash, $type, $fingerprint ?? ''],
        )->fetchRow();
        if ($row === null || !isset($row['member_id']) || !is_int($row['member_id']) || !isset($row['chat_id']) || !is_string($row['chat_id'])) {
            return null;
        }
        return [
            'memberId' => $row['member_id'],
            'projectId' => isset($row['project_id']) && is_int($row['project_id']) ? $row['project_id'] : null,
            'chatId' => $row['chat_id'],
            'threadId' => isset($row['thread_id']) && is_string($row['thread_id']) ? $row['thread_id'] : null,
        ];
    }

    public function dropCodes(int $memberId, string $type, string $source): void {
        $this->db->execute('DELETE FROM enroll_codes WHERE member_id = ? AND type = ? AND source = ? AND used_at IS NULL', [$memberId, $type, $source]);
    }

    public function liveCodesOf(int $memberId, string $type = Machine::TYPE_MACHINE): int {
        $row = $this->db->execute('SELECT count(*)::int AS n FROM enroll_codes WHERE member_id = ? AND type = ? AND used_at IS NULL AND expires_at > now()', [$memberId, $type])->fetchRow();
        return isset($row['n']) && is_int($row['n']) ? $row['n'] : 0;
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     * @return list<Machine>
     */
    private static function list(iterable $rows): array {
        $out = [];
        foreach ($rows as $row) {
            $m = self::machine($row);
            if ($m !== null) {
                $out[] = $m;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function machine(array $row): ?Machine {
        $int = static fn(string $k): ?int => isset($row[$k]) && is_int($row[$k]) ? $row[$k] : null;
        $str = static fn(string $k): string => isset($row[$k]) && is_string($row[$k]) ? $row[$k] : '';
        $id = $int('id');
        $member = $int('member_id');
        if ($id === null || $member === null) {
            return null;
        }
        $folders = self::folders($str('project_dirs'));
        /** @var mixed $blocked */
        $blocked = json_decode($str('blocked'), true);
        $blocked = array_values(array_filter(is_array($blocked) ? $blocked : [], static fn(mixed $p): bool => is_int($p) && isset($folders[$p])));
        return new Machine(
            $id,
            $member,
            $int('project_id'),
            $str('name'),
            $str('type'),
            $str('fingerprint'),
            $str('public_key'),
            self::info($str('info')),
            self::capabilities($str('capabilities')),
            $str('status'),
            $str('chat_id'),
            isset($row['thread_id']) && is_string($row['thread_id']) ? $row['thread_id'] : null,
            $str('client'),
            $int('seen'),
            isset($row['dir']) && is_string($row['dir']) ? $row['dir'] : null,
            array_diff_key($folders, array_flip($blocked)),
            $blocked,
        );
    }

    /** @return array{os: string, arch: string, host: string, user: string} */
    private static function info(string $json): array {
        try {
            /** @var mixed $v */
            $v = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $v = [];
        }
        $v = is_array($v) ? $v : [];
        $s = static fn(string $k): string => isset($v[$k]) && is_string($v[$k]) ? $v[$k] : '';
        return ['os' => $s('os'), 'arch' => $s('arch'), 'host' => $s('host'), 'user' => $s('user')];
    }

    /** @return array<int, string> project id → folder; anything else in the column is dropped */
    private static function folders(string $json): array {
        try {
            /** @var mixed $v */
            $v = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        $out = [];
        if (is_array($v)) {
            /** @var mixed $path */
            foreach ($v as $id => $path) {
                if (is_int($id) && is_string($path)) {
                    $out[$id] = $path;
                }
            }
        }
        return $out;
    }

    /** @return list<string> */
    private static function capabilities(string $json): array {
        try {
            /** @var mixed $v */
            $v = json_decode($json, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    }
}
