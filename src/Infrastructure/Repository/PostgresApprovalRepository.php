<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Repository;

use Amp\Postgres\PostgresLink;
use DateTimeImmutable;
use DateTimeInterface;
use OpenCCK\Domain\Agent\Approval;
use OpenCCK\Domain\Agent\ApprovalStatus;
use OpenCCK\Domain\Agent\Grant;
use OpenCCK\Domain\Agent\GrantRequest;
use OpenCCK\Domain\Repository\ApprovalRepository;
use UnexpectedValueException;

/**
 * spec: brief/agent-loop.md#приостановленный-вызов-и-исход — the decision is fixed atomically before the card is edited
 * ref: references/hermes-agent/plugins/platforms/telegram/adapter.py@e96221fa:L4347-L4389 (_handle_exec_approval_callback)
 *      — "resolve, then draw"; hermes pops in-memory state, we decide by a conditional UPDATE
 */
final class PostgresApprovalRepository implements ApprovalRepository {
    private const COLUMNS = 'id, run_id, call_id, member_id, tool, summary, grant_key, status, reason, card_chat_id, card_message_id, extract(epoch FROM created_at)::float8 AS created_epoch, wide_key, status_message_id, choice, scope_key';
    private const GRANT = 'id, member_id, key, conversation_id, outside, uses, label, extract(epoch FROM created_at)::bigint AS created';

    public function __construct(private readonly PostgresLink $db) {}

    public function create(int $runId, string $callId, int $memberId, string $tool, string $summary, ?string $grantKey, DateTimeImmutable $expiresAt): Approval {
        $row = $this->db->execute(
            "INSERT INTO approvals (run_id, call_id, member_id, tool, summary, grant_key, status, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, 'pending', ?) RETURNING " . self::COLUMNS,
            [$runId, $callId, $memberId, $tool, $summary, $grantKey, $expiresAt->format(DateTimeInterface::ATOM)],
        )->fetchRow();
        return self::approval($row ?? []);
    }

    public function find(int $id): ?Approval {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM approvals WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::approval($row);
    }

    public function forCall(int $runId, string $callId): ?Approval {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM approvals WHERE run_id = ? AND call_id = ?', [$runId, $callId])->fetchRow();
        return $row === null ? null : self::approval($row);
    }

    public function decide(int $id, ApprovalStatus $status, ?string $reason, ?int $decidedBy): ?Approval {
        $row = $this->db->execute(
            "UPDATE approvals SET status = ?, reason = ?, decided_by = ?, decided_at = now()
             WHERE id = ? AND status = 'pending' AND (?::text = 'expired' OR expires_at > now()) RETURNING " . self::COLUMNS,
            [$status->value, $reason, $decidedBy, $id, $status->value],
        )->fetchRow();
        return $row === null ? null : self::approval($row);
    }

    public function due(DateTimeImmutable $now): array {
        $approvals = [];
        foreach ($this->db->execute(
            "SELECT " . self::COLUMNS . " FROM approvals WHERE status = 'pending' AND expires_at <= ? ORDER BY id",
            [$now->format(DateTimeInterface::ATOM)],
        ) as $row) {
            $approvals[] = self::approval($row);
        }
        return $approvals;
    }

    public function lastOfRun(int $runId): ?Approval {
        $row = $this->db->execute('SELECT ' . self::COLUMNS . ' FROM approvals WHERE run_id = ? ORDER BY id DESC LIMIT 1', [$runId])->fetchRow();
        return $row === null ? null : self::approval($row);
    }

    public function setStatusMessage(int $id, string $messageId): void {
        $this->db->execute('UPDATE approvals SET status_message_id = ? WHERE id = ?', [$messageId, $id]);
    }

    public function setScopeKey(int $id, string $key): void {
        $this->db->execute('UPDATE approvals SET scope_key = ? WHERE id = ?', [$key, $id]);
    }

    public function askedInRun(int $runId, string $tool): int {
        $n = $this->db->execute('SELECT count(*)::int AS n FROM approvals WHERE run_id = ? AND tool = ?', [$runId, $tool])->fetchRow()['n'] ?? 0;
        return is_int($n) ? $n : 0;
    }

    public function setChoice(int $id, string $choice): void {
        $this->db->execute('UPDATE approvals SET choice = ? WHERE id = ?', [$choice, $id]);
    }

