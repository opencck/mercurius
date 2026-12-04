<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\AccountLinkRepository;

/** spec: brief/participants.md#связь-учётных-записей */
final class PostgresAccountLinkRepository implements AccountLinkRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function issue(int $principalId, string $hash, int $ttl): void {
        $this->db->execute(
            "INSERT INTO link_codes (principal_id, code_hash, expires_at) VALUES (?, ?, now() + make_interval(secs => ?))
             ON CONFLICT (principal_id) DO UPDATE SET code_hash = EXCLUDED.code_hash, created_at = now(), expires_at = EXCLUDED.expires_at",
            [$principalId, $hash, $ttl],
        );
    }

    public function take(string $hash): ?int {
        $row = $this->db->execute('DELETE FROM link_codes WHERE code_hash = ? RETURNING principal_id, expires_at > now() AS alive', [$hash])->fetchRow();
        $id = $row['principal_id'] ?? null;
        return is_int($id) && ($row['alive'] ?? false) === true ? $id : null;
    }

    public function attempts(string $channel, string $externalId, int $since): int {
        $row = $this->db->execute(
            'SELECT count(*) AS n FROM link_attempts WHERE channel = ? AND external_id = ? AND at >= to_timestamp(?)',
            [$channel, $externalId, $since],
        )->fetchRow();
        $n = $row['n'] ?? 0;
        return is_int($n) ? $n : 0;
    }

    public function attempt(string $channel, string $externalId): void {
        $this->db->execute('INSERT INTO link_attempts (channel, external_id) VALUES (?, ?)', [$channel, $externalId]);
        // attempts older than a day count for nothing
        $this->db->query("DELETE FROM link_attempts WHERE at < now() - interval '1 day'");
    }

    public function pend(int $principalId, string $channel, string $externalId, ?string $name): int {
        $row = $this->db->execute(
            'INSERT INTO link_pending (principal_id, channel, external_id, display_name) VALUES (?, ?, ?, ?) RETURNING id',
            [$principalId, $channel, $externalId, $name],
        )->fetchRow();
        $id = $row['id'] ?? null;
        return is_int($id) ? $id : 0;
    }

    public function pending(int $id): ?array {
        $row = $this->db->execute("SELECT principal_id, channel, external_id, display_name FROM link_pending WHERE id = ? AND created_at > now() - interval '1 day'", [$id])->fetchRow();
        $principal = $row['principal_id'] ?? null;
        $channel = $row['channel'] ?? null;
        $external = $row['external_id'] ?? null;
        if (!is_int($principal) || !is_string($channel) || !is_string($external)) {
            return null;
        }
        $name = $row['display_name'] ?? null;
        return ['principal' => $principal, 'channel' => $channel, 'external' => $external, 'name' => is_string($name) ? $name : null];
    }

    public function dropPending(int $id): void {
        $this->db->execute('DELETE FROM link_pending WHERE id = ?', [$id]);
    }

    public function log(?int $principalId, string $action, string $channel, string $externalId, ?int $mergedFrom = null, array $details = []): void {
        $this->db->execute(
            'INSERT INTO account_links (principal_id, action, channel, external_id, merged_from, details) VALUES (?, ?, ?, ?, ?, ?::jsonb)',
            [$principalId, $action, $channel, $externalId, $mergedFrom, json_encode($details === [] ? new \stdClass() : $details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        );
    }
}
