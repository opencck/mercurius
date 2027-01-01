<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresExecutor;
use Amp\Postgres\PostgresLink;
use InvalidArgumentException;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\MemberMerge;

/**
 * One transaction: rows that would clash are settled first (the higher project level stays, a duplicate preference or
 * subscription of the leaving member yields, a project or key of the same name is renamed), then every column
 * that points at `members` — found in the catalog, so a table added later is not forgotten — passes to the one who
 * stays, and the leaving member is deleted. A clash nobody foresaw fails the transaction: nothing changes.
 *
 * spec: brief/members.md#связь-аккаунтов
 */
final class PostgresMemberMerge implements MemberMerge {
    /** the advisory lock of the members' roles (PostgresMemberRepository::OWNER_LOCK) */
    private const LOCK = 7_331_002;

    /** tables where a row of the leaving member yields to one of the staying, by the columns that must differ */
    private const YIELD = [
        'member_policies' => [],
        'member_prefs' => [],
        'commit_authors' => [],
        'git_accesses' => ['context', 'origin'],
        'paired_peer_keys' => [],
        'media_prefs' => ['kind'],
        'project_relations' => ['project_id'],
        'project_watches' => ['project_id'],
        'place_streams' => ['messenger', 'chat_id', 'thread_id'],
        'shared_model_usage' => ['period_start'],
        'shared_model_calls' => ['call_key'],
        'peer_posts' => ['message_id'],
        'a2a_tasks' => ['message_id'],
        'app_chat_members' => ['chat_id'],
        'app_layouts' => ['project_key', 'window_key'],
        'app_windows' => ['window_key'],
        'app_chat_marks' => ['chat'],
        'change_notices' => ['conversation_id', 'kind'],
    ];

    /** columns that hold a member without a foreign key */
    private const LOOSE = [
        ['skill_edits', 'member_id'],
        ['mcp_installs', 'installed_by'],
        ['memory_rule_changes', 'holder'],
        ['word_aliases', 'added_by'],
        ['group_ignores', 'added_by'],
        ['model_role_history', 'member_id'],
        ['ssh_keys', 'holder'],
    ];

    private const LEVEL = "CASE %s WHEN 'full' THEN 3 WHEN 'write' THEN 2 ELSE 1 END";

    public function __construct(private readonly PostgresLink $db) {}

