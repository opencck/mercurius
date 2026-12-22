<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\MachineWatcherRepository;

/** spec: brief/connections.md#живой-экран-и-звук */
final class PostgresMachineWatcherRepository implements MachineWatcherRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function decision(int $machineId, int $memberId, string $kind): ?string {
        $row = $this->db->execute('SELECT decision FROM machine_watchers WHERE machine_id = ? AND member_id = ? AND kind = ?', [$machineId, $memberId, $kind])->fetchRow();
        return match ($row['decision'] ?? null) {
            'always' => 'always',
            'never' => 'never',
            default => null,
        };
    }

    public function decide(int $machineId, int $memberId, string $kind, string $decision): void {
        $this->db->execute(
            'INSERT INTO machine_watchers (machine_id, member_id, kind, decision) VALUES (?, ?, ?, ?)
             ON CONFLICT (machine_id, member_id, kind) DO UPDATE SET decision = EXCLUDED.decision, decided_at = now()',
            [$machineId, $memberId, $kind, $decision],
        );
    }

    public function forget(int $machineId, int $memberId, string $kind): bool {
        return $this->db->execute('DELETE FROM machine_watchers WHERE machine_id = ? AND member_id = ? AND kind = ? RETURNING machine_id', [$machineId, $memberId, $kind])->fetchRow() !== null;
    }

    public function of(int $machineId): array {
        $out = [];
        foreach ($this->db->execute('SELECT member_id::int AS member_id, kind, decision FROM machine_watchers WHERE machine_id = ? ORDER BY member_id, kind', [$machineId]) as $row) {
            if (is_int($row['member_id']) && is_string($row['kind']) && is_string($row['decision'])) {
                $out[] = ['member' => $row['member_id'], 'kind' => $row['kind'], 'decision' => $row['decision']];
            }
        }
        return $out;
    }
}
