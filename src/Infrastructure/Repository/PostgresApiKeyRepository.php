<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\ApiKeyRepository;

final class PostgresApiKeyRepository implements ApiKeyRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function add(int $memberId, string $name, string $hash): int {
        $row = $this->db->execute('INSERT INTO ws_api_keys (member_id, name, hash) VALUES (?, ?, ?) RETURNING id', [$memberId, $name, $hash])->fetchRow();
        return self::int($row ?? [], 'id') ?? 0;
    }

    public function memberOf(string $hash): ?int {
        $row = $this->db->execute('UPDATE ws_api_keys SET used_at = now() WHERE hash = ? AND revoked_at IS NULL RETURNING member_id', [$hash])->fetchRow();
        return self::int($row ?? [], 'member_id');
    }

    public function idOf(string $hash): ?int {
        $row = $this->db->execute('SELECT id FROM ws_api_keys WHERE hash = ? AND revoked_at IS NULL', [$hash])->fetchRow();
        return self::int($row ?? [], 'id');
    }

    public function holder(int $id): ?int {
        $row = $this->db->execute('SELECT member_id FROM ws_api_keys WHERE id = ? AND revoked_at IS NULL', [$id])->fetchRow();
        return self::int($row ?? [], 'member_id');
    }

    public function active(): array {
        $keys = [];
        foreach ($this->db->query('SELECT id, member_id, name, extract(epoch FROM created_at)::bigint AS created, extract(epoch FROM used_at)::bigint AS used FROM ws_api_keys WHERE revoked_at IS NULL ORDER BY id') as $row) {
            $name = $row['name'] ?? '';
            $keys[] = [
                'id' => self::int($row, 'id') ?? 0,
                'member' => self::int($row, 'member_id') ?? 0,
                'name' => is_string($name) ? $name : '',
                'created' => self::int($row, 'created') ?? 0,
                'used' => self::int($row, 'used'),
            ];
        }
        return $keys;
    }

    public function revoke(int $id): bool {
        return $this->db->execute('UPDATE ws_api_keys SET revoked_at = now() WHERE id = ? AND revoked_at IS NULL RETURNING id', [$id])->fetchRow() !== null;
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $key): ?int {
        return isset($row[$key]) && is_int($row[$key]) ? $row[$key] : null;
    }
}
