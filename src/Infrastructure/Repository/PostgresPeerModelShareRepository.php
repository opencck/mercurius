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

    public function reserve(int $principalId, int $periodStart, string $callKey, string $ref, string $servedAs, string $kind, string $paid, int $tokens, float $usd, ?int $limitTokens, ?float $limitUsd): bool {
        $tx = $this->db->beginTransaction();
        try {
            $call = $tx->execute(
                'INSERT INTO peer_model_calls (principal_id, call_key, ref, served_as, kind, state, paid, period_start, reserved_tokens, reserved_usd)
                 VALUES (?, ?, ?, ?, ?, \'working\', ?, to_timestamp(?), ?, ?) ON CONFLICT (principal_id, call_key) DO NOTHING RETURNING id',
                [$principalId, $callKey, $ref, $servedAs, $kind, $paid, $periodStart, $tokens, $usd],
            )->fetchRow();
            if ($call === null) {
                $tx->commit();
                return true;
            }
            // one conditional update: two calls at the edge of the limit do not both pass
            $reserved = $tx->execute(
                'INSERT INTO peer_model_usage AS u (principal_id, period_start, reserved_tokens, reserved_usd) VALUES (?, to_timestamp(?), ?, ?)
                 ON CONFLICT (principal_id, period_start) DO UPDATE SET reserved_tokens = u.reserved_tokens + excluded.reserved_tokens, reserved_usd = u.reserved_usd + excluded.reserved_usd
                 WHERE (?::bigint IS NULL OR u.tokens + u.reserved_tokens + excluded.reserved_tokens <= ?::bigint)
                   AND (?::numeric IS NULL OR u.usd + u.reserved_usd + excluded.reserved_usd <= ?::numeric)
                 RETURNING u.tokens + u.reserved_tokens AS taken, u.usd + u.reserved_usd AS spent',
                [$principalId, $periodStart, $tokens, $usd, $limitTokens, $limitTokens, $limitUsd, $limitUsd],
            )->fetchRow();
            $within = $reserved !== null
                && ($limitTokens === null || (int) self::intOrNull($reserved['taken'] ?? null) <= $limitTokens)
                && ($limitUsd === null || self::float($reserved['spent'] ?? null) <= $limitUsd + 1e-9);
            if (!$within) {
                $tx->rollback();
                return false;
            }
            $tx->commit();
            return true;
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    public function settle(int $principalId, string $callKey, int $inputTokens, int $outputTokens, float $usd, string $paid, string $state, ?string $errorKind): bool {
        $tx = $this->db->beginTransaction();
        try {
            $call = $tx->execute(
                'UPDATE peer_model_calls SET state = ?, input_tokens = ?, output_tokens = ?, usd = ?, paid = ?, error_kind = ?, finished_at = now()
                 WHERE principal_id = ? AND call_key = ? AND finished_at IS NULL
                 RETURNING period_start, reserved_tokens, reserved_usd',
                [$state, $inputTokens, $outputTokens, $usd, $paid, $errorKind, $principalId, $callKey],
            )->fetchRow();
            if ($call === null) {
                $tx->commit();
                return false;
            }
            $tx->execute(
                'UPDATE peer_model_usage SET tokens = tokens + ?, usd = usd + ?, reserved_tokens = greatest(0, reserved_tokens - ?), reserved_usd = greatest(0, reserved_usd - ?)
                 WHERE principal_id = ? AND period_start = ?',
                [$inputTokens + $outputTokens, $usd, $call['reserved_tokens'] ?? 0, $call['reserved_usd'] ?? 0, $principalId, $call['period_start'] ?? null],
            );
            $tx->commit();
            return true;
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    public function usageOf(int $principalId, int $periodStart): array {
        $row = $this->db->execute(
            'SELECT tokens, usd, reserved_tokens, reserved_usd FROM peer_model_usage WHERE principal_id = ? AND period_start = to_timestamp(?)',
            [$principalId, $periodStart],
        )->fetchRow() ?? [];
        return [
            'tokens' => self::intOrNull($row['tokens'] ?? null) ?? 0,
            'usd' => self::float($row['usd'] ?? null),
            'reservedTokens' => self::intOrNull($row['reserved_tokens'] ?? null) ?? 0,
            'reservedUsd' => self::float($row['reserved_usd'] ?? null),
        ];
    }

    public function sweep(int $before): int {
        $tx = $this->db->beginTransaction();
        try {
            $closed = 0;
            foreach ($tx->execute(
                "UPDATE peer_model_calls SET state = 'lost', finished_at = now() WHERE finished_at IS NULL AND started_at < to_timestamp(?)
                 RETURNING principal_id, period_start, reserved_tokens, reserved_usd",
                [$before],
            ) as $call) {
                $tx->execute(
                    'UPDATE peer_model_usage SET reserved_tokens = greatest(0, reserved_tokens - ?), reserved_usd = greatest(0, reserved_usd - ?) WHERE principal_id = ? AND period_start = ?',
                    [$call['reserved_tokens'] ?? 0, $call['reserved_usd'] ?? 0, $call['principal_id'] ?? 0, $call['period_start'] ?? null],
                );
                $closed++;
            }
            $tx->commit();
            return $closed;
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    public function callOf(int $principalId, string $callKey): ?string {
        $state = $this->db->execute('SELECT state FROM peer_model_calls WHERE principal_id = ? AND call_key = ?', [$principalId, $callKey])->fetchRow()['state'] ?? null;
        return is_string($state) ? $state : null;
    }

    public function callUsage(int $principalId, int $since): array {
        $rows = [];
        foreach ($this->db->execute(
            'SELECT served_as, count(*) AS calls, sum(input_tokens + output_tokens) AS tokens, sum(usd) AS usd FROM peer_model_calls
             WHERE principal_id = ? AND started_at >= to_timestamp(?) AND finished_at IS NOT NULL GROUP BY served_as ORDER BY served_as',
            [$principalId, $since],
        ) as $row) {
            $model = $row['served_as'] ?? null;
            if (is_string($model)) {
                $rows[] = ['model' => $model, 'calls' => self::intOrNull($row['calls'] ?? null) ?? 0, 'tokens' => self::intOrNull($row['tokens'] ?? null) ?? 0, 'usd' => self::float($row['usd'] ?? null)];
            }
        }
        return $rows;
    }

    public function markTold(int $principalId, int $periodStart): bool {
        return $this->db->execute(
            'INSERT INTO peer_model_usage AS u (principal_id, period_start, limit_told) VALUES (?, to_timestamp(?), true)
             ON CONFLICT (principal_id, period_start) DO UPDATE SET limit_told = true WHERE NOT u.limit_told RETURNING 1 AS told',
            [$principalId, $periodStart],
        )->fetchRow() !== null;
    }

    public function givenUsage(int $since): array {
        $rows = [];
        foreach ($this->db->execute(
            'SELECT principal_id, served_as, count(*) AS calls, sum(input_tokens + output_tokens) AS tokens, sum(usd) AS usd FROM peer_model_calls
             WHERE started_at >= to_timestamp(?) AND finished_at IS NOT NULL GROUP BY principal_id, served_as ORDER BY principal_id, served_as',
            [$since],
        ) as $row) {
            $principal = self::intOrNull($row['principal_id'] ?? null);
            $model = $row['served_as'] ?? null;
            if ($principal !== null && is_string($model)) {
                $rows[] = ['principal' => $principal, 'model' => $model, 'calls' => self::intOrNull($row['calls'] ?? null) ?? 0, 'tokens' => self::intOrNull($row['tokens'] ?? null) ?? 0, 'usd' => self::float($row['usd'] ?? null)];
            }
        }
        return $rows;
    }

    public function callCounts(): array {
        $rows = [];
        foreach ($this->db->execute(
            'SELECT state, error_kind, count(*) AS calls, sum(input_tokens + output_tokens) AS tokens FROM peer_model_calls
             WHERE finished_at IS NOT NULL GROUP BY state, error_kind ORDER BY state, error_kind',
        ) as $row) {
            $state = $row['state'] ?? null;
            if (is_string($state)) {
                $rows[] = ['state' => $state, 'error' => self::stringOrNull($row['error_kind'] ?? null), 'calls' => self::intOrNull($row['calls'] ?? null) ?? 0, 'tokens' => self::intOrNull($row['tokens'] ?? null) ?? 0];
            }
        }
        return $rows;
    }

    private static function float(mixed $value): float {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    private static function intOrNull(mixed $value): ?int {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    private static function stringOrNull(mixed $value): ?string {
        return is_string($value) ? $value : null;
    }
}
