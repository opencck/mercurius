<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Machine\MachineDoorKey;
use OpenCCK\Domain\Repository\MachineNetRepository;

/**
 * spec: brief/connections.md#сеть-через-машину
 */
final class PostgresMachineNetRepository implements MachineNetRepository {
    private const KEY = 'id, hash, principal_id, context, machine_id, kind, host, port, label, extract(epoch FROM expires_at)::bigint AS expires, revoked_at IS NOT NULL AS revoked';
    private const LIVE = '(revoked_at IS NULL AND (expires_at IS NULL OR expires_at > now()))';

    public function __construct(private readonly PostgresLink $db) {}

    public function allow(int $machineId, string $context, string $host, int $port, ?int $by): void {
        $this->db->execute(
            'INSERT INTO machine_directions (machine_id, context, host, port, opened_by) VALUES (?, ?, ?, ?, ?) ON CONFLICT (machine_id, context, host, port) DO NOTHING',
            [$machineId, $context, $host, $port, $by],
        );
    }

    public function deny(int $machineId, string $context, string $host, int $port): bool {
        return $this->db->execute('DELETE FROM machine_directions WHERE machine_id = ? AND context = ? AND host = ? AND port = ? RETURNING id', [$machineId, $context, $host, $port])->fetchRow() !== null;
    }

    public function allowed(int $machineId, string $context, string $host, int $port): bool {
        return $this->db->execute('SELECT 1 FROM machine_directions WHERE machine_id = ? AND context = ? AND host = ? AND port = ?', [$machineId, $context, $host, $port])->fetchRow() !== null;
    }

    public function directions(int $machineId, string $context): array {
        $out = [];
        foreach ($this->db->execute('SELECT host, port FROM machine_directions WHERE machine_id = ? AND context = ? ORDER BY host, port', [$machineId, $context]) as $row) {
            $host = $row['host'] ?? null;
            $port = $row['port'] ?? null;
            if (is_string($host) && is_int($port)) {
                $out[] = ['host' => $host, 'port' => $port];
            }
        }
        return $out;
    }

    public function addKey(string $hash, int $principalId, string $context, int $machineId, string $kind, ?string $host, ?int $port, string $label, ?int $ttlSeconds): int {
        $row = $this->db->execute(
            'INSERT INTO machine_doors (hash, principal_id, context, machine_id, kind, host, port, label, expires_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, CASE WHEN ?::int IS NULL THEN NULL ELSE now() + make_interval(secs => ?::int) END) RETURNING id',
            [$hash, $principalId, $context, $machineId, $kind, $host, $port, $label, $ttlSeconds, $ttlSeconds],
        )->fetchRow();
        $id = $row['id'] ?? null;
        return is_int($id) ? $id : throw new \RuntimeException('door key not stored');
    }

    public function key(int $id): ?MachineDoorKey {
        return self::door($this->db->execute('SELECT ' . self::KEY . ' FROM machine_doors WHERE id = ?', [$id])->fetchRow() ?? []);
    }

    public function revokeKey(int $id): bool {
        return $this->db->execute('UPDATE machine_doors SET revoked_at = now() WHERE id = ? AND revoked_at IS NULL RETURNING id', [$id])->fetchRow() !== null;
    }

    public function setLabel(int $id, string $label): void {
        $this->db->execute('UPDATE machine_doors SET label = ? WHERE id = ?', [$label, $id]);
    }

    public function keysOf(int $principalId, ?string $kind = null): array {
        return self::list($kind === null
            ? $this->db->execute('SELECT ' . self::KEY . ' FROM machine_doors WHERE principal_id = ? AND ' . self::LIVE . ' ORDER BY id', [$principalId])
            : $this->db->execute('SELECT ' . self::KEY . ' FROM machine_doors WHERE principal_id = ? AND kind = ? AND ' . self::LIVE . ' ORDER BY id', [$principalId, $kind]));
    }

    public function keysTo(int $machineId): array {
        return self::list($this->db->execute('SELECT ' . self::KEY . ' FROM machine_doors WHERE machine_id = ? AND ' . self::LIVE . ' ORDER BY id', [$machineId]));
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     * @return list<MachineDoorKey>
     */
    private static function list(iterable $rows): array {
        $out = [];
        foreach ($rows as $row) {
            $key = self::door($row);
            if ($key !== null) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function door(array $row): ?MachineDoorKey {
        [$id, $hash, $principal, $context, $machine, $kind] = [$row['id'] ?? null, $row['hash'] ?? null, $row['principal_id'] ?? null, $row['context'] ?? null, $row['machine_id'] ?? null, $row['kind'] ?? null];
        /** @var mixed $host */
        $host = $row['host'] ?? null;
        /** @var mixed $port */
        $port = $row['port'] ?? null;
        /** @var mixed $label */
        $label = $row['label'] ?? null;
        /** @var mixed $expires */
        $expires = $row['expires'] ?? null;
        if (!is_int($id) || !is_string($hash) || !is_int($principal) || !is_string($context) || !is_int($machine) || !is_string($kind)) {
            return null;
        }
        return new MachineDoorKey(
            $id,
            $hash,
            $principal,
            $context,
            $machine,
            $kind,
            is_string($host) ? $host : null,
            is_int($port) ? $port : null,
            is_string($label) ? $label : '',
            is_int($expires) ? $expires : null,
            ($row['revoked'] ?? false) === true,
        );
    }
}
