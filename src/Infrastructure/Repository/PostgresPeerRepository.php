<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use OpenCCK\Domain\Peer\A2aTask;
use OpenCCK\Domain\Peer\AgentKnock;
use OpenCCK\Domain\Peer\OutgoingA2aTask;
use OpenCCK\Domain\Peer\OutboundPeer;
use OpenCCK\Domain\Repository\PeerRepository;
use UnexpectedValueException;

final class PostgresPeerRepository implements PeerRepository {
    private const TASK = 'id, member_id, context_id, message_id, state, run_id, result, depth, path::text AS path, leader_run, parent_task';
    private const OUT = 'id, peer, remote_id, member_id, messenger, chat_id, task, state, result, leader_run_id, context_id';
    private const REQUEST = 'id, fingerprint, name, url, transport, status';
    private const OPEN = "('TASK_STATE_SUBMITTED', 'TASK_STATE_WORKING')";

    public function __construct(private readonly PostgresLink $db) {}

    public function allowKey(int $memberId, string $name, string $fingerprint): void {
        $this->db->execute(
            'INSERT INTO paired_peer_keys (member_id, name, fingerprint) VALUES (?, ?, ?)
             ON CONFLICT (member_id) DO UPDATE SET fingerprint = excluded.fingerprint, created_at = now(), revoked_at = NULL',
            [$memberId, $name, $fingerprint],
        );
    }

    public function revokeKey(string $name): bool {
        return $this->db->execute('UPDATE paired_peer_keys SET revoked_at = now() WHERE name = ? AND revoked_at IS NULL RETURNING name', [$name])->fetchRow() !== null;
    }

    public function restoreKey(string $fingerprint): ?int {
        $row = $this->db->execute('UPDATE paired_peer_keys SET revoked_at = NULL WHERE fingerprint = ? RETURNING member_id', [$fingerprint])->fetchRow();
        return isset($row['member_id']) && is_int($row['member_id']) ? $row['member_id'] : null;
    }

    public function memberByFingerprint(string $fingerprint): ?int {
        $row = $this->db->execute('SELECT member_id FROM paired_peer_keys WHERE fingerprint = ? AND revoked_at IS NULL', [$fingerprint])->fetchRow();
        return isset($row['member_id']) && is_int($row['member_id']) ? $row['member_id'] : null;
    }

    /** @return list<array{name: string, fingerprint: string, member: int, revoked: bool}> */
    public function keys(): array {
        $found = [];
        foreach ($this->db->query('SELECT name, fingerprint, member_id, revoked_at IS NOT NULL AS revoked FROM paired_peer_keys ORDER BY name') as $row) {
            if (isset($row['name'], $row['fingerprint'], $row['member_id']) && is_string($row['name']) && is_string($row['fingerprint']) && is_int($row['member_id'])) {
                $found[] = ['name' => $row['name'], 'fingerprint' => $row['fingerprint'], 'member' => $row['member_id'], 'revoked' => ($row['revoked'] ?? false) === true];
            }
        }
        return $found;
    }

    public function requestAccess(string $fingerprint, string $name, string $url, string $transport, int $maxPending): ?array {
        $kept = $this->request('SELECT ' . self::REQUEST . ' FROM agent_knocks WHERE fingerprint = ?', [$fingerprint]);
        if ($kept !== null) {
            return [$kept, false];
        }
        // the cap is checked in the insert itself: two knocks at once cannot both pass it
        $made = $this->request(
            "INSERT INTO agent_knocks (fingerprint, name, url, transport)
             SELECT ?, ?, ?, ? WHERE (SELECT count(*) FROM agent_knocks WHERE status = 'pending') < ?
             ON CONFLICT (fingerprint) DO NOTHING RETURNING " . self::REQUEST,
            [$fingerprint, $name, $url, $transport, $maxPending],
        );
        if ($made !== null) {
            return [$made, true];
        }
        $kept = $this->request('SELECT ' . self::REQUEST . ' FROM agent_knocks WHERE fingerprint = ?', [$fingerprint]);
        return $kept === null ? null : [$kept, false];
    }

