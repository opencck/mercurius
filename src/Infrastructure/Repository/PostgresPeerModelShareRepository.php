<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\PeerModelShareRepository;

/**
 * spec: brief/network.md#предоставление-и-пределы — grants, aliases and limits of the models given to neighbours
 */
final class PostgresPeerModelShareRepository implements PeerModelShareRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function grant(?int $principalId, ?string $role, string $provider, ?string $model, int $by): bool {
        return $this->db->execute(
            'INSERT INTO peer_model_grants (principal_id, role, provider, model, created_by) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT DO NOTHING RETURNING id',
            [$principalId, $role, $provider, $model, $by > 0 ? $by : null],
        )->fetchRow() !== null;
    }

    public function revoke(?int $principalId, ?string $role, string $provider, ?string $model): bool {
        return $this->db->execute(
            "DELETE FROM peer_model_grants WHERE coalesce(principal_id, 0) = ? AND coalesce(role, '') = ? AND provider = ? AND coalesce(model, '') = ? RETURNING id",
            [$principalId ?? 0, $role ?? '', $provider, $model ?? ''],
        )->fetchRow() !== null;
    }

    public function grants(): array {
        $grants = [];
        foreach ($this->db->query('SELECT principal_id, role, provider, model FROM peer_model_grants ORDER BY id') as $row) {
            $grants[] = [
                'principal' => self::intOrNull($row['principal_id'] ?? null),
                'role' => self::stringOrNull($row['role'] ?? null),
                'provider' => (string) self::stringOrNull($row['provider'] ?? null),
                'model' => self::stringOrNull($row['model'] ?? null),
            ];
        }
        return $grants;
    }

    public function setAlias(string $ref, ?string $alias): void {
        if ($alias === null) {
            $this->db->execute('DELETE FROM peer_model_aliases WHERE ref = ?', [$ref]);
            return;
        }
        $this->db->execute('INSERT INTO peer_model_aliases (ref, alias) VALUES (?, ?) ON CONFLICT (ref) DO UPDATE SET alias = excluded.alias', [$ref, $alias]);
    }

    public function aliases(): array {
        $aliases = [];
        foreach ($this->db->query('SELECT ref, alias FROM peer_model_aliases ORDER BY ref') as $row) {
            $ref = $row['ref'] ?? null;
            $alias = $row['alias'] ?? null;
            if (is_string($ref) && is_string($alias)) {
                $aliases[$ref] = $alias;
            }
        }
        return $aliases;
    }

    public function setLimit(?int $principalId, ?string $role, ?float $usd, ?int $tokens, string $period): void {
        $tx = $this->db->beginTransaction();
        try {
            $tx->execute("DELETE FROM peer_model_limits WHERE coalesce(principal_id, 0) = ? AND coalesce(role, '') = ?", [$principalId ?? 0, $role ?? '']);
            if ($usd !== null || $tokens !== null) {
                $tx->execute('INSERT INTO peer_model_limits (principal_id, role, usd, tokens, period) VALUES (?, ?, ?, ?, ?)', [$principalId, $role, $usd, $tokens, $period]);
            }
            $tx->commit();
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    public function limits(): array {
        $limits = [];
        foreach ($this->db->query('SELECT principal_id, role, usd, tokens, period FROM peer_model_limits ORDER BY id') as $row) {
            $usd = $row['usd'] ?? null;
            $limits[] = [
                'principal' => self::intOrNull($row['principal_id'] ?? null),
                'role' => self::stringOrNull($row['role'] ?? null),
                'usd' => is_numeric($usd) ? (float) $usd : null,
                'tokens' => self::intOrNull($row['tokens'] ?? null),
                'period' => self::stringOrNull($row['period'] ?? null) ?? 'day',
            ];
        }
        return $limits;
    }

    private static function intOrNull(mixed $value): ?int {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    private static function stringOrNull(mixed $value): ?string {
        return is_string($value) ? $value : null;
    }
}