    public function pendingForRun(int $runId): ?Approval {
        $row = $this->db->execute(
            'SELECT ' . self::COLUMNS . " FROM approvals WHERE run_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1",
            [$runId],
        )->fetchRow();
        return $row === null ? null : self::approval($row);
    }

    public function setCard(int $id, string $chatId, string $messageId): void {
        $this->db->execute('UPDATE approvals SET card_chat_id = ?, card_message_id = ? WHERE id = ?', [$chatId, $messageId, $id]);
    }

    public function remindAt(int $id, DateTimeImmutable $at, string $text, array $buttons): void {
        $this->db->execute('UPDATE approvals SET remind_at = ?, reminder = ?::jsonb WHERE id = ?', [
            $at->format(DateTimeInterface::ATOM),
            json_encode(['text' => $text, 'buttons' => $buttons], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            $id,
        ]);
    }

    public function takeReminders(DateTimeImmutable $now): array {
        $due = [];
        foreach ($this->db->execute(
            "UPDATE approvals SET remind_at = NULL WHERE status = 'pending' AND remind_at <= ? AND expires_at > now() RETURNING " . self::COLUMNS . ', reminder::text AS reminder_text',
            [$now->format(DateTimeInterface::ATOM)],
        ) as $row) {
            $said = json_decode(self::nullable($row, 'reminder_text') ?? 'null', true);
            $text = is_array($said) ? $said['text'] ?? null : null;
            if (!is_array($said) || !is_string($text)) {
                continue;
            }
            /** @var mixed $buttons */
            $buttons = $said['buttons'] ?? null;
            $due[] = [self::approval($row), $text, array_map(self::pairs(...), is_array($buttons) ? array_values($buttons) : [])];
        }
        return $due;
    }

    public function addReminder(int $id, string $chatId, string $messageId): void {
        $this->db->execute('UPDATE approvals SET reminders = reminders || jsonb_build_array(jsonb_build_array(?::text, ?::text)) WHERE id = ?', [$chatId, $messageId, $id]);
    }

    public function reminders(int $id): array {
        $row = $this->db->execute('SELECT reminders::text AS reminders_text FROM approvals WHERE id = ?', [$id])->fetchRow();
        return $row === null ? [] : self::pairs(json_decode(self::nullable($row, 'reminders_text') ?? '[]', true));
    }

    /** @return list<array{string, string}> */
    private static function pairs(mixed $value): array {
        $pairs = [];
        /** @var mixed $pair */
        foreach (is_array($value) ? $value : [] as $pair) {
            /** @var list<string> $texts */
            $texts = is_array($pair) ? array_values(array_filter($pair, is_string(...))) : [];
            if (count($texts) === 2) {
                $pairs[] = [$texts[0], $texts[1]];
            }
        }
        return $pairs;
    }

    public function deniedInARow(int $memberId, string $summary, DateTimeImmutable $since): int {
        $denied = 0;
        foreach ($this->db->execute(
            // spec: brief/agent-loop.md#три-отказа-подряд — only a person's refusal counts: one the agent made itself
            //       (the card did not reach the owner, already refused in a row) neither counts nor breaks the streak
            "SELECT status FROM approvals WHERE member_id = ? AND summary = ? AND created_at >= ?
               AND (status = 'approved' OR (status = 'denied' AND decided_by IS NOT NULL))
             ORDER BY id DESC LIMIT 10",
            [$memberId, $summary, $since->format('Y-m-d H:i:sP')],
        ) as $row) {
            if (($row['status'] ?? null) !== 'denied') {
                break;
            }
            $denied++;
        }
        return $denied;
    }

    public function setWideKey(int $id, string $wideKey): void {
        $this->db->execute('UPDATE approvals SET wide_key = ? WHERE id = ?', [$wideKey, $id]);
    }

    public function hasGrant(int $memberId, string $key): bool {
        return $this->db->execute(
            'SELECT 1 FROM approval_grants WHERE member_id = ? AND key = ? AND conversation_id IS NULL AND revoked_at IS NULL',
            [$memberId, $key],
        )->fetchRow() !== null;
    }

    public function addGrant(int $memberId, string $key, ?int $conversationId = null, bool $outside = false, ?string $label = null): void {
        $this->db->execute(
            'INSERT INTO approval_grants (member_id, key, conversation_id, outside, label) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (member_id, key, COALESCE(conversation_id, 0)) WHERE revoked_at IS NULL
             DO UPDATE SET outside = approval_grants.outside OR EXCLUDED.outside, label = COALESCE(approval_grants.label, EXCLUDED.label)',
            [$memberId, $key, $conversationId, $outside, $label === null ? null : mb_substr($label, 0, 300)],
        );
    }

    public function grantFor(int $memberId, array $keys, ?int $conversationId, bool $outside): ?Grant {
        if ($keys === []) {
            return null;
        }
        $row = $this->db->execute(
            'SELECT ' . self::GRANT . ' FROM approval_grants
             WHERE member_id = ? AND key = ANY(?) AND revoked_at IS NULL
               AND (conversation_id IS NULL OR conversation_id = ?) AND (outside OR NOT ?::boolean)
             ORDER BY conversation_id NULLS FIRST, id LIMIT 1',
            [$memberId, $keys, $conversationId, $outside],
        )->fetchRow();
        return $row === null ? null : self::grant($row);
    }

    public function useGrant(int $id): void {
        $this->db->execute('UPDATE approval_grants SET uses = uses + 1, last_used_at = now() WHERE id = ?', [$id]);
    }

    public function grants(?int $memberId = null): array {
        $grants = [];
        foreach ($this->db->execute(
            'SELECT ' . self::GRANT . ' FROM approval_grants WHERE (?::bigint IS NULL OR member_id = ?) AND revoked_at IS NULL ORDER BY id',
            [$memberId, $memberId],
        ) as $row) {
            $grants[] = self::grant($row);
        }
        return $grants;
    }

    public function addBan(?int $memberId, string $scope, string $key, ?string $label, ?int $createdBy): \OpenCCK\Domain\Agent\Ban {
        $row = $this->db->execute(
            "INSERT INTO approval_bans (member_id, scope, key, label, created_by) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (COALESCE(member_id, 0), scope, key) WHERE removed_at IS NULL DO UPDATE SET label = COALESCE(approval_bans.label, EXCLUDED.label)
             RETURNING id, member_id, scope, key, label, created_by",
            [$memberId, $scope, $key, $label === null ? null : mb_substr($label, 0, 300), $createdBy],
        )->fetchRow();
        return self::ban($row ?? []);
    }

    public function bans(): array {
        $bans = [];
        foreach ($this->db->execute('SELECT id, member_id, scope, key, label, created_by FROM approval_bans WHERE removed_at IS NULL ORDER BY id') as $row) {
            $bans[] = self::ban($row);
        }
        return $bans;
    }

    public function removeBan(int $id): ?\OpenCCK\Domain\Agent\Ban {
        $row = $this->db->execute('UPDATE approval_bans SET removed_at = now() WHERE id = ? AND removed_at IS NULL RETURNING id, member_id, scope, key, label, created_by', [$id])->fetchRow();
        return $row === null ? null : self::ban($row);
    }

    /** @param array<string, mixed> $row */
    private static function ban(array $row): \OpenCCK\Domain\Agent\Ban {
        $int = static fn(string $k): ?int => isset($row[$k]) && is_int($row[$k]) ? $row[$k] : null;
        $str = static fn(string $k): string => isset($row[$k]) && is_string($row[$k]) ? $row[$k] : '';
        return new \OpenCCK\Domain\Agent\Ban($int('id') ?? 0, $int('member_id'), $str('scope'), $str('key'), isset($row['label']) && is_string($row['label']) ? $row['label'] : null, $int('created_by'));
    }

    public function revokeGrant(int $id): ?Grant {
        $row = $this->db->execute(
            'UPDATE approval_grants SET revoked_at = now() WHERE id = ? AND revoked_at IS NULL RETURNING ' . self::GRANT,
            [$id],
        )->fetchRow();
        return $row === null ? null : self::grant($row);
    }

    public function revokeGrants(string $prefix): int {
        $count = 0;
        foreach ($this->db->execute(
            'UPDATE approval_grants SET revoked_at = now() WHERE revoked_at IS NULL AND left(key, length(?)) = ? RETURNING id',
            [$prefix, $prefix],
        ) as $row) {
            $count++;
        }
        return $count;
    }

    public function noteNeed(string $scope, int $memberId, string $key, string $label): void {
        $item = json_encode([['key' => $key, 'label' => $label]], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $this->db->execute(
            "INSERT INTO grant_requests (scope, member_id, items) VALUES (?, ?, ?::jsonb)
             ON CONFLICT (scope) WHERE status = 'pending' DO UPDATE SET items = grant_requests.items || EXCLUDED.items
             WHERE NOT grant_requests.items @> jsonb_build_array(jsonb_build_object('key', ?::text))",
            [$scope, $memberId, $item, $key],
        );
    }

    public function needs(string $scope): ?GrantRequest {
        $row = $this->db->execute("SELECT id, scope, member_id, items::text AS items, status, card_chat_id, card_message_id, shown FROM grant_requests WHERE scope = ? AND status = 'pending'", [$scope])->fetchRow();
        return $row === null ? null : self::request($row);
    }

    public function findNeeds(int $id): ?GrantRequest {
        $row = $this->db->execute('SELECT id, scope, member_id, items::text AS items, status, card_chat_id, card_message_id, shown FROM grant_requests WHERE id = ?', [$id])->fetchRow();
        return $row === null ? null : self::request($row);
    }

    public function setNeedsCard(int $id, string $chatId, string $messageId, int $shown): void {
        $this->db->execute('UPDATE grant_requests SET card_chat_id = ?, card_message_id = ?, shown = ? WHERE id = ?', [$chatId, $messageId, $shown, $id]);
    }

    public function closeNeeds(int $id, string $status): ?GrantRequest {
        $row = $this->db->execute(
            "UPDATE grant_requests SET status = ? WHERE id = ? AND status = 'pending' RETURNING id, scope, member_id, items::text AS items, status, card_chat_id, card_message_id, shown",
            [$status, $id],
        )->fetchRow();
        return $row === null ? null : self::request($row);
    }

    /** @param array<string, mixed> $row */
    private static function request(array $row): GrantRequest {
        $items = [];
        /** @var mixed $decoded */
        $decoded = json_decode(self::string($row, 'items'), true);
        /** @var mixed $item */
        foreach (is_array($decoded) ? $decoded : [] as $item) {
            if (is_array($item) && isset($item['key'], $item['label']) && is_string($item['key']) && is_string($item['label'])) {
                $items[] = ['key' => $item['key'], 'label' => $item['label']];
            }
        }
        return new GrantRequest(self::int($row, 'id'), self::string($row, 'scope'), self::int($row, 'member_id'), $items, self::string($row, 'status'), self::nullable($row, 'card_chat_id'), self::nullable($row, 'card_message_id'), self::int($row, 'shown'));
    }

    /** @param array<string, mixed> $row */
    private static function approval(array $row): Approval {
        return new Approval(
            self::int($row, 'id'),
            self::int($row, 'run_id'),
            self::string($row, 'call_id'),
            self::int($row, 'member_id'),
            self::string($row, 'tool'),
            self::string($row, 'summary'),
            self::nullable($row, 'grant_key'),
            ApprovalStatus::from(self::string($row, 'status')),
            self::nullable($row, 'reason'),
            self::nullable($row, 'card_chat_id'),
            self::nullable($row, 'card_message_id'),
            isset($row['created_epoch']) && is_float($row['created_epoch'])
                ? (\DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $row['created_epoch'])) ?: null)
                : null,
            self::nullable($row, 'wide_key'),
            self::nullable($row, 'status_message_id'),
            self::nullable($row, 'choice'),
            self::nullable($row, 'scope_key'),
        );
    }

    /** @param array<string, mixed> $row */
    private static function grant(array $row): Grant {
        return new Grant(self::int($row, 'id'), self::int($row, 'member_id'), self::string($row, 'key'), isset($row['conversation_id']) && is_int($row['conversation_id']) ? $row['conversation_id'] : null, ($row['outside'] ?? false) === true, isset($row['uses']) && is_int($row['uses']) ? $row['uses'] : 0, self::nullable($row, 'label'), isset($row['created']) && is_int($row['created']) ? (new \DateTimeImmutable())->setTimestamp($row['created']) : null);
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $key): int {
        if (!isset($row[$key]) || !is_int($row[$key])) {
            throw new UnexpectedValueException(sprintf('Malformed approvals row: %s', $key));
        }
        return $row[$key];
    }

    /** @param array<string, mixed> $row */
    private static function string(array $row, string $key): string {
        if (!isset($row[$key]) || !is_string($row[$key])) {
            throw new UnexpectedValueException(sprintf('Malformed approvals row: %s', $key));
        }
        return $row[$key];
    }

    /** @param array<string, mixed> $row */
    private static function nullable(array $row, string $key): ?string {
        return isset($row[$key]) && is_string($row[$key]) ? $row[$key] : null;
    }
}
