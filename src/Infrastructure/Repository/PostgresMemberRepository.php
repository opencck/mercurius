<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Repository\MemberRepository;
use UnexpectedValueException;

final class PostgresMemberRepository implements MemberRepository {
    /** Advisory lock key: only one process creates the owner. */
    private const AGENT_OWNER_LOCK = 7_331_002;

    public function __construct(private readonly PostgresLink $db) {}

    public function agentOwner(): ?Member {
        $row = $this->db->query("SELECT id, type, role, display_name, status FROM members
             WHERE type = 'human' AND status = 'active' AND role IN (SELECT name FROM roles WHERE 'owner' = ANY(permissions))
             ORDER BY id = (SELECT to_member FROM agent_ownership_transfers ORDER BY at DESC, id DESC LIMIT 1) DESC NULLS LAST, id LIMIT 1")->fetchRow();
        return $row === null ? null : self::hydrate($row);
    }

    public function agentOwners(): array {
        $found = [];
        foreach ($this->db->query("SELECT id, type, role, display_name, status FROM members
             WHERE status = 'active' AND role IN (SELECT name FROM roles WHERE 'owner' = ANY(permissions)) ORDER BY id") as $row) {
            $found[] = self::hydrate($row);
        }
        return $found;
    }

    public function countActivePeople(array $roles): int {
        if ($roles === []) {
            return 0;
        }
        $count = $this->db->execute(
            "SELECT count(*) AS n FROM members WHERE type = 'human' AND status = 'active' AND role = ANY(?::text[])",
            ['{' . implode(',', $roles) . '}'],
        )->fetchRow()['n'] ?? 0;
        return is_int($count) ? $count : 0;
    }

    public function addAgentOwner(int $to): bool {
        // the first role of the list that has the permission owner: admin, unless the owners changed it
        $role = Role::agentOwnerRoles()[0] ?? null;
        if ($role === null) {
            return false;
        }
        $row = $this->db->execute(
            "UPDATE members SET role = ? WHERE id = ? AND status = 'active' AND role NOT IN (SELECT name FROM roles WHERE 'owner' = ANY(permissions))
             RETURNING id",
            [$role, $to],
        )->fetchRow();
        return $row !== null;
    }

    public function formerAgentOwners(): array {
        $former = [];
        foreach ($this->db->query(
            "SELECT t.from_member AS id, extract(epoch FROM max(t.at))::bigint AS until FROM agent_ownership_transfers t
             JOIN members p ON p.id = t.from_member WHERE p.role NOT IN (SELECT name FROM roles WHERE 'owner' = ANY(permissions)) GROUP BY t.from_member",
        ) as $row) {
            $id = $row['id'] ?? null;
            $until = $row['until'] ?? null;
            if (is_int($id) && is_int($until)) {
                $former[$id] = $until;
            }
        }
        return $former;
    }

    public function find(int $id): ?Member {
        $row = $this->db->execute('SELECT id, type, role, display_name, status FROM members WHERE id = ?', [$id])->fetchRow();

        return $row === null ? null : self::hydrate($row);
    }

    public function findMany(array $ids): array {
        if ($ids === []) {
            return [];
        }
        $found = [];
        foreach ($this->db->execute('SELECT id, type, role, display_name, status FROM members WHERE id = ANY(?::bigint[])', [array_values(array_unique($ids))]) as $row) {
            $member = self::hydrate($row);
            $found[$member->id] = $member;
        }
        return $found;
    }

    public function findByMessengerAccount(string $messenger, string $externalId): ?Member {
        // spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — a member who wrote into a place from the client app is
        //       the member of their ws account; the id cannot come from Telegram or Slack (see RelayedSender)
        $relayed = \OpenCCK\Domain\Messenger\RelayedSender::wsAccount($messenger, $externalId);
        if ($relayed !== null) {
            [$messenger, $externalId] = [\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, $relayed];
        }
        $row = $this->db->execute(
            'SELECT p.id, p.type, p.role, p.display_name, p.status FROM messenger_accounts i JOIN members p ON p.id = i.member_id
             WHERE i.messenger = ? AND i.external_id = ?',
            [$messenger, $externalId],
        )->fetchRow();

        return $row === null ? null : self::hydrate($row);
    }

    public function externalId(int $memberId, string $messenger): ?string {
        $row = $this->db->execute(
            'SELECT external_id FROM messenger_accounts WHERE member_id = ? AND messenger = ? ORDER BY external_id LIMIT 1',
            [$memberId, $messenger],
        )->fetchRow();
        $id = $row['external_id'] ?? null;

        return is_string($id) ? $id : null;
    }

    public function bindMessengerAccount(int $memberId, string $messenger, string $externalId): void {
        $this->db->execute('INSERT INTO messenger_accounts (messenger, external_id, member_id) VALUES (?, ?, ?) ON CONFLICT (messenger, external_id) DO NOTHING', [$messenger, $externalId, $memberId]);
    }

    public function messengerAccounts(int $memberId): array {
        $found = [];
        foreach ($this->db->execute('SELECT messenger, external_id FROM messenger_accounts WHERE member_id = ? ORDER BY messenger, external_id', [$memberId]) as $row) {
            $messenger = $row['messenger'] ?? null;
            $id = $row['external_id'] ?? null;
            if (is_string($messenger) && is_string($id) && !isset($found[$messenger])) {
                $found[$messenger] = $id;
            }
        }
        return $found;
    }

    public function seen(string $messenger, string $externalId, \DateTimeImmutable $at, ?string $name = null): void {
        // a minute is precise enough: a burst of messages does not write the row on each one
        $this->db->execute(
            "UPDATE messenger_accounts SET last_seen_at = ? WHERE messenger = ? AND external_id = ?
             AND (last_seen_at IS NULL OR last_seen_at < ?::timestamptz - interval '1 minute' OR last_seen_at > ?::timestamptz)",
            [$at->format(DATE_ATOM), $messenger, $externalId, $at->format(DATE_ATOM), $at->format(DATE_ATOM)],
        );
        $name = $name === null ? '' : mb_substr(trim($name), 0, 200);
        if ($name === '') {
            return;
        }
        // spec: brief/members.md#имя-участника — the name follows the only account of a person
        $this->db->execute(
            "UPDATE members p SET display_name = ? FROM messenger_accounts i
             WHERE i.member_id = p.id AND i.messenger = ? AND i.external_id = ? AND p.type = 'human' AND p.display_name IS DISTINCT FROM ?
               AND (SELECT count(*) FROM messenger_accounts a WHERE a.member_id = p.id) = 1",
            [$name, $messenger, $externalId, $name],
        );
    }

    public function lastSeen(int $memberId): array {
        $messengers = [];
        foreach ($this->db->execute(
            'SELECT messenger, max(last_seen_at) AS at FROM messenger_accounts WHERE member_id = ? AND last_seen_at IS NOT NULL
             GROUP BY messenger ORDER BY at DESC, messenger',
            [$memberId],
        ) as $row) {
            $messenger = $row['messenger'] ?? null;
            if (is_string($messenger)) {
                $messengers[] = $messenger;
            }
        }
        return $messengers;
    }

    public function moveMessengerAccount(string $messenger, string $externalId, int $to): void {
        $this->db->execute(
            'INSERT INTO messenger_accounts (messenger, external_id, member_id) VALUES (?, ?, ?)
             ON CONFLICT (messenger, external_id) DO UPDATE SET member_id = EXCLUDED.member_id',
            [$messenger, $externalId, $to],
        );
    }

    public function unbindMessengerAccount(int $memberId, string $messenger): bool {
        // the last account stays: without one the member could not write at all
        $row = $this->db->execute(
            'DELETE FROM messenger_accounts WHERE member_id = ? AND messenger = ?
             AND (SELECT count(*) FROM messenger_accounts WHERE member_id = ? AND messenger <> ?) > 0 RETURNING 1 AS gone',
            [$memberId, $messenger, $memberId, $messenger],
        )->fetchRow();
        return $row !== null;
    }

    public function ensureAgentOwner(string $messenger, string $externalId, ?string $displayName): Member {
        $tx = $this->db->beginTransaction();
        try {
            $tx->execute('SELECT pg_advisory_xact_lock(?)', [self::AGENT_OWNER_LOCK]);
            $row = $tx->execute(
                'SELECT p.id, p.type, p.role, p.display_name, p.status FROM messenger_accounts i JOIN members p ON p.id = i.member_id
                 WHERE i.messenger = ? AND i.external_id = ?',
                [$messenger, $externalId],
            )->fetchRow()
                ?? $tx->execute(
                    "INSERT INTO members (type, role, display_name) VALUES ('human', 'admin', ?) RETURNING id, type, role, display_name, status",
                    [$displayName],
                )->fetchRow();
            if ($row === null) {
                throw new UnexpectedValueException('Owner was not created');
            }
            $agentOwner = self::hydrate($row);
            $tx->execute(
                'INSERT INTO messenger_accounts (messenger, external_id, member_id) VALUES (?, ?, ?)
                 ON CONFLICT (messenger, external_id) DO NOTHING',
                [$messenger, $externalId, $agentOwner->id],
            );
            $tx->commit();
            return $agentOwner;
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    public function createAgent(string $name, Role $role): Member {
        // spec: brief/members.md#передача-владения — pairing makes no owner: a paired agent becomes one only by /owner
        if ($role->isAgentOwner()) {
            throw new \InvalidArgumentException('An agent gets no owner role');
        }
        $tx = $this->db->beginTransaction();
        try {
            $tx->execute('SELECT pg_advisory_xact_lock(?, hashtext(?))', [self::AGENT_OWNER_LOCK, 'a2a:' . $name]);
            $found = $tx->execute(
                'SELECT p.id FROM messenger_accounts i JOIN members p ON p.id = i.member_id WHERE i.messenger = ? AND i.external_id = ?',
                ['a2a', $name],
            )->fetchRow();
            $row = isset($found['id']) && is_int($found['id'])
                ? $tx->execute(
                    "UPDATE members SET role = ?, status = 'active', display_name = ? WHERE id = ? RETURNING id, type, role, display_name, status",
                    [$role->value, $name, $found['id']],
                )->fetchRow()
                : $tx->execute(
                    "INSERT INTO members (type, role, display_name, status) VALUES ('agent', ?, ?, 'active') RETURNING id, type, role, display_name, status",
                    [$role->value, $name],
                )->fetchRow();
            if ($row === null) {
                throw new UnexpectedValueException('Agent was not created');
            }
            $agent = self::hydrate($row);
            $tx->execute(
                'INSERT INTO messenger_accounts (messenger, external_id, member_id) VALUES (?, ?, ?) ON CONFLICT (messenger, external_id) DO NOTHING',
                ['a2a', $name, $agent->id],
            );
            $tx->commit();
            return $agent;
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    public function createVisitor(string $messenger, string $externalId, ?string $displayName): Member {
        $tx = $this->db->beginTransaction();
        try {
            // Serialises two first messages of the same visitor: one visitor, one card.
            $tx->execute('SELECT pg_advisory_xact_lock(?, hashtext(?))', [self::AGENT_OWNER_LOCK, $messenger . ':' . $externalId]);
            $row = $tx->execute(
                'SELECT p.id, p.type, p.role, p.display_name, p.status FROM messenger_accounts i JOIN members p ON p.id = i.member_id
                 WHERE i.messenger = ? AND i.external_id = ?',
                [$messenger, $externalId],
            )->fetchRow() ?? $tx->execute(
                "INSERT INTO members (type, role, display_name, status) VALUES ('human', 'reader', ?, 'pending')
                 RETURNING id, type, role, display_name, status",
                [$displayName],
            )->fetchRow();
            if ($row === null) {
                throw new UnexpectedValueException('Visitor was not created');
            }
            $visitor = self::hydrate($row);
            $tx->execute(
                'INSERT INTO messenger_accounts (messenger, external_id, member_id) VALUES (?, ?, ?)
                 ON CONFLICT (messenger, external_id) DO NOTHING',
                [$messenger, $externalId, $visitor->id],
            );
            $tx->commit();
            return $visitor;
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    public function decideVisitor(int $id, Role $role, MemberStatus $status): ?Member {
        $row = $this->db->execute(
            "UPDATE members SET role = ?, status = ? WHERE id = ? AND status = 'pending'
             RETURNING id, type, role, display_name, status",
            [$role->value, $status->value, $id],
        )->fetchRow();

        return $row === null ? null : self::hydrate($row);
    }

    public function setRole(int $id, Role $role, MemberStatus $status): ?Member {
        $keeps = $role->isAgentOwner() && $status === MemberStatus::Active;
        $tx = $this->db->beginTransaction();
        try {
            $tx->execute('SELECT pg_advisory_xact_lock(?)', [self::AGENT_OWNER_LOCK]);
            // spec: brief/members.md#свои-роли — an agent becomes an owner only by /owner, and the last person who owns keeps the role
            $row = $tx->execute(
                "UPDATE members SET role = ?, status = ? WHERE id = ? AND (type = 'human' OR NOT ?::boolean)
                   AND (?::boolean OR NOT (type = 'human' AND status = 'active' AND role IN (SELECT name FROM roles WHERE 'owner' = ANY(permissions)))
                        OR EXISTS (SELECT 1 FROM members o WHERE o.id <> ? AND o.type = 'human' AND o.status = 'active'
                                   AND o.role IN (SELECT name FROM roles WHERE 'owner' = ANY(permissions))))
                 RETURNING id, type, role, display_name, status",
                [$role->value, $status->value, $id, $role->isAgentOwner(), $keeps, $id],
            )->fetchRow();
            $tx->commit();
            return $row === null ? null : self::hydrate($row);
        } finally {
            if ($tx->isActive()) {
                $tx->rollback();
            }
        }
    }

    public function all(): array {
        $found = [];
        foreach ($this->db->query('SELECT id, type, role, display_name, status FROM members ORDER BY id') as $row) {
            $found[] = self::hydrate($row);
        }
        return $found;
    }

    /** @param array<string, mixed> $row */
    private static function hydrate(array $row): Member {
        $id = $row['id'] ?? null;
        $type = $row['type'] ?? null;
        $role = $row['role'] ?? null;
        if (!is_int($id) || $id < 1 || !is_string($type) || !is_string($role)) {
            throw new UnexpectedValueException('Malformed members row');
        }
        $name = isset($row['display_name']) && is_string($row['display_name']) ? $row['display_name'] : null;
        $status = isset($row['status']) && is_string($row['status']) ? MemberStatus::from($row['status']) : MemberStatus::Active;
        return new Member($id, MemberType::from($type), Role::from($role), $name, $status);
    }
}
