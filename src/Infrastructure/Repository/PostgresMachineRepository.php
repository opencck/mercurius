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
    private const COLUMNS = 'id, principal_id, project_id, name, role, fingerprint, public_key, info::text AS info, capabilities::text AS capabilities, status, chat_id, thread_id, client, extract(epoch FROM last_seen_at)::bigint AS seen';

    public function __construct(private readonly PostgresLink $db) {}

    public function add(int $principalId, ?int $projectId, string $name, string $role, string $fingerprint, string $publicKey, array $info, string $status, string $chatId, ?string $threadId): Machine {
        $row = $this->db->execute(
            'INSERT INTO machines (principal_id, project_id, name, role, fingerprint, public_key, info, status, chat_id, thread_id) VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?) RETURNING ' . self::COLUMNS,
            [$principalId, $projectId, $name, $role, $fingerprint, $publicKey, json_encode($info, JSON_THROW_ON_ERROR), $status, $chatId, $threadId],
        )->fetchRow();
        return self::machine($row ?? []) ?? throw new \RuntimeException('machine not stored');
    }

    public function byFingerprint(string $fingerprint): ?Machine {
        return self::machine($this->db->execute('SELECT ' . self::COLUMNS . ' FROM machines WHERE fingerprint = ?', [$fingerprint])->fetchRow() ?? []);
    }

    public function byId(int $id): ?Machine {
        return self::machine($this->db->execute('SELECT ' . self::COLUMNS . ' FROM machines WHERE id = ?', [$id])->fetchRow() ?? []);
    }

    public function inContext(int $principalId, ?int $projectId): array {
        $result = $projectId === null
            ? $this->db->execute('SELECT ' . self::COLUMNS . " FROM machines WHERE principal_id = ? AND project_id IS NULL AND status <> 'revoked' AND role = 'machine' ORDER BY id", [$principalId])
            : $this->db->execute('SELECT ' . self::COLUMNS . " FROM machines WHERE project_id = ? AND status <> 'revoked' AND role = 'machine' ORDER BY id", [$projectId]);
        return self::list($result);
    }

    public function live(): array {
        return self::list($this->db->query('SELECT ' . self::COLUMNS . " FROM machines WHERE status <> 'revoked' ORDER BY id"));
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

    public function seen(int $id, string $client, array $info, array $capabilities): void {
        $this->db->execute(
            'UPDATE machines SET client = ?, info = ?::jsonb, capabilities = ?::jsonb, last_seen_at = now() WHERE id = ?',
            [$client, json_encode($info, JSON_THROW_ON_ERROR), json_encode($capabilities, JSON_THROW_ON_ERROR), $id],
        );
    }

    public function pendingOf(int $principalId): int {
        $row = $this->db->execute("SELECT count(*)::int AS n FROM machines WHERE principal_id = ? AND status = 'pending'", [$principalId])->fetchRow();
        return isset($row['n']) && is_int($row['n']) ? $row['n'] : 0;
    }

    public function addCode(string $hash, int $principalId, ?int $projectId, string $chatId, ?string $threadId, int $ttlSeconds, string $role = Machine::ROLE_MACHINE, ?string $fingerprint = null, string $source = 'server'): void {
        $this->db->execute(
            "INSERT INTO machine_codes (hash, principal_id, project_id, chat_id, thread_id, expires_at, role, fingerprint, source) VALUES (?, ?, ?, ?, ?, now() + make_interval(secs => ?), ?, ?, ?)",
            [$hash, $principalId, $projectId, $chatId, $threadId, $ttlSeconds, $role, $fingerprint, $source],
        );
    }

    public function peekCode(string $hash, string $role = Machine::ROLE_MACHINE, ?string $fingerprint = null): ?int {
        $row = $this->db->execute(
            'SELECT principal_id FROM machine_codes WHERE hash = ? AND role = ? AND (fingerprint IS NULL OR fingerprint = ?) AND used_at IS NULL AND expires_at > now()',
            [$hash, $role, $fingerprint ?? ''],
        )->fetchRow();
        return isset($row['principal_id']) && is_int($row['principal_id']) ? $row['principal_id'] : null;
    }

    public function spendCode(string $hash, string $role = Machine::ROLE_MACHINE, ?string $fingerprint = null): ?array {
        $row = $this->db->execute(
            'UPDATE machine_codes SET used_at = now() WHERE hash = ? AND role = ? AND (fingerprint IS NULL OR fingerprint = ?) AND used_at IS NULL AND expires_at > now() RETURNING principal_id, project_id, chat_id, thread_id',
            [$hash, $role, $fingerprint ?? ''],
        )->fetchRow();
        if ($row === null || !isset($row['principal_id']) || !is_int($row['principal_id']) || !isset($row['chat_id']) || !is_string($row['chat_id'])) {
            return null;
        }
        return [
            'principalId' => $row['principal_id'],
            'projectId' => isset($row['project_id']) && is_int($row['project_id']) ? $row['project_id'] : null,
            'chatId' => $row['chat_id'],
            'threadId' => isset($row['thread_id']) && is_string($row['thread_id']) ? $row['thread_id'] : null,
        ];
    }

    public function dropCodes(int $principalId, string $role, string $source): void {
        $this->db->execute('DELETE FROM machine_codes WHERE principal_id = ? AND role = ? AND source = ? AND used_at IS NULL', [$principalId, $role, $source]);
    }

    public function liveCodesOf(int $principalId, string $role = Machine::ROLE_MACHINE): int {
        $row = $this->db->execute('SELECT count(*)::int AS n FROM machine_codes WHERE principal_id = ? AND role = ? AND used_at IS NULL AND expires_at > now()', [$principalId, $role])->fetchRow();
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
        $principal = $int('principal_id');
        if ($id === null || $principal === null) {
            return null;
        }
        return new Machine(
            $id,
            $principal,
            $int('project_id'),
            $str('name'),
            $str('role'),
            $str('fingerprint'),
            $str('public_key'),
            self::info($str('info')),
            self::capabilities($str('capabilities')),
            $str('status'),
            $str('chat_id'),
            isset($row['thread_id']) && is_string($row['thread_id']) ? $row['thread_id'] : null,
            $str('client'),
            $int('seen'),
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