    public function decideRequest(int $id, string $status): ?AgentKnock {
        return $this->request(
            "UPDATE agent_knocks SET status = ?, decided_at = now() WHERE id = ? AND status = 'pending' RETURNING " . self::REQUEST,
            [$status, $id],
        );
    }

    public function dropRequest(int $id): void {
        $this->db->execute("DELETE FROM agent_knocks WHERE id = ? AND status = 'pending'", [$id]);
    }

    /** @param list<int|string> $params */
    private function request(string $sql, array $params): ?AgentKnock {
        $row = $this->db->execute($sql, $params)->fetchRow() ?? [];
        $id = $row['id'] ?? null;
        $fingerprint = $row['fingerprint'] ?? null;
        $name = $row['name'] ?? null;
        $url = $row['url'] ?? null;
        $transport = $row['transport'] ?? null;
        $status = $row['status'] ?? null;
        if (!is_int($id) || !is_string($fingerprint) || !is_string($name) || !is_string($url) || !is_string($transport) || !is_string($status)) {
            return null;
        }
        return new AgentKnock($id, $fingerprint, $name, $url, $transport, $status);
    }

    public function useNonce(string $nonce): bool {
        $this->db->execute("DELETE FROM a2a_nonces WHERE seen_at < now() - interval '15 minutes'");
        return $this->db->execute('INSERT INTO a2a_nonces (nonce) VALUES (?) ON CONFLICT DO NOTHING RETURNING nonce', [$nonce])->fetchRow() !== null;
    }