    public function merge(int $from, int $into, Role $role, MemberStatus $status): array {
        if ($from === $into) {
            throw new InvalidArgumentException('A member is not merged into themselves');
        }
        $tx = $this->db->beginTransaction();
        try {
            $tx->execute('SELECT pg_advisory_xact_lock(?)', [self::LOCK]);
            $kinds = [];
            foreach ($tx->execute('SELECT id, type FROM members WHERE id IN (?, ?) FOR UPDATE', [$from, $into]) as $row) {
                $kinds[] = $row['type'] ?? null;
            }
            if ($kinds !== ['human', 'human']) {
                throw new InvalidArgumentException('Only two people are merged');
            }
            $renamed = $this->settle($tx, $from, $into);
            foreach (self::LOOSE as [$table, $column]) {
                $tx->execute(sprintf('UPDATE %s SET %s = ? WHERE %s = ?', $table, $column, $column), [$into, $from]);
            }
            foreach ($tx->query(
                "SELECT c.conrelid::regclass::text AS t, a.attname::text AS c FROM pg_constraint c
                 JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY(c.conkey)
                 WHERE c.contype = 'f' AND c.confrelid = 'members'::regclass ORDER BY 1, 2",
            ) as $row) {
                $table = $row['t'] ?? null;
                $column = $row['c'] ?? null;
                if (is_string($table) && is_string($column)) {
                    $tx->execute(sprintf('UPDATE %s SET %s = ? WHERE %s = ?', self::name($table), self::name($column), self::name($column)), [$into, $from]);
                }
            }
            $tx->execute('UPDATE members SET role = ?, status = ? WHERE id = ?', [$role->value, $status->value, $into]);
            $tx->execute('DELETE FROM members WHERE id = ?', [$from]);
            $tx->commit();
            return ['renamed' => $renamed];
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    /** @return list<string> the new names of what was renamed */
    private function settle(PostgresExecutor $tx, int $from, int $into): array {
        // the higher level in a project stays; a project of the one who stays needs no membership
        $tx->execute(
            sprintf('UPDATE project_members t SET access = f.access FROM project_members f
             WHERE t.member_id = ? AND f.member_id = ? AND t.project_id = f.project_id AND %s > %s', sprintf(self::LEVEL, 'f.access'), sprintf(self::LEVEL, 't.access')),
            [$into, $from],
        );
        $tx->execute('DELETE FROM project_members f USING project_members t WHERE f.member_id = ? AND t.member_id = ? AND f.project_id = t.project_id', [$from, $into]);
        $tx->execute('DELETE FROM project_members WHERE member_id = ? AND project_id IN (SELECT id FROM projects WHERE owner_id = ?)', [$from, $into]);
        // the spend of a period counts for both: a merge does not reset a limit
        $tx->execute(
            'UPDATE shared_model_usage t SET tokens = t.tokens + f.tokens, usd = t.usd + f.usd, reserved_tokens = t.reserved_tokens + f.reserved_tokens,
             reserved_usd = t.reserved_usd + f.reserved_usd FROM shared_model_usage f WHERE t.member_id = ? AND f.member_id = ? AND t.period_start = f.period_start',
            [$into, $from],
        );
        // a ban both had stays once; a grant or a limit of models both had — the staying one's
        $tx->execute(
            'UPDATE approval_bans f SET removed_at = now() FROM approval_bans t WHERE f.member_id = ? AND t.member_id = ?
             AND f.removed_at IS NULL AND t.removed_at IS NULL AND f.scope = t.scope AND f.key = t.key',
            [$from, $into],
        );
        $tx->execute(
            "DELETE FROM shared_model_grants f USING shared_model_grants t WHERE f.member_id = ? AND t.member_id = ?
             AND coalesce(f.role, '') = coalesce(t.role, '') AND f.provider = t.provider AND coalesce(f.model, '') = coalesce(t.model, '')",
            [$from, $into],
        );
        $tx->execute('DELETE FROM shared_model_limits f USING shared_model_limits t WHERE f.member_id = ? AND t.member_id = ?', [$from, $into]);
        // the code of the one who leaves is spent: one code per member
        $tx->execute('DELETE FROM link_codes WHERE member_id = ?', [$from]);
        foreach (self::YIELD as $table => $keys) {
            $same = implode('', array_map(static fn(string $k): string => sprintf(' AND f.%s = t.%s', $k, $k), $keys));
            $tx->execute(sprintf('DELETE FROM %s f USING %s t WHERE f.member_id = ? AND t.member_id = ?%s', $table, $table, $same), [$from, $into]);
        }
        $tx->execute(
            'UPDATE approval_grants f SET revoked_at = now() FROM approval_grants t
             WHERE f.member_id = ? AND t.member_id = ? AND f.revoked_at IS NULL AND t.revoked_at IS NULL
             AND f.key = t.key AND COALESCE(f.conversation_id, 0) = COALESCE(t.conversation_id, 0)',
            [$from, $into],
        );
        $renamed = [
            ...$this->rename($tx, 'projects', 'owner_id', 'id', $from, $into, static fn(string $name, int $n): string => sprintf('%s (%d)', $name, $n), true),
            ...$this->rename($tx, 'ssh_keys', 'holder', 'name', $from, $into, static fn(string $name, int $n): string => sprintf('%s-%d', $name, $n), false),
        ];
        // memory and cookies keep the member in a scope of letters
        $tx->execute('DELETE FROM http_cookies f USING http_cookies t WHERE f.scope = ? AND t.scope = ? AND f.host = t.host AND f.name = t.name', ['p' . $from, 'p' . $into]);
        foreach (['http_cookies', 'facts', 'memory_proposals'] as $table) {
            $tx->execute(sprintf('UPDATE %s SET scope = ? WHERE scope = ?', $table), ['p' . $into, 'p' . $from]);
        }
        return $renamed;
    }

    /**
     * Renames what the leaving member holds under a name the staying one already uses.
     *
     * @param \Closure(string, int): string $next
     * @return list<string>
     */
    private function rename(PostgresExecutor $tx, string $table, string $holder, string $key, int $from, int $into, \Closure $next, bool $caseless): array {
        $taken = [];
        foreach ($tx->execute(sprintf('SELECT name FROM %s WHERE %s IN (?, ?)', $table, $holder), [$from, $into]) as $row) {
            $name = $row['name'] ?? null;
            if (is_string($name)) {
                $taken[$caseless ? mb_strtolower($name) : $name] = true;
            }
        }
        $renamed = [];
        foreach ($tx->execute(sprintf(
            'SELECT f.%s AS k, f.name FROM %s f JOIN %s t ON t.%s = ? AND %s WHERE f.%s = ? ORDER BY f.name',
            $key, $table, $table, $holder, $caseless ? 'lower(t.name) = lower(f.name)' : 't.name = f.name', $holder,
        ), [$into, $from]) as $row) {
            $name = $row['name'] ?? null;
            $id = $row['k'] ?? null;
            if (!is_string($name) || $id === null) {
                continue;
            }
            for ($n = 2; isset($taken[$caseless ? mb_strtolower($next($name, $n)) : $next($name, $n)]); $n++);
            $new = $next($name, $n);
            $taken[$caseless ? mb_strtolower($new) : $new] = true;
            $tx->execute(sprintf('UPDATE %s SET name = ? WHERE %s = ? AND %s = ?', $table, $holder, $key), [$new, $from, $id]);
            $renamed[] = $new;
        }
        return $renamed;
    }

    /** A name from the catalog, quoted: `public.table` stays two parts. */
    private static function name(string $name): string {
        return implode('.', array_map(static fn(string $part): string => '"' . str_replace('"', '""', trim($part, '"')) . '"', explode('.', $name)));
    }
}
