<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Repository\AccountLinkRepository;

/** spec: brief/participants.md#связь-аккаунтов */
final class PostgresAccountLinkRepository implements AccountLinkRepository {
    public function __construct(private readonly PostgresLink $db) {}

    public function issue(int $memberId, string $hash, int $ttl): void {
        $this->db->execute(
            "INSERT INTO link_codes (member_id, code_hash, expires_at) VALUES (?, ?, now() + make_interval(secs => ?))
             ON CONFLICT (member_id) DO UPDATE SET code_hash = EXCLUDED.code_hash, created_at = now(), expires_at = EXCLUDED.expires_at",
            [$memberId, $hash, $ttl],
        );
    }

    public function take(string $hash): ?int {
        $row = $this->db->execute('DELETE FROM link_codes WHERE code_hash = ? RETURNING member_id, expires_at > now() AS alive', [$hash])->fetchRow();
        $id = $row['member_id'] ?? null;
        return is_int($id) && ($row['alive'] ?? false) === true ? $id : null;
    }

    public function attempts(string $messenger, string $externalId, int $since): int {
        $row = $this->db->execute(
            'SELECT count(*) AS n FROM link_attempts WHERE messenger = ? AND external_id = ? AND at >= to_timestamp(?)',
            [$messenger, $externalId, $since],
        )->fetchRow();
        $n = $row['n'] ?? 0;
        return is_int($n) ? $n : 0;
    }

    public function attempt(string $messenger, string $externalId): void {
        $this->db->execute('INSERT INTO link_attempts (messenger, external_id) VALUES (?, ?)', [$messenger, $externalId]);
        // attempts older than a day count for nothing
        $this->db->query("DELETE FROM link_attempts WHERE at < now() - interval '1 day'");
    }

    public function pend(int $memberId, string $messenger, string $externalId, ?string $name): int {
        $row = $this->db->execute(
            'INSERT INTO link_pending (member_id, messenger, external_id, display_name) VALUES (?, ?, ?, ?) RETURNING id',
            [$memberId, $messenger, $externalId, $name],
        )->fetchRow();
        $id = $row['id'] ?? null;
        return is_int($id) ? $id : 0;
    }

    public function pending(int $id): ?array {
        $row = $this->db->execute("SELECT member_id, messenger, external_id, display_name FROM link_pending WHERE id = ? AND created_at > now() - interval '1 day'", [$id])->fetchRow();
        $member = $row['member_id'] ?? null;
        $messenger = $row['messenger'] ?? null;
        $external = $row['external_id'] ?? null;
        if (!is_int($member) || !is_string($messenger) || !is_string($external)) {
            return null;
        }
        $name = $row['display_name'] ?? null;
        return ['member' => $member, 'messenger' => $messenger, 'external' => $external, 'name' => is_string($name) ? $name : null];
    }

    public function dropPending(int $id): void {
        $this->db->execute('DELETE FROM link_pending WHERE id = ?', [$id]);
    }

    public function log(?int $memberId, string $action, string $messenger, string $externalId, ?int $mergedFrom = null, array $details = []): void {
        $this->db->execute(
            'INSERT INTO account_links (member_id, action, messenger, external_id, merged_from, details) VALUES (?, ?, ?, ?, ?, ?::jsonb)',
            [$memberId, $action, $messenger, $externalId, $mergedFrom, json_encode($details === [] ? new \stdClass() : $details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
        );
    }
}