    public function task(string $id): ?A2aTask {
        $row = $this->db->execute('SELECT ' . self::TASK . ' FROM a2a_tasks WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::taskRow($row);
    }

    public function taskByMessage(int $memberId, string $messageId): ?A2aTask {
        $row = $this->db->execute('SELECT ' . self::TASK . ' FROM a2a_tasks WHERE member_id = ? AND message_id = ?', [$memberId, $messageId])->fetchRow();
        return $row === null ? null : self::taskRow($row);
    }

    public function createTask(string $id, int $memberId, string $contextId, string $messageId, string $state, int $depth = 0, array $path = [], ?int $leaderRun = null, ?string $parentTask = null): bool {
        return $this->db->execute(
            'INSERT INTO a2a_tasks (id, member_id, context_id, message_id, state, depth, path, leader_run, parent_task) VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?) ON CONFLICT DO NOTHING RETURNING id',
            [$id, $memberId, $contextId, $messageId, $state, $depth, json_encode($path, JSON_THROW_ON_ERROR), $leaderRun, $parentTask],
        )->fetchRow() !== null;
    }

    public function taskByRun(int $runId): ?A2aTask {
        $row = $this->db->execute('SELECT ' . self::TASK . ' FROM a2a_tasks WHERE run_id = ? ORDER BY created_at DESC LIMIT 1', [$runId])->fetchRow();
        return $row === null ? null : self::taskRow($row);
    }

    public function updateTask(string $id, string $state, ?int $runId, ?string $result): void {
        $this->db->execute(
            'UPDATE a2a_tasks SET state = ?, run_id = coalesce(?, run_id), result = coalesce(?, result), updated_at = now() WHERE id = ?',
            [$state, $runId, $result, $id],
        );
    }

    public function contextTurns(int $memberId, string $contextId): int {
        $row = $this->db->execute('SELECT count(*) AS n FROM a2a_tasks WHERE member_id = ? AND context_id = ?', [$memberId, $contextId])->fetchRow();
        return isset($row['n']) && is_int($row['n']) ? $row['n'] : 0;
    }

    public function stale(DateTimeImmutable $before): array {
        $found = [];
        foreach ($this->db->execute('SELECT ' . self::TASK . ' FROM a2a_tasks WHERE state IN ' . self::OPEN . ' AND updated_at < to_timestamp(?)', [$before->getTimestamp()]) as $row) {
            $found[] = self::taskRow($row);
        }
        return $found;
    }

    /** @param array<array-key, mixed>|null $card */
    public function addPeer(string $name, string $url, string $secret, string $publicKey, ?array $card, string $identity = ''): void {
        $this->db->execute(
            'INSERT INTO outbound_peers (name, url, secret, public_key, card, identity) VALUES (?, ?, ?, ?, ?::jsonb, ?)
             ON CONFLICT (name) DO UPDATE SET url = excluded.url, secret = excluded.secret, public_key = excluded.public_key, card = excluded.card, identity = excluded.identity',
            [$name, $url, $secret, $publicKey, $card === null ? null : json_encode($card, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $identity],
        );
    }

    public function setIdentity(string $name, string $identity): bool {
        return $this->db->execute('UPDATE outbound_peers SET identity = ? WHERE name = ? RETURNING name', [$identity, $name])->fetchRow() !== null;
    }

    public function setKeep(string $name, bool $keep): bool {
        return $this->db->execute('UPDATE outbound_peers SET keep = ? WHERE name = ? RETURNING name', [$keep, $name])->fetchRow() !== null;
    }

    public function suspendPeer(string $name, string $publicKey, string $reason): bool {
        return $this->db->execute('UPDATE outbound_peers SET suspended_at = now(), suspended_reason = ? WHERE name = ? AND public_key = ? AND suspended_at IS NULL RETURNING name', [$reason, $name, $publicKey])->fetchRow() !== null;
    }

    public function resumePeer(string $name): void {
        $this->db->execute('UPDATE outbound_peers SET suspended_at = NULL, suspended_reason = NULL WHERE name = ?', [$name]);
    }

    public function peer(string $name): ?OutboundPeer {
        $row = $this->db->execute('SELECT name, url, secret, public_key, card::text AS card, identity, keep, extract(epoch FROM suspended_at)::bigint AS suspended_at, suspended_reason FROM outbound_peers WHERE name = ?', [$name])->fetchRow();
        return $row === null ? null : self::peerRow($row);
    }

    public function peers(): array {
        $found = [];
        foreach ($this->db->query('SELECT name, url, secret, public_key, card::text AS card, identity, keep, extract(epoch FROM suspended_at)::bigint AS suspended_at, suspended_reason FROM outbound_peers ORDER BY name') as $row) {
            $found[] = self::peerRow($row);
        }
        return $found;
    }

    public function removePeer(string $name): bool {
        return $this->db->execute('DELETE FROM outbound_peers WHERE name = ? RETURNING name', [$name])->fetchRow() !== null;
    }

    public function renamePeer(string $old, string $new, bool $admission): int {
        $tx = $this->db->beginTransaction();
        try {
            $rows = $admission
                ? $tx->execute('UPDATE paired_peer_keys SET name = ? WHERE name = ?', [$new, $old])->getRowCount() ?? 0
                : $tx->execute('UPDATE outbound_peers SET name = ? WHERE name = ?', [$new, $old])->getRowCount() ?? 0;
            $rows += $tx->execute('UPDATE peer_hidden SET name = ? WHERE name = ?', [$new, $old])->getRowCount() ?? 0;
            $rows += $tx->execute('UPDATE a2a_outgoing_tasks SET peer = ? WHERE peer = ?', [$new, $old])->getRowCount() ?? 0;
            $tx->commit();
            return $rows;
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    public function renameProvider(string $from, string $to): int {
        // the provider name is followed by a colon, so "peer-north" does not catch "peer-northern"
        $list = '(^|[,;[:space:]])' . preg_quote($from) . ':';
        $tx = $this->db->beginTransaction();
        try {
            $rows = $tx->execute('UPDATE model_roles SET provider = ? WHERE provider = ?', [$to, $from])->getRowCount() ?? 0;
            $rows += $tx->execute("UPDATE conversations SET model = regexp_replace(model, ?, ?, 'g') WHERE model ~ ?", [$list, '\\1' . $to . ':', $list])->getRowCount() ?? 0;
            $rows += $tx->execute('UPDATE media_prefs SET model = ? || substr(model, ?) WHERE starts_with(model, ?)', [$to . ':', strlen($from) + 2, $from . ':'])->getRowCount() ?? 0;
            $tx->commit();
            return $rows;
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    public function hidden(): array {
        $names = [];
        foreach ($this->db->query('SELECT name FROM peer_hidden ORDER BY name') as $row) {
            if (isset($row['name']) && is_string($row['name'])) {
                $names[] = $row['name'];
            }
        }
        return $names;
    }

    public function setHidden(string $name, bool $hidden): bool {
        return ($hidden
            ? $this->db->execute('INSERT INTO peer_hidden (name) VALUES (?) ON CONFLICT DO NOTHING RETURNING name', [$name])
            : $this->db->execute('DELETE FROM peer_hidden WHERE name = ? RETURNING name', [$name]))->fetchRow() !== null;
    }

    public function addOutgoing(string $peer, string $remoteId, int $memberId, string $messenger, string $chatId, string $task, string $state, ?int $leaderRun = null, string $contextId = ''): OutgoingA2aTask {
        $row = $this->db->execute(
            'INSERT INTO a2a_outgoing_tasks (peer, remote_id, member_id, messenger, chat_id, task, state, leader_run_id, context_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING ' . self::OUT,
            [$peer, $remoteId, $memberId, $messenger, $chatId, $task, $state, $leaderRun, $contextId],
        )->fetchRow();
        return self::outRow($row ?? throw new UnexpectedValueException('Outgoing task was not created'));
    }

    public function openOutgoing(int $limit): array {
        $found = [];
        foreach ($this->db->execute('SELECT ' . self::OUT . ' FROM a2a_outgoing_tasks WHERE state IN ' . self::OPEN . ' ORDER BY polled_at NULLS FIRST, id LIMIT ?', [$limit]) as $row) {
            $found[] = self::outRow($row);
        }
        return $found;
    }

    public function findOutgoing(int $id): ?OutgoingA2aTask {
        $row = $this->db->execute('SELECT ' . self::OUT . ' FROM a2a_outgoing_tasks WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::outRow($row);
    }

    public function markPolled(int $id): void {
        $this->db->execute('UPDATE a2a_outgoing_tasks SET polled_at = now() WHERE id = ?', [$id]);
    }

    public function staleOutgoing(int $seconds, int $limit): array {
        $found = [];
        foreach ($this->db->execute(
            'SELECT ' . self::OUT . ' FROM a2a_outgoing_tasks WHERE state IN ' . self::OPEN . ' AND created_at < now() - make_interval(secs => ?) ORDER BY id LIMIT ?',
            [$seconds, $limit],
        ) as $row) {
            $found[] = self::outRow($row);
        }
        return $found;
    }

    public function recordRemoteSpend(int $id, ?int $remoteRun, int $tokens, ?float $usd): void {
        $this->db->execute('UPDATE a2a_outgoing_tasks SET remote_run = ?, remote_tokens = ?, remote_usd = ? WHERE id = ?', [$remoteRun, $tokens, $usd, $id]);
    }

    public function outgoingOfRun(int $runId): array {
        $found = [];
        foreach ($this->db->execute('SELECT peer, remote_id, state, remote_run, remote_tokens, remote_usd FROM a2a_outgoing_tasks WHERE leader_run_id = ? ORDER BY id', [$runId]) as $row) {
            $run = $row['remote_run'] ?? null;
            $tokens = $row['remote_tokens'] ?? 0;
            $usd = $row['remote_usd'] ?? null;
            $found[] = [
                'peer' => self::str($row, 'peer'),
                'remote' => self::str($row, 'remote_id'),
                'state' => self::str($row, 'state'),
                'run' => is_int($run) ? $run : null,
                'tokens' => is_int($tokens) ? $tokens : 0,
                'usd' => is_float($usd) ? $usd : (is_int($usd) ? (float) $usd : null),
            ];
        }
        return $found;
    }

    public function finishOutgoing(int $id, string $state, ?string $result): bool {
        return $this->db->execute(
            'UPDATE a2a_outgoing_tasks SET state = ?, result = ?, updated_at = now() WHERE id = ? AND state IN (?, ?) RETURNING id',
            [$state, $result, $id, A2aTask::SUBMITTED, A2aTask::WORKING],
        )->fetchRow() !== null;
    }

    /** @param array<string, mixed> $row */
    private static function taskRow(array $row): A2aTask {
        return new A2aTask(
            self::str($row, 'id'),
            self::int($row, 'member_id'),
            self::str($row, 'context_id'),
            self::str($row, 'message_id'),
            self::str($row, 'state'),
            isset($row['run_id']) && is_int($row['run_id']) ? $row['run_id'] : null,
            isset($row['result']) && is_string($row['result']) ? $row['result'] : null,
            isset($row['depth']) && is_int($row['depth']) ? $row['depth'] : 0,
            self::path($row),
            isset($row['leader_run']) && is_int($row['leader_run']) ? $row['leader_run'] : null,
            isset($row['parent_task']) && is_string($row['parent_task']) ? $row['parent_task'] : null,
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function path(array $row): array {
        if (!isset($row['path']) || !is_string($row['path'])) {
            return [];
        }
        /** @var mixed $decoded */
        $decoded = json_decode($row['path'], true, 4, JSON_THROW_ON_ERROR);
        $path = [];
        /** @var mixed $item */
        foreach (is_array($decoded) ? $decoded : [] as $item) {
            if (is_string($item)) {
                $path[] = $item;
            }
        }
        return $path;
    }

    /** @param array<string, mixed> $row */
    private static function peerRow(array $row): OutboundPeer {
        $card = null;
        if (isset($row['card']) && is_string($row['card'])) {
            /** @var mixed $decoded */
            $decoded = json_decode($row['card'], true, 32, JSON_THROW_ON_ERROR);
            $card = is_array($decoded) ? $decoded : null;
        }
        $suspended = isset($row['suspended_at']) && is_int($row['suspended_at']) ? new DateTimeImmutable('@' . $row['suspended_at']) : null;
        return new OutboundPeer(self::str($row, 'name'), self::str($row, 'url'), self::str($row, 'secret'), self::str($row, 'public_key'), $card, self::str($row, 'identity'), ($row['keep'] ?? false) === true, $suspended, $suspended === null ? null : self::str($row, 'suspended_reason'));
    }

    /** @param array<string, mixed> $row */
    private static function outRow(array $row): OutgoingA2aTask {
        return new OutgoingA2aTask(
            self::int($row, 'id'),
            self::str($row, 'peer'),
            self::str($row, 'remote_id'),
            self::int($row, 'member_id'),
            self::str($row, 'messenger'),
            self::str($row, 'chat_id'),
            self::str($row, 'task'),
            self::str($row, 'state'),
            isset($row['result']) && is_string($row['result']) ? $row['result'] : null,
            isset($row['leader_run_id']) && is_int($row['leader_run_id']) ? $row['leader_run_id'] : null,
            isset($row['context_id']) && is_string($row['context_id']) ? $row['context_id'] : '',
        );
    }

    /** @param array<string, mixed> $row */
    private static function str(array $row, string $key): string {
        return isset($row[$key]) && is_string($row[$key]) ? $row[$key] : throw new UnexpectedValueException('Malformed peer row: ' . $key);
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $key): int {
        return isset($row[$key]) && is_int($row[$key]) ? $row[$key] : throw new UnexpectedValueException('Malformed peer row: ' . $key);
    }
}
