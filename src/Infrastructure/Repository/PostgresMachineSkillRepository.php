<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresConnectionPool;
use OpenCCK\Domain\Repository\MachineSkillRepository;

/**
 * spec: brief/skills-mcp.md#раскрытие-по-проводу
 */
final class PostgresMachineSkillRepository implements MachineSkillRepository {
    public function __construct(private readonly PostgresConnectionPool $db) {}

    public function of(int $machineId): array {
        $out = [];
        foreach ($this->db->execute('SELECT folder, name, description, hint, sha256, size, files, state, reason FROM machine_skills WHERE machine_id = ? ORDER BY folder, name', [$machineId]) as $row) {
            $out[] = [
                'folder' => self::text($row, 'folder'),
                'name' => self::text($row, 'name'),
                'description' => self::text($row, 'description'),
                'hint' => self::text($row, 'hint'),
                'sha256' => self::text($row, 'sha256'),
                'size' => self::number($row, 'size'),
                'files' => self::number($row, 'files'),
                'state' => self::text($row, 'state'),
                'reason' => self::text($row, 'reason'),
            ];
        }
        return $out;
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $key): string {
        /** @var mixed $value */
        $value = $row[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    /** @param array<string, mixed> $row */
    private static function number(array $row, string $key): int {
        /** @var mixed $value */
        $value = $row[$key] ?? null;
        return is_int($value) ? $value : 0;
    }

    public function replace(int $machineId, string $folder, array $rows): void {
        $tx = $this->db->beginTransaction();
        try {
            $tx->execute('DELETE FROM machine_skills WHERE machine_id = ? AND folder = ?', [$machineId, $folder]);
            foreach ($rows as $r) {
                $tx->execute(
                    'INSERT INTO machine_skills (machine_id, folder, name, description, hint, sha256, size, files, state, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$machineId, $folder, $r['name'], $r['description'], $r['hint'], $r['sha256'], $r['size'], $r['files'], $r['state'], $r['reason']],
                );
            }
            $tx->commit();
        } catch (\Throwable $e) {
            if ($tx->isActive()) {
                $tx->rollback();
            }
            throw $e;
        }
    }

    public function keep(int $machineId, array $folders): void {
        if ($folders === []) {
            $this->forget($machineId);
            return;
        }
        $this->db->execute('DELETE FROM machine_skills WHERE machine_id = ? AND folder NOT IN (' . implode(', ', array_fill(0, count($folders), '?')) . ')', [$machineId, ...$folders]);
    }

    public function forget(int $machineId): void {
        $this->db->execute('DELETE FROM machine_skills WHERE machine_id = ?', [$machineId]);
        $this->db->execute('DELETE FROM machine_skill_consents WHERE machine_id = ?', [$machineId]);
    }

    public function consent(int $machineId, string $folder, string $print): ?string {
        $row = $this->db->execute('SELECT decision FROM machine_skill_consents WHERE machine_id = ? AND folder = ? AND print = ?', [$machineId, $folder, $print])->fetchRow();
        return $row === null ? null : self::text($row, 'decision');
    }

    public function decide(int $machineId, string $folder, string $print, string $decision, ?int $by = null): void {
        $this->db->execute(
            'INSERT INTO machine_skill_consents (machine_id, folder, print, decision, decided_by) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (machine_id, folder) DO UPDATE SET print = excluded.print, decision = excluded.decision, decided_by = excluded.decided_by, changed_at = now()',
            [$machineId, $folder, $print, $decision, $by],
        );
    }
}
